<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A Pixelforge webhook event we have received, stored once per event id.
 *
 * @property string $id evt_...
 * @property string $type
 * @property int|null $generation_id
 * @property string|null $provider_generation_id
 * @property int|null $delivery_attempt
 * @property string $outcome applied | ignored | unmatched | ping
 * @property int $duplicate_deliveries
 * @property array<string, mixed> $payload
 * @property CarbonImmutable $received_at
 * @property CarbonImmutable $last_received_at
 */
class WebhookEvent extends Model
{
    public const string APPLIED = 'applied';

    public const string IGNORED = 'ignored';

    public const string UNMATCHED = 'unmatched';

    public const string PING = 'ping';

    public $incrementing = false;

    public $timestamps = false;

    protected $keyType = 'string';

    /** @var list<string> */
    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'received_at' => 'datetime',
            'last_received_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Generation, $this> */
    public function generation(): BelongsTo
    {
        return $this->belongsTo(Generation::class);
    }
}
