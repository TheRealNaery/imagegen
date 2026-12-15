<?php

namespace App\Jobs;

use App\Generations\GenerationStateMachine;
use App\Generations\GenerationStatus;
use App\Generations\SubmissionProblem;
use App\Models\Generation;
use App\Pixelforge\Exceptions\LocalRateLimitReached;
use App\Pixelforge\Exceptions\PixelforgeApiError;
use App\Pixelforge\Exceptions\PixelforgeException;
use App\Pixelforge\PixelforgeClient;
use DateTimeInterface;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Sends one pending generation to Pixelforge, and keeps trying for as long as that is
 * safe and sensible.
 *
 * Every try sends the same body with Idempotency-Key = our ulid, so Pixelforge creates
 * at most one generation however many times we ask. Our ulid also goes in metadata, so a
 * webhook that beats the create response can still be matched.
 *
 * The one rule about money: once a try may have reached Pixelforge without a clear answer,
 * the generation might exist and be billed, so this job never fails it. Only Pixelforge's
 * own word (a replay, a webhook, a poll) or the reconciler's overall cap can end it.
 */
final class SubmitGenerationToPixelforge implements ShouldQueueAfterCommit
{
    use Queueable;

    /** Busy or unanswered tries this job makes before it gives up (busy) or leaves it to the reconciler (unknown). */
    public const int MAX_ATTEMPTS = 5;

    /** Tries in all, counting the reconciler's re-sends, before a generation is failed for free. */
    public const int MAX_TOTAL_ATTEMPTS = 20;

    public const int MAX_BACKOFF_SECONDS = 60;

    /** Pixelforge allows 3 queued or processing generations per account; it says to retry after 5 s. */
    public const int PIXELFORGE_CONCURRENCY = 3;

    public const int SLOT_WAIT_SECONDS = 5;

    /** Unexpected exceptions (not Pixelforge's answers) before the job stops. */
    public int $maxExceptions = 5;

    public int $timeout = 60;

    public function __construct(public readonly int $generationId) {}

    /** Waiting for a free slot is not a failure, so the job is bounded by time, not tries. */
    public function retryUntil(): DateTimeInterface
    {
        return now()->addMinutes(30);
    }

    /** @return list<int> delays after an unexpected exception */
    public function backoff(): array
    {
        return [5, 15, 30, 60];
    }

    /**
     * One submission per generation at a time. The reconciler can queue a second job for a
     * generation whose first is still waiting, and with several workers the two would
     * race on the "may already exist" mark. The lock outlives the job's timeout, so a
     * crashed worker's lock still expires.
     *
     * @return list<WithoutOverlapping>
     */
    public function middleware(): array
    {
        return [
            (new WithoutOverlapping((string) $this->generationId))
                ->releaseAfter(self::SLOT_WAIT_SECONDS)
                ->expireAfter($this->timeout * 2),
        ];
    }

    public function handle(PixelforgeClient $client, GenerationStateMachine $machine): void
    {
        $generation = Generation::query()->find($this->generationId);

        // Already accepted (perhaps by an early webhook) or already finished: nothing to send.
        if ($generation === null || $generation->status !== GenerationStatus::Pending) {
            return;
        }

        if ($this->pixelforgeIsFull()) {
            $generation->forceFill(['last_submit_attempt_at' => now()])->save();
            $this->release(self::SLOT_WAIT_SECONDS);

            return;
        }

        $mayAlreadyExist = $generation->submit_outcome_unknown;

        // Write-ahead: until Pixelforge answers, assume this try may create the generation.
        // If the worker dies mid-request, the mark stays and nobody fails it by mistake.
        $generation->forceFill(['submit_outcome_unknown' => true, 'last_submit_attempt_at' => now()])->save();

        try {
            $snapshot = $client->createGeneration($this->payload($generation), $generation->ulid);
        } catch (PixelforgeException $exception) {
            $this->handleProblem($generation, $machine, $exception, $mayAlreadyExist);

            return;
        }

        // Accepted (or replayed, possibly already finished): the state machine records it.
        $machine->apply($generation, $snapshot);
    }

    /** The job ran out of time or hit too many unexpected errors. */
    public function failed(?Throwable $exception): void
    {
        $generation = Generation::query()->find($this->generationId);

        if ($generation === null || $generation->status !== GenerationStatus::Pending) {
            return;
        }

        if ($generation->submit_outcome_unknown) {
            Log::warning('Generation submission stopped with its outcome unknown; the reconciler will resend it.', [
                'generation' => $generation->ulid,
                'error' => $exception?->getMessage(),
            ]);

            return;
        }

        app(GenerationStateMachine::class)->failBeforeAcceptance(
            $generation,
            'provider_unavailable',
            'Pixelforge stayed too busy to take this request. You were not charged.',
        );
    }

