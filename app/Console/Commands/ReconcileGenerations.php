<?php

namespace App\Console\Commands;

use App\Generations\GenerationStateMachine;
use App\Generations\GenerationStatus;
use App\Jobs\SubmitGenerationToPixelforge;
use App\Models\Generation;
use App\Pixelforge\Exceptions\LocalRateLimitReached;
use App\Pixelforge\Exceptions\PixelforgeException;
use App\Pixelforge\PixelforgeClient;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The safety net for webhooks that never arrive and submissions that never got an answer.
 * Runs every minute.
 *
 * 1. Polls generations Pixelforge accepted but we have not heard about for a while, and
 *    applies what it says through the same state machine as webhooks.
 * 2. Re-sends submissions that have sat pending with no job working on them. That is safe
 *    because the idempotency key is the same: Pixelforge returns the generation if it
 *    exists, or creates it once if it does not.
 */
#[Signature('pixelforge:reconcile')]
#[Description('Poll quiet in-flight generations and resend stuck submissions')]
final class ReconcileGenerations extends Command
{
    /** Webhooks normally arrive within seconds; after this long we ask. */
    public const int QUIET_SECONDS = 45;

    /** No submission job has touched a pending generation for this long: it has no job left. */
    public const int STUCK_SUBMISSION_SECONDS = 300;

    /** Polls per run, well inside Pixelforge's 60 requests a minute. */
    public const int POLLS_PER_RUN = 20;

    public function handle(PixelforgeClient $client, GenerationStateMachine $machine): int
    {
        $polled = $this->pollQuietGenerations($client, $machine);
        [$resent, $gaveUp] = $this->resendStuckSubmissions($machine);

        $this->info("Polled {$polled}, resent {$resent}, gave up on {$gaveUp}.");

        return self::SUCCESS;
    }

    private function pollQuietGenerations(PixelforgeClient $client, GenerationStateMachine $machine): int
    {
        $quiet = Generation::query()
            ->whereIn('status', [GenerationStatus::Queued->value, GenerationStatus::Processing->value])
            ->whereNotNull('provider_id')
            ->where(fn ($query) => $query
                ->whereNull('last_synced_at')
                ->orWhere('last_synced_at', '<=', now()->subSeconds(self::QUIET_SECONDS)))
            ->orderByRaw('last_synced_at asc nulls first')
            ->limit(self::POLLS_PER_RUN)
            ->get();

        $polled = 0;

        foreach ($quiet as $generation) {
            try {
                $machine->apply($generation, $client->getGeneration((string) $generation->provider_id));
                $polled++;
            } catch (LocalRateLimitReached) {
                break; // Our request budget for this minute is spent; the next run carries on.
            } catch (PixelforgeException $exception) {
                Log::warning('Could not poll a generation; will try again next run.', [
                    'generation' => $generation->ulid,
                    'provider_id' => $generation->provider_id,
                    'error' => $exception->getMessage(),
                ]);
            } catch (Throwable $exception) {
                // Something about this one row is wrong (say, a success with no usage).
                // Report it, and move it to the back of the line in its own statement
                // (the failed apply rolled its own update back), so it cannot stop the
                // others, or the resends below, every minute.
                report($exception);
                Generation::query()->whereKey($generation->getKey())->update(['last_synced_at' => now()]);
            }
        }

        return $polled;
    }

    /** @return array{int, int} resent, gave up */
    private function resendStuckSubmissions(GenerationStateMachine $machine): array
    {
        $stuck = Generation::query()
            ->where('status', GenerationStatus::Pending->value)
            ->whereRaw('coalesce(last_submit_attempt_at, created_at) <= ?', [now()->subSeconds(self::STUCK_SUBMISSION_SECONDS)])
            ->orderBy('id')
            ->get();

        $resent = 0;
        $gaveUp = 0;

        foreach ($stuck as $generation) {
            if ($generation->submit_attempts >= SubmitGenerationToPixelforge::MAX_TOTAL_ATTEMPTS) {
                // Pixelforge never gave a clear answer in over an hour of tries. Free the
                // user's hold rather than retry forever. If Pixelforge did create it after
                // all, its success webhook still overturns this (GenerationStateMachine).
                Log::error('Giving up on a generation Pixelforge never clearly answered for.', [
                    'generation' => $generation->ulid,
                    'attempts' => $generation->submit_attempts,
                ]);
                $machine->failBeforeAcceptance(
                    $generation,
                    GenerationStateMachine::GAVE_UP,
                    'We could not get an answer from Pixelforge for this request. You were not charged.',
                );
                $gaveUp++;

                continue;
            }

            $generation->forceFill(['last_submit_attempt_at' => now()])->save();
            SubmitGenerationToPixelforge::dispatch($generation->id);
            $resent++;
        }

        return [$resent, $gaveUp];
    }
}
