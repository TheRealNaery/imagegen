<?php

namespace App\Pixelforge;

use App\Generations\GenerationStateMachine;
use App\Models\Generation;
use App\Models\WebhookEvent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Applies one verified webhook event, exactly once per event id.
 *
 * Storing the event and applying it happen in ONE transaction:
 * - the event row's primary key (Pixelforge's evt_ id) is inserted with ON CONFLICT DO
 *   NOTHING, so a second delivery, even a concurrent one, inserts nothing and stops;
 * - if applying fails, the event row rolls back too and we answer 500, so Pixelforge
 *   retries and nothing is half-recorded.
 */
final class WebhookProcessor
{
    public const string DUPLICATE = 'duplicate';

    public function __construct(private readonly GenerationStateMachine $machine) {}

    /**
     * @param  array<string, mixed>  $event  the decoded event body
     * @return string the outcome: applied, ignored, unmatched, ping or duplicate
     */
    public function handle(array $event, string $eventId, string $type, ?int $deliveryAttempt): string
    {
        return DB::transaction(function () use ($event, $eventId, $type, $deliveryAttempt) {
            $object = $event['data']['object'] ?? null;
            $providerGenerationId = is_array($object) && is_string($object['id'] ?? null) ? $object['id'] : null;

            $inserted = DB::table('webhook_events')->insertOrIgnore([
                'id' => $eventId,
                'type' => $type,
                'provider_generation_id' => $providerGenerationId,
                'delivery_attempt' => $deliveryAttempt,
                'outcome' => 'received',
                'payload' => json_encode($event, JSON_THROW_ON_ERROR),
                'received_at' => now(),
                'last_received_at' => now(),
            ]);

            if ($inserted === 0) {
                WebhookEvent::query()->whereKey($eventId)->update([
                    'duplicate_deliveries' => DB::raw('duplicate_deliveries + 1'),
                    'last_received_at' => now(),
                ]);

                return self::DUPLICATE;
            }

            if (! str_starts_with($type, 'generation.') || ! is_array($object)) {
                return $this->finish($eventId, $type === 'ping' ? WebhookEvent::PING : WebhookEvent::IGNORED);
            }

            // Go by the status inside the generation object, not the event type.
            $snapshot = GenerationSnapshot::fromArray($object);
            $generation = $this->findGeneration($snapshot);

            if ($generation === null) {
                Log::warning('Pixelforge webhook for a generation we do not know.', ['event_id' => $eventId, 'generation' => $snapshot->id]);

                return $this->finish($eventId, WebhookEvent::UNMATCHED);
            }

            $result = $this->machine->apply($generation, $snapshot);

            return $this->finish($eventId, $result->value, $generation);
        });
    }

    /** Our id travels in metadata, so even an event that beats the create response finds its row. */
    private function findGeneration(GenerationSnapshot $snapshot): ?Generation
    {
        $ulid = $snapshot->localGenerationId();

        if ($ulid !== null) {
            $generation = Generation::query()->where('ulid', $ulid)->first();

            if ($generation !== null) {
                return $generation;
            }
        }

        return Generation::query()->where('provider_id', $snapshot->id)->first();
    }

    private function finish(string $eventId, string $outcome, ?Generation $generation = null): string
    {
        WebhookEvent::query()->whereKey($eventId)->update([
            'outcome' => $outcome,
            'generation_id' => $generation?->id,
        ]);

        return $outcome;
    }
}
