<?php

use App\Generations\GenerationStateMachine;
use App\Generations\GenerationStatus;
use App\Jobs\SubmitGenerationToPixelforge;
use App\Models\CreditTransaction;
use App\Models\Generation;
use App\Models\User;
use App\Pixelforge\PixelforgeClient;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Request;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Http;
use Tests\Fixtures\Pixelforge;

beforeEach(function () {
    config()->set('services.pixelforge.api_key', 'pf_test_key');
    config()->set('services.pixelforge.base_url', 'https://pixelforge.test/v1');
    $this->user = User::factory()->withBalance(10_000_000_000)->create();
    $this->generation = Generation::factory()->for($this->user)->create([
        'prompt' => 'A red kite over the paddy fields',
        'reference_images' => ['https://example.com/style.png'],
    ]);
});

function runSubmit(Generation $generation): SubmitGenerationToPixelforge
{
    $job = (new SubmitGenerationToPixelforge($generation->id))->withFakeQueueInteractions();
    $job->handle(app(PixelforgeClient::class), app(GenerationStateMachine::class));

    return $job;
}

function pixelforgeError(int $status, string $type, string $code, ?int $retryAfter = null): PromiseInterface
{
    return Http::response(
        ['error' => ['type' => $type, 'code' => $code, 'message' => "Pixelforge says {$code}."]],
        $status,
        $retryAfter === null ? [] : ['Retry-After' => (string) $retryAfter],
    );
}

it('sends the generation with our ulid as idempotency key and metadata, then records it as queued', function () {
    Http::fake(['pixelforge.test/v1/generations' => Http::response(Pixelforge::generation('queued'), 202)]);

    $job = runSubmit($this->generation);

    $job->assertNotReleased();
    expect($this->generation->fresh()->status)->toBe(GenerationStatus::Queued)
        ->and($this->generation->fresh()->provider_id)->toBe('gen_01JC2Z8Q4N6V0M3H7X5T9R2B1K');
    Http::assertSent(fn (Request $request) => $request->hasHeader('Idempotency-Key', $this->generation->ulid)
        && $request['metadata'] === ['generation_id' => $this->generation->ulid]
        && $request['prompt'] === 'A red kite over the paddy fields'
        && $request['size'] === '1024x1024'
        && $request['quality'] === 'medium'
        && $request['reference_images'] === ['https://example.com/style.png']);
});

it('leaves out reference_images when there are none', function () {
    $this->generation->forceFill(['reference_images' => []])->save();
    Http::fake(['pixelforge.test/v1/generations' => Http::response(Pixelforge::generation('queued'), 202)]);

    runSubmit($this->generation);

    Http::assertSent(fn (Request $request) => ! array_key_exists('reference_images', $request->data()));
});

it('charges once when an idempotent replay returns a generation that has already succeeded', function () {
    Http::fake(['pixelforge.test/v1/generations' => Http::response(Pixelforge::generation('succeeded'), 202, ['Idempotent-Replayed' => 'true'])]);

    runSubmit($this->generation);
    runSubmit($this->generation); // no-op: no longer pending

    expect($this->generation->fresh()->status)->toBe(GenerationStatus::Succeeded)
        ->and(CreditTransaction::count())->toBe(1);
    Http::assertSentCount(1);
});

it('does nothing when an early webhook has already moved the generation on', function () {
    $this->generation->forceFill(['status' => GenerationStatus::Processing, 'provider_id' => 'gen_x'])->save();
    Http::fake();

    runSubmit($this->generation);

    Http::assertNothingSent();
});

it('fails a prompt Pixelforge blocks, for free, and releases the hold', function () {
    Http::fake(['pixelforge.test/v1/generations' => pixelforgeError(400, 'invalid_request_error', 'content_policy_violation')]);

    $job = runSubmit($this->generation);

    $job->assertNotReleased();
    $generation = $this->generation->fresh();
    expect($generation->status)->toBe(GenerationStatus::Failed)
        ->and($generation->error_code)->toBe('content_policy_violation')
        ->and($generation->error_message)->toContain('not charged')
        ->and($generation->charge_nanos)->toBe(0)
        ->and(CreditTransaction::count())->toBe(0);
});

