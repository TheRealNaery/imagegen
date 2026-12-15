<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One line of a user's credit ledger. Append-only: rows are never updated or deleted,
 * and users.balance_nanos always equals the sum of a user's rows.
 *
 * @property int $id
 * @property int $user_id
 * @property string $type purchase | charge
 * @property int $amount_nanos signed: purchases add, charges subtract
 * @property int $balance_after_nanos
 * @property int|null $generation_id
 * @property string $description
 * @property CarbonImmutable $created_at
 * @property-read User $user
 * @property-read Generation|null $generation
 */
class CreditTransaction extends Model
{
    public const string PURCHASE = 'purchase';

    public const string CHARGE = 'charge';

    public const null UPDATED_AT = null;

    /** @var list<string> */
    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'amount_nanos' => 'integer',
            'balance_after_nanos' => 'integer',
            'created_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<Generation, $this> */
    public function generation(): BelongsTo
    {
        return $this->belongsTo(Generation::class);
    }
}
