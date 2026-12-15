<?php

namespace App\Models;

use App\Generations\GenerationStatus;
use App\Pricing\ImageQuality;
use App\Pricing\ImageSize;
use App\Pricing\TokenUsage;
use Carbon\CarbonImmutable;
use Database\Factories\GenerationFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * One image generation a user asked for, and everything we know about it.
 *
 * @property int $id
 * @property string $ulid
 * @property int $user_id
 * @property string|null $provider_id
 * @property GenerationStatus $status
 * @property string $prompt
 * @property ImageSize $size
 * @property ImageQuality $quality
 * @property list<string> $reference_images
 * @property int $estimate_min_nanos
 * @property int $estimate_max_nanos
 * @property array<string, string>|null $rates
 * @property int|null $input_text_tokens
 * @property int|null $input_image_tokens
 * @property int|null $output_tokens
 * @property int|null $reasoning_tokens
 * @property int|null $provider_cost_nanos
 * @property int|null $charge_nanos
 * @property string|null $image_url
 * @property CarbonImmutable|null $image_url_expires_at
 * @property string|null $error_code
 * @property string|null $error_message
 * @property int $submit_attempts
 * @property bool $submit_outcome_unknown
 * @property CarbonImmutable|null $last_submit_attempt_at
 * @property CarbonImmutable|null $provider_created_at
 * @property CarbonImmutable|null $started_at
 * @property CarbonImmutable|null $completed_at
 * @property CarbonImmutable|null $last_synced_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read User $user
 */
#[Fillable(['user_id', 'prompt', 'size', 'quality', 'reference_images', 'estimate_min_nanos', 'estimate_max_nanos'])]
class Generation extends Model
{
    /** @use HasFactory<GenerationFactory> */
    use HasFactory, HasUlids;

    protected $attributes = [
        'status' => 'pending',
    ];

    /** @return list<string> */
    public function uniqueIds(): array
    {
        return ['ulid'];
    }

    public function getRouteKeyName(): string
    {
        return 'ulid';
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'status' => GenerationStatus::class,
            'size' => ImageSize::class,
            'quality' => ImageQuality::class,
            'reference_images' => 'array',
            'rates' => 'array',
            'estimate_min_nanos' => 'integer',
            'estimate_max_nanos' => 'integer',
            'provider_cost_nanos' => 'integer',
            'charge_nanos' => 'integer',
            'submit_outcome_unknown' => 'boolean',
            'image_url_expires_at' => 'datetime',
            'last_submit_attempt_at' => 'datetime',
            'provider_created_at' => 'datetime',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
            'last_synced_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return HasOne<CreditTransaction, $this> */
    public function charge(): HasOne
    {
        return $this->hasOne(CreditTransaction::class);
    }

    /** @param  Builder<self>  $query */
    public function scopeInFlight(Builder $query): void
    {
        $query->whereIn('status', GenerationStatus::inFlightValues());
    }

    public function usage(): ?TokenUsage
    {
        if ($this->input_text_tokens === null || $this->input_image_tokens === null
            || $this->output_tokens === null || $this->reasoning_tokens === null) {
            return null;
        }

        return new TokenUsage($this->input_text_tokens, $this->input_image_tokens, $this->output_tokens, $this->reasoning_tokens);
    }

    public function imageHasExpired(): bool
    {
        return $this->image_url_expires_at !== null && $this->image_url_expires_at->isPast();
    }
}
