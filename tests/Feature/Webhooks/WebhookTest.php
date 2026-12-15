<?php

use App\Generations\GenerationStatus;
use App\Models\CreditTransaction;
use App\Models\Generation;
use App\Models\User;
use App\Models\WebhookEvent;
use Illuminate\Testing\TestResponse;
use Tests\Fixtures\Pixelforge;

const WEBHOOK_SECRET = 'whsec_webhook_test';

beforeEach(function () {
    config()->set('services.pixelforge.webhook_secret', WEBHOOK_SECRET);
    $this->user = User::factory()->withBalance(10_000_000_000)->create();
    $this->generation = Generation::factory()->for($this->user)->create([
        'estimate_max_nanos' => 500_000_000,
    ]);
});

/** Deliver an event about our generation, signed, the way Pixelforge does. */
function deliver(string $eventId, string $status, Generation $generation, array $overrides = [], int $attempt = 1): TestResponse
{
    $object = Pixelforge::generation($status, array_replace([
        'metadata' => ['generation_id' => $generation->ulid],
    ], $overrides));
    $body = json_encode(Pixelforge::event($eventId, 'generation.'.$status, $object), JSON_THROW_ON_ERROR);

    return test()->call('POST', '/webhooks/pixelforge', [], [], [], test()->transformHeadersToServerVars([
        'Content-Type' => 'application/json',
        'Pixelforge-Event-Id' => $eventId,
        'Pixelforge-Event-Type' => 'generation.'.$status,
        'Pixelforge-Delivery-Attempt' => (string) $attempt,
        'Pixelforge-Signature' => Pixelforge::signature($body, WEBHOOK_SECRET),
    ]), $body);
}

it('records a success and charges the user exactly once', function () {
    deliver('evt_1', 'processing', $this->generation)->assertOk();
    deliver('evt_2', 'succeeded', $this->generation)->assertOk()->assertJson(['outcome' => 'applied']);

    $generation = $this->generation->fresh();
    expect($generation->status)->toBe(GenerationStatus::Succeeded)
        ->and($generation->charge_nanos)->toBe(381_887_500)
        ->and(CreditTransaction::count())->toBe(1)
        ->and($this->user->fresh()->balance_nanos)->toBe(10_000_000_000 - 381_887_500)
        ->and(WebhookEvent::find('evt_2')?->generation_id)->toBe($generation->id);
});

it('records an event delivered twice only once, and answers 2xx both times', function () {
    deliver('evt_dup', 'succeeded', $this->generation)->assertOk();
    deliver('evt_dup', 'succeeded', $this->generation, attempt: 2)->assertOk()->assertJson(['outcome' => 'duplicate']);

    expect(WebhookEvent::count())->toBe(1)
        ->and(WebhookEvent::find('evt_dup')?->duplicate_deliveries)->toBe(1)
        ->and(CreditTransaction::count())->toBe(1)
        ->and($this->user->fresh()->balance_nanos)->toBe(10_000_000_000 - 381_887_500);
});

it('keeps the generation succeeded when a retried processing event arrives late', function () {
    deliver('evt_s', 'succeeded', $this->generation)->assertOk();
    deliver('evt_p', 'processing', $this->generation)->assertOk()->assertJson(['outcome' => 'ignored']);

    expect($this->generation->fresh()->status)->toBe(GenerationStatus::Succeeded)
        ->and(WebhookEvent::find('evt_p')?->outcome)->toBe(WebhookEvent::IGNORED)
        ->and(CreditTransaction::count())->toBe(1);
});

it('makes a failed generation free', function () {
    deliver('evt_f', 'failed', $this->generation)->assertOk();

    $generation = $this->generation->fresh();
    expect($generation->status)->toBe(GenerationStatus::Failed)
        ->and($generation->charge_nanos)->toBe(0)
        ->and($generation->error_code)->toBe('generation_failed')
        ->and(CreditTransaction::count())->toBe(0)
        ->and($this->user->fresh()->balance_nanos)->toBe(10_000_000_000);
});

it('matches an event that arrives before the create request returned, by our id in metadata', function () {
    expect($this->generation->provider_id)->toBeNull();

    deliver('evt_early', 'succeeded', $this->generation)->assertOk()->assertJson(['outcome' => 'applied']);

    expect($this->generation->fresh()->status)->toBe(GenerationStatus::Succeeded)
        ->and($this->generation->fresh()->provider_id)->toBe('gen_01JC2Z8Q4N6V0M3H7X5T9R2B1K');
});

it('falls back to the provider id when metadata is missing', function () {
    $this->generation->forceFill(['provider_id' => 'gen_01JC2Z8Q4N6V0M3H7X5T9R2B1K', 'status' => GenerationStatus::Queued])->save();

    deliver('evt_by_id', 'processing', $this->generation, ['metadata' => []])->assertOk()->assertJson(['outcome' => 'applied']);

    expect($this->generation->fresh()->status)->toBe(GenerationStatus::Processing);
});

it('accepts but records an event for a generation it does not know', function () {
    $stranger = Generation::factory()->make(['ulid' => '01JUNKNOWNULID000000000000']);

    deliver('evt_unknown', 'succeeded', $stranger, ['id' => 'gen_unknown'])->assertOk()->assertJson(['outcome' => 'unmatched']);

    expect(WebhookEvent::find('evt_unknown')?->outcome)->toBe(WebhookEvent::UNMATCHED)
        ->and(CreditTransaction::count())->toBe(0);
});

it('answers 500 and stores nothing when the event cannot be applied, so Pixelforge retries it', function () {
    deliver('evt_broken', 'succeeded', $this->generation, ['usage' => null])->assertStatus(500);

    expect(WebhookEvent::count())->toBe(0)
        ->and($this->generation->fresh()->status)->toBe(GenerationStatus::Pending);
});

it('rejects a signed body that is not an event', function () {
    $body = '{"hello":"world"}';

    test()->call('POST', '/webhooks/pixelforge', [], [], [], test()->transformHeadersToServerVars([
        'Content-Type' => 'application/json',
        'Pixelforge-Signature' => Pixelforge::signature($body, WEBHOOK_SECRET),
    ]), $body)->assertStatus(400);
});
