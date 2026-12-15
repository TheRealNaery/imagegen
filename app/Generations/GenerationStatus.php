<?php

namespace App\Generations;

/**
 * Where a generation is in its life. `pending` is ours alone: saved and held, but not
 * yet accepted by Pixelforge. The other four are Pixelforge's statuses.
 *
 * Statuses only move forward (by rank), and the two final ones never change. That one
 * rule is what makes duplicate and out-of-order webhooks harmless.
 */
enum GenerationStatus: string
{
    case Pending = 'pending';
    case Queued = 'queued';
    case Processing = 'processing';
    case Succeeded = 'succeeded';
    case Failed = 'failed';

    public function rank(): int
    {
        return match ($this) {
            self::Pending => 0,
            self::Queued => 1,
            self::Processing => 2,
            self::Succeeded, self::Failed => 3,
        };
    }

    public function isFinal(): bool
    {
        return $this === self::Succeeded || $this === self::Failed;
    }

    /** Only forward, and never out of a final status. */
    public function canMoveTo(self $next): bool
    {
        return ! $this->isFinal() && $next->rank() > $this->rank();
    }

    /** @return list<self> statuses whose generation still holds credits */
    public static function inFlight(): array
    {
        return [self::Pending, self::Queued, self::Processing];
    }

    /** @return list<string> */
    public static function inFlightValues(): array
    {
        return array_map(fn (self $status) => $status->value, self::inFlight());
    }

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'Sending',
            self::Queued => 'Queued',
            self::Processing => 'Processing',
            self::Succeeded => 'Succeeded',
            self::Failed => 'Failed',
        };
    }
}