it('fails for free when the daily quota is used up, saying when it resets', function () {
    Http::fake(['pixelforge.test/v1/generations' => pixelforgeError(429, 'rate_limit_error', 'daily_limit_exceeded')]);

    runSubmit($this->generation)->assertNotReleased();

    expect($this->generation->fresh()->status)->toBe(GenerationStatus::Failed)
        ->and($this->generation->fresh()->error_message)->toContain('00:00 UTC');
});

it('retries an overload after Retry-After, backing off further each time', function () {
    Http::fake(['pixelforge.test/v1/generations' => pixelforgeError(503, 'api_error', 'overloaded', 2)]);

    runSubmit($this->generation)->assertReleased(delay: 2);   // attempt 1: max(2, 2^1)
    runSubmit($this->generation)->assertReleased(delay: 4);   // attempt 2: 2^2
    runSubmit($this->generation)->assertReleased(delay: 8);   // attempt 3: 2^3

    expect($this->generation->fresh()->submit_attempts)->toBe(3)
        ->and($this->generation->fresh()->status)->toBe(GenerationStatus::Pending);
});

it('honours a longer Retry-After on the per-minute rate limit', function () {
    Http::fake(['pixelforge.test/v1/generations' => pixelforgeError(429, 'rate_limit_error', 'rate_limit_exceeded', 20)]);

    runSubmit($this->generation)->assertReleased(delay: 20);
});

it('gives up after five busy answers and fails for free, because nothing was created', function () {
    Http::fake(['pixelforge.test/v1/generations' => pixelforgeError(503, 'api_error', 'overloaded', 2)]);

    foreach (range(1, 4) as $attempt) {
        runSubmit($this->generation)->assertReleased();
    }
    runSubmit($this->generation)->assertNotReleased();

    expect($this->generation->fresh()->status)->toBe(GenerationStatus::Failed)
        ->and($this->generation->fresh()->error_code)->toBe('provider_unavailable')
        ->and($this->generation->fresh()->charge_nanos)->toBe(0);
    Http::assertSentCount(5);
});

it('waits for a free slot on the concurrency limit without using up attempts', function () {
    Http::fake(['pixelforge.test/v1/generations' => pixelforgeError(429, 'rate_limit_error', 'concurrency_limit_exceeded', 5)]);

    runSubmit($this->generation)->assertReleased(delay: 5);

    expect($this->generation->fresh()->submit_attempts)->toBe(0);
});

it('does not even ask while three of our generations are already in flight', function () {
    Generation::factory()->count(3)->create(['status' => GenerationStatus::Processing]);
    Http::fake();

    runSubmit($this->generation)->assertReleased(delay: 5);

    Http::assertNothingSent();
});

it('retries a timeout with the same idempotency key and never fails it, because it may have been created', function () {
    $keys = [];
    Http::fake(function (Request $request) use (&$keys) {
        $keys[] = $request->header('Idempotency-Key')[0] ?? null;

        return Http::failedConnection('cURL error 28: Operation timed out')($request);
    });

    foreach (range(1, 6) as $attempt) {
        runSubmit($this->generation);
    }

    $generation = $this->generation->fresh();
    expect($generation->status)->toBe(GenerationStatus::Pending)
        ->and($generation->submit_outcome_unknown)->toBeTrue()
        ->and($generation->submit_attempts)->toBe(6)
        ->and($keys)->toHaveCount(6)
        ->and(array_unique($keys))->toBe([$this->generation->ulid]);
});

it('never fails a generation whose earlier attempt timed out, even if later answers say busy', function () {
    Http::fake(['pixelforge.test/v1/generations' => Http::sequence()
        ->pushResponse(Http::response('<html>gateway timeout</html>', 504))
        ->whenEmpty(pixelforgeError(503, 'api_error', 'overloaded', 2))]);

    foreach (range(1, 5) as $attempt) {
        runSubmit($this->generation);
    }

    expect($this->generation->fresh()->status)->toBe(GenerationStatus::Pending)
        ->and($this->generation->fresh()->submit_outcome_unknown)->toBeTrue();
});

