<?php

use App\Generations\GenerationStatus;
use App\Jobs\SubmitGenerationToPixelforge;
use App\Models\CreditTransaction;
use App\Models\Generation;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Fixtures\Pixelforge;

beforeEach(function () {
    config()->set('services.pixelforge.api_key', 'pf_test_key');
    config()->set('services.pixelforge.base_url', 'https://pixelforge.test/v1');
    Queue::fake();
    $this->user = User::factory()->withBalance(10_000_000_000)->create();
});

it('polls an in-flight generation that has gone quiet and applies what Pixelforge says', function () {
    $quiet = Generation::factory()->for($this->user)->create([
        'status' => GenerationStatus::Processing,
        'provider_id' => 'gen_01JC2Z8Q4N6V0M3H7X5T9R2B1K',
        'last_synced_at' => now()->subMinutes(2),
    ]);
    Http::fake(['pixelforge.test/v1/generations/gen_01JC2Z8Q4N6V0M3H7X5T9R2B1K' => Http::response(Pixelforge::generation('succeeded'))]);

    $this->artisan('pixelforge:reconcile')->assertSuccessful();

    expect($quiet->fresh()->status)->toBe(GenerationStatus::Succeeded)
        ->and(CreditTransaction::count())->toBe(1);
});

it('leaves alone generations it heard about recently', function () {
    Generation::factory()->for($this->user)->create([
        'status' => GenerationStatus::Queued,
        'provider_id' => 'gen_recent',
        'last_synced_at' => now()->subSeconds(10),
    ]);
    Http::fake();

    $this->artisan('pixelforge:reconcile')->assertSuccessful();

    Http::assertNothingSent();
});

it('never polls finished generations', function () {
    Generation::factory()->for($this->user)->succeeded()->create(['last_synced_at' => now()->subHour()]);
    Http::fake();

    $this->artisan('pixelforge:reconcile')->assertSuccessful();

    Http::assertNothingSent();
});

it('keeps going when one poll fails', function () {
    Generation::factory()->for($this->user)->create([
        'status' => GenerationStatus::Queued, 'provider_id' => 'gen_broken', 'last_synced_at' => now()->subMinutes(5),
    ]);
    $healthy = Generation::factory()->for($this->user)->create([
        'status' => GenerationStatus::Queued, 'provider_id' => 'gen_01JC2Z8Q4N6V0M3H7X5T9R2B1K', 'last_synced_at' => now()->subMinutes(2),
    ]);
    Http::fake([
        'pixelforge.test/v1/generations/gen_broken' => Http::response('<html>oops</html>', 502),
        'pixelforge.test/v1/generations/gen_01JC2Z8Q4N6V0M3H7X5T9R2B1K' => Http::response(Pixelforge::generation('failed')),
    ]);

    $this->artisan('pixelforge:reconcile')->assertSuccessful();

    expect($healthy->fresh()->status)->toBe(GenerationStatus::Failed);
});

it('sends a stuck submission again, which is safe because it reuses the idempotency key', function () {
    $stuck = Generation::factory()->for($this->user)->create([
        'status' => GenerationStatus::Pending,
        'submit_outcome_unknown' => true,
        'last_submit_attempt_at' => now()->subMinutes(6),
    ]);
    $fresh = Generation::factory()->for($this->user)->create([
        'status' => GenerationStatus::Pending,
        'last_submit_attempt_at' => now()->subSeconds(20),
    ]);

    $this->artisan('pixelforge:reconcile')->assertSuccessful();

    Queue::assertPushed(SubmitGenerationToPixelforge::class, fn ($job) => $job->generationId === $stuck->id);
    Queue::assertNotPushed(SubmitGenerationToPixelforge::class, fn ($job) => $job->generationId === $fresh->id);
});

it('stops re-sending after many tries and fails it for free rather than retrying forever', function () {
    $hopeless = Generation::factory()->for($this->user)->create([
        'status' => GenerationStatus::Pending,
        'submit_outcome_unknown' => true,
        'submit_attempts' => SubmitGenerationToPixelforge::MAX_TOTAL_ATTEMPTS,
        'last_submit_attempt_at' => now()->subMinutes(6),
    ]);

    $this->artisan('pixelforge:reconcile')->assertSuccessful();

    Queue::assertNotPushed(SubmitGenerationToPixelforge::class);
    expect($hopeless->fresh()->status)->toBe(GenerationStatus::Failed)
        ->and($hopeless->fresh()->error_code)->toBe('provider_unreachable')
        ->and($hopeless->fresh()->charge_nanos)->toBe(0);
});

it('stops polling for this run once our own request budget is spent', function () {
    config()->set('services.pixelforge.requests_per_minute', 1);
    Generation::factory()->for($this->user)->count(3)->sequence(
        ['provider_id' => 'gen_a'], ['provider_id' => 'gen_b'], ['provider_id' => 'gen_c'],
    )->create(['status' => GenerationStatus::Queued, 'last_synced_at' => now()->subMinutes(2)]);
    Http::fake(['pixelforge.test/v1/generations/*' => Http::response(Pixelforge::generation('queued'))]);

    $this->artisan('pixelforge:reconcile')->assertSuccessful();

    Http::assertSentCount(1);
});

it('is scheduled every minute', function () {
    $this->artisan('schedule:list')->expectsOutputToContain('pixelforge:reconcile');
});

it('survives a generation it cannot apply, and still resends stuck submissions', function () {
    $broken = Generation::factory()->for($this->user)->create([
        'status' => GenerationStatus::Processing, 'provider_id' => 'gen_no_usage', 'last_synced_at' => now()->subMinutes(5),
    ]);
    $healthy = Generation::factory()->for($this->user)->create([
        'status' => GenerationStatus::Queued, 'provider_id' => 'gen_01JC2Z8Q4N6V0M3H7X5T9R2B1K', 'last_synced_at' => now()->subMinutes(2),
    ]);
    $stuck = Generation::factory()->for($this->user)->create([
        'status' => GenerationStatus::Pending, 'last_submit_attempt_at' => now()->subMinutes(10),
    ]);
    Http::fake([
        // A success with no usage cannot be priced, so applying it throws.
        'pixelforge.test/v1/generations/gen_no_usage' => Http::response(Pixelforge::generation('succeeded', ['id' => 'gen_no_usage', 'usage' => null])),
        'pixelforge.test/v1/generations/gen_01JC2Z8Q4N6V0M3H7X5T9R2B1K' => Http::response(Pixelforge::generation('failed')),
    ]);

    $this->artisan('pixelforge:reconcile')->assertSuccessful();

    expect($healthy->fresh()->status)->toBe(GenerationStatus::Failed)
        ->and($broken->fresh()->status)->toBe(GenerationStatus::Processing)
        // Moved to the back of the line, so it cannot block the others every minute.
        ->and($broken->fresh()->last_synced_at->greaterThan(now()->subMinute()))->toBeTrue();
    Queue::assertPushed(SubmitGenerationToPixelforge::class, fn ($job) => $job->generationId === $stuck->id);
});