    /** @return array<string, mixed> */
    private function payload(Generation $generation): array
    {
        $payload = [
            'prompt' => $generation->prompt,
            'size' => $generation->size->value,
            'quality' => $generation->quality->value,
            'metadata' => ['generation_id' => $generation->ulid],
        ];

        if ($generation->reference_images !== []) {
            $payload['reference_images'] = $generation->reference_images;
        }

        return $payload;
    }

    private function handleProblem(Generation $generation, GenerationStateMachine $machine, PixelforgeException $exception, bool $mayAlreadyExist): void
    {
        $problem = SubmissionProblem::of($exception);

        // Pixelforge answered that THIS try created nothing, so the mark goes back to what
        // earlier tries left. Only an unanswered try keeps it.
        if ($problem !== SubmissionProblem::OutcomeUnknown) {
            $generation->forceFill(['submit_outcome_unknown' => $mayAlreadyExist])->save();
        }

        match ($problem) {
            SubmissionProblem::HeldBack => $this->release($exception instanceof LocalRateLimitReached ? $exception->retryAfter : self::SLOT_WAIT_SECONDS),
            SubmissionProblem::NoFreeSlot => $this->release($this->retryAfter($exception) ?? self::SLOT_WAIT_SECONDS),
            SubmissionProblem::Busy => $this->retryLater($generation, $machine, $exception),
            SubmissionProblem::OutcomeUnknown => $this->retryLater($generation, $machine, $exception),
            SubmissionProblem::Refused => $this->refuse($generation, $machine, $exception, $mayAlreadyExist),
        };
    }

    private function refuse(Generation $generation, GenerationStateMachine $machine, PixelforgeException $exception, bool $mayAlreadyExist): void
    {
        assert($exception instanceof PixelforgeApiError);

        // A refusal about the account (quota, key) does not prove an earlier, unanswered
        // try created nothing. Keep it pending and ask again later instead.
        if ($mayAlreadyExist && ! SubmissionProblem::refusesTheRequestItself($exception)) {
            $this->retryLater($generation, $machine, $exception);

            return;
        }

        if (! in_array($exception->errorCode, ['content_policy_violation', 'validation_failed', 'daily_limit_exceeded'], true)) {
            Log::error('Pixelforge refused a generation for a reason the app should not cause.', [
                'generation' => $generation->ulid,
                'status' => $exception->status,
                'code' => $exception->errorCode,
                'message' => $exception->getMessage(),
            ]);
        }

        $machine->failBeforeAcceptance($generation, $exception->errorCode, SubmissionProblem::refusalMessage($exception));
    }

    /** A counted try: back off and retry, and after MAX_ATTEMPTS stop. */
    private function retryLater(Generation $generation, GenerationStateMachine $machine, PixelforgeException $exception): void
    {
        $attempt = $generation->submit_attempts + 1;
        $generation->forceFill(['submit_attempts' => $attempt])->save();

        if ($attempt < self::MAX_ATTEMPTS) {
            $this->release($this->backoffFor($attempt, $this->retryAfter($exception)));

            return;
        }

        if ($generation->submit_outcome_unknown) {
            Log::warning('Pixelforge gave no clear answer after several tries; the reconciler will resend it.', [
                'generation' => $generation->ulid,
                'attempts' => $attempt,
                'error' => $exception->getMessage(),
            ]);

            return;
        }

        $machine->failBeforeAcceptance(
            $generation,
            'provider_unavailable',
            'Pixelforge stayed too busy to take this request. You were not charged.',
        );
    }

    /** Wait at least what Pixelforge asked, doubling each try (2, 4, 8, 16 s), never more than a minute. */
    private function backoffFor(int $attempt, ?int $retryAfter): int
    {
        return min(self::MAX_BACKOFF_SECONDS, max($retryAfter ?? 0, 2 ** $attempt));
    }

    private function retryAfter(PixelforgeException $exception): ?int
    {
        return $exception instanceof PixelforgeApiError ? $exception->retryAfter : null;
    }

    /** Our own count of the account's slots in use, so we don't spend requests on certain 429s. */
    private function pixelforgeIsFull(): bool
    {
        return Generation::query()
            ->whereIn('status', [GenerationStatus::Queued->value, GenerationStatus::Processing->value])
            ->count() >= self::PIXELFORGE_CONCURRENCY;
    }
}
