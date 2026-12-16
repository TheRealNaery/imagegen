<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\ReferenceUploadFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A reference image a user uploaded, re-saved as WebP. Its signed link works for a day,
 * and the row is pruned an hour after that.
 *
 * @property int $id
 * @property string $ulid
 * @property int $user_id
 * @property int $width
 * @property int $height
 * @property string $data base64 WebP
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read User $user
 */
#[Fillable(['width', 'height', 'data'])]
#[Hidden(['data'])]
class ReferenceUpload extends Model
{
    /** @use HasFactory<ReferenceUploadFactory> */
    use HasFactory, HasUlids, MassPrunable;

    /** How long a signed link works, in hours. Pixelforge's own image links last as long. */
    public const int LINK_HOURS = 24;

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
            'width' => 'integer',
            'height' => 'integer',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * An hour after its link expires. Deleted in one query: the rows are too big to load
     * a thousand at a time, as plain Prunable would.
     *
     * @return Builder<static>
     */
    public function prunable(): Builder
    {
        return static::query()->where('created_at', '<', now()->subHours(self::LINK_HOURS + 1));
    }
}