it('keeps a generation pending when a retry after a timeout hits the daily quota, since the first try may have made it', function () {
    Http::fake(['pixelforge.test/v1/generations' => Http::sequence()
        ->pushResponse(Http::response('<html>bad gateway</html>', 502))
        ->whenEmpty(pixelforgeError(429, 'rate_limit_error', 'daily_limit_exceeded'))]);

    runSubmit($this->generation)->assertReleased();
    runSubmit($this->generation)->assertReleased();

    expect($this->generation->fresh()->status)->toBe(GenerationStatus::Pending)
        ->and($this->generation->fresh()->submit_attempts)->toBe(2);
});

it('fails a blocked prompt even after a timeout, because the same prompt can never have been accepted', function () {
    Http::fake(['pixelforge.test/v1/generations' => Http::sequence()
        ->pushResponse(Http::response('<html>bad gateway</html>', 502))
        ->whenEmpty(pixelforgeError(400, 'invalid_request_error', 'content_policy_violation'))]);

    runSubmit($this->generation);
    runSubmit($this->generation);

    expect($this->generation->fresh()->status)->toBe(GenerationStatus::Failed)
        ->and($this->generation->fresh()->charge_nanos)->toBe(0);
});

it('assumes the request may have gone out when the job dies while sending it', function () {
    Http::fake(fn () => throw new RuntimeException('worker killed mid-request'));

    expect(fn () => runSubmit($this->generation))->toThrow(RuntimeException::class);

    expect($this->generation->fresh()->submit_outcome_unknown)->toBeTrue();
});

it('clears nothing it did not know: a busy answer after a timeout keeps the outcome unknown', function () {
    $this->generation->forceFill(['submit_outcome_unknown' => true])->save();
    Http::fake(['pixelforge.test/v1/generations' => pixelforgeError(503, 'api_error', 'overloaded', 2)]);

    runSubmit($this->generation);

    expect($this->generation->fresh()->submit_outcome_unknown)->toBeTrue();
});

it('clears the write-ahead mark when Pixelforge answers that nothing was created', function () {
    Http::fake(['pixelforge.test/v1/generations' => pixelforgeError(503, 'api_error', 'overloaded', 2)]);

    runSubmit($this->generation);

    expect($this->generation->fresh()->submit_outcome_unknown)->toBeFalse();
});

it('waits when our own request budget for the minute is spent, without sending', function () {
    config()->set('services.pixelforge.requests_per_minute', 1);
    Http::fake(['pixelforge.test/v1/generations' => pixelforgeError(503, 'api_error', 'overloaded', 2)]);

    runSubmit($this->generation)->assertReleased(delay: 2);
    runSubmit($this->generation)->assertReleased();

    Http::assertSentCount(1);
    expect($this->generation->fresh()->submit_attempts)->toBe(1);
});

it('fails for free when it ran out of time while Pixelforge stayed busy', function () {
    (new SubmitGenerationToPixelforge($this->generation->id))->failed(new RuntimeException('retryUntil passed'));

    expect($this->generation->fresh()->status)->toBe(GenerationStatus::Failed)
        ->and($this->generation->fresh()->charge_nanos)->toBe(0);
});

it('keeps a generation pending when it ran out of time with the outcome unknown', function () {
    $this->generation->forceFill(['submit_outcome_unknown' => true])->save();

    (new SubmitGenerationToPixelforge($this->generation->id))->failed(new RuntimeException('retryUntil passed'));

    expect($this->generation->fresh()->status)->toBe(GenerationStatus::Pending);
});

it('never runs two submissions for the same generation at once, even with several workers', function () {
    $middleware = (new SubmitGenerationToPixelforge(42))->middleware();

    expect($middleware)->toHaveCount(1)
        ->and($middleware[0])->toBeInstanceOf(WithoutOverlapping::class)
        ->and($middleware[0]->key)->toBe('42')
        // Longer than the job's own timeout, so a crashed worker's lock still expires.
        ->and($middleware[0]->expiresAfter)->toBeGreaterThan((new SubmitGenerationToPixelforge(42))->timeout);
});
