<?php

namespace App\Generations;

use App\Credits\CreditLedger;
use App\Models\Generation;
use App\Pixelforge\GenerationSnapshot;
use App\Pricing\PricingCalculator;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Every change to a generation's status goes through here, whoever reports it: the
 * create response, a webhook, a duplicate webhook, a poll.
 *
 * Rules:
 * 1. Statuses only move forward (pending < queued < processing < succeeded = failed);
 *    anything else is ignored. So a late "processing" after "succeeded" does nothing.
 *    One exception: a failure that was only our own give-up (GAVE_UP) yields to
 *    Pixelforge saying it succeeded, because then Pixelforge has billed it.
 * 2. The generation row is locked for the whole change, so two reports about the same
 *    generation are applied one after the other, never interleaved.
 * 3. Money is recorded once, on the move into a final status: the actual price on
 *    success, zero on failure. The ledger's unique index is a second, independent guard.
 */
final class GenerationStateMachine
{
    /**
     * The error code of a generation the reconciler stopped trying to submit because
     * Pixelforge never answered. That failure is our guess, not Pixelforge's word.
     */
    public const string GAVE_UP = 'provider_unreachable';

    public function __construct(
        private readonly PricingCalculator $pricing,
        private readonly CreditLedger $ledger,
    ) {}

    public function apply(Generation $generation, GenerationSnapshot $snapshot): TransitionResult
    {
        return DB::transaction(function () use ($generation, $snapshot) {
            $locked = $this->lock($generation);

            $this->recordProviderFacts($locked, $snapshot);

            // The one exception to "final is final": if we gave up and Pixelforge later
            // says it made the image, it billed us for it, so the user is charged.
            if ($this->overturnsOurGiveUp($locked, $snapshot)) {
                $locked->error_code = null;
                $locked->error_message = null;
                $this->succeed($locked, $snapshot);
                $locked->save();
                $this->refresh($generation, $locked);

                return TransitionResult::Applied;
            }

            if (! $locked->status->canMoveTo($snapshot->status)) {
                $locked->save();
                $this->refresh($generation, $locked);

                return TransitionResult::Ignored;
            }

            match ($snapshot->status) {
                GenerationStatus::Queued, GenerationStatus::Pending => $locked->status = GenerationStatus::Queued,
                GenerationStatus::Processing => $this->markProcessing($locked, $snapshot),
                GenerationStatus::Succeeded => $this->succeed($locked, $snapshot),
                GenerationStatus::Failed => $this->fail(
                    $locked,
                    $snapshot->errorCode ?? 'generation_failed',
                    $snapshot->errorMessage ?? 'Pixelforge could not produce this image.',
                    $snapshot,
                ),
            };

            $locked->save();
            $this->refresh($generation, $locked);

            return TransitionResult::Applied;
        });
    }

    /**
     * Pixelforge refused the request outright (content policy, quota, limits after our
     * retries), so nothing was created at Pixelforge and nothing is owed. Only possible
     * while we have not heard that Pixelforge accepted it.
     */
    public function failBeforeAcceptance(Generation $generation, string $code, string $message): TransitionResult
    {
        return DB::transaction(function () use ($generation, $code, $message) {
            $locked = $this->lock($generation);

            if ($locked->status !== GenerationStatus::Pending) {
                return TransitionResult::Ignored;
            }

            $this->fail($locked, $code, $message);
            $locked->save();
            $this->refresh($generation, $locked);

            return TransitionResult::Applied;
        });
    }

    private function overturnsOurGiveUp(Generation $generation, GenerationSnapshot $snapshot): bool
    {
        return $generation->status === GenerationStatus::Failed
            && $generation->error_code === self::GAVE_UP
            && $snapshot->status === GenerationStatus::Succeeded;
    }

    private function lock(Generation $generation): Generation
    {
        return Generation::query()->whereKey($generation->getKey())->lockForUpdate()->firstOrFail();
    }

    /** Facts that are true whatever the status: who Pixelforge says it is and its fixed rates. */
    private function recordProviderFacts(Generation $generation, GenerationSnapshot $snapshot): void
    {
        $generation->provider_id ??= $snapshot->id;
        $generation->rates ??= $snapshot->rates?->toArray();
        $generation->provider_created_at ??= $snapshot->createdAt;
        $generation->last_synced_at = now();
    }

    private function markProcessing(Generation $generation, GenerationSnapshot $snapshot): void
    {
        $generation->status = GenerationStatus::Processing;
        $generation->started_at = $snapshot->startedAt ?? now();
    }

    private function succeed(Generation $generation, GenerationSnapshot $snapshot): void
    {
        if ($snapshot->usage === null || $snapshot->rates === null) {
            throw new InvalidArgumentException("Generation {$snapshot->id} succeeded without usage or rates.");
        }

        $cost = $this->pricing->providerCost($snapshot->usage, $snapshot->rates);
        $price = $this->pricing->userPrice($cost);

        $generation->status = GenerationStatus::Succeeded;
        $generation->input_text_tokens = $snapshot->usage->inputText;
        $generation->input_image_tokens = $snapshot->usage->inputImage;
        $generation->output_tokens = $snapshot->usage->output;
        $generation->reasoning_tokens = $snapshot->usage->reasoning;
        $generation->provider_cost_nanos = $cost;
        $generation->charge_nanos = $price;
        $generation->image_url = $snapshot->imageUrl;
        $generation->image_url_expires_at = $snapshot->imageUrlExpiresAt;
        $generation->started_at ??= $snapshot->startedAt;
        // Pixelforge bills on the UTC day the generation COMPLETED; the report uses this.
        $generation->completed_at = $snapshot->completedAt ?? now();
        $generation->save();

        $this->ledger->charge($generation, $price);
    }

    private function fail(Generation $generation, string $code, string $message, ?GenerationSnapshot $snapshot = null): void
    {
        $generation->status = GenerationStatus::Failed;
        $generation->provider_cost_nanos = 0;
        $generation->charge_nanos = 0;
        $generation->error_code = $code;
        $generation->error_message = $message;
        $generation->started_at ??= $snapshot?->startedAt;
        $generation->completed_at = $snapshot->completedAt ?? now();
    }

    /** Keep the caller's model in step with what was written. */
    private function refresh(Generation $generation, Generation $locked): void
    {
        $generation->setRawAttributes($locked->getAttributes(), true);
    }
}
