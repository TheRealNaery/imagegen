<?php

namespace App\Credits;

use App\Models\CreditTransaction;
use App\Models\Generation;
use App\Models\User;
use App\Support\Money;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The only code that changes a user's balance. Every change is one append-only
 * credit_transactions row plus the cached users.balance_nanos, written together under
 * a row lock on the user, so the two can never disagree.
 *
 * Holds are not rows: a generation in flight holds its maximum estimated price, and the
 * hold ends by itself when the generation reaches a final status.
 */
final class CreditLedger
{
    public function purchase(User $user, int $amountNanos, string $description): CreditTransaction
    {
        if ($amountNanos <= 0) {
            throw new InvalidArgumentException('A purchase must add credits.');
        }

        return DB::transaction(fn () => $this->record($user, CreditTransaction::PURCHASE, $amountNanos, $description));
    }

    /**
     * Charge a finished generation. The UNIQUE index on generation_id makes a second
     * charge for the same generation impossible, whatever the caller does.
     */
    public function charge(Generation $generation, int $priceNanos): CreditTransaction
    {
        if ($priceNanos < 0) {
            throw new InvalidArgumentException('A charge cannot be negative.');
        }

        return DB::transaction(fn () => $this->record(
            $generation->user,
            CreditTransaction::CHARGE,
            -$priceNanos,
            'Generation '.$generation->ulid.' ('.Money::format($priceNanos).')',
            $generation,
        ));
    }

    /** What the user's generations in flight are holding: the sum of their maximum prices. */
    public function held(User $user): int
    {
        return (int) $user->generations()->inFlight()->sum('estimate_max_nanos');
    }

    /** What the user can spend now: the balance minus what is held. */
    public function available(User $user): int
    {
        return $user->balance_nanos - $this->held($user);
    }

    private function record(User $user, string $type, int $amountNanos, string $description, ?Generation $generation = null): CreditTransaction
    {
        $locked = User::query()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();
        $locked->balance_nanos += $amountNanos;
        $locked->save();

        $user->balance_nanos = $locked->balance_nanos;

        return CreditTransaction::create([
            'user_id' => $locked->id,
            'type' => $type,
            'amount_nanos' => $amountNanos,
            'balance_after_nanos' => $locked->balance_nanos,
            'generation_id' => $generation?->id,
            'description' => $description,
        ]);
    }
}
