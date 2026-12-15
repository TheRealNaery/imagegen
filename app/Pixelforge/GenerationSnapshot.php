<?php

namespace App\Pixelforge;

use App\Generations\GenerationStatus;
use App\Pricing\Rates;
use App\Pricing\TokenUsage;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * A Pixelforge generation object as it was at one moment: from the create response,
 * a GET, or a webhook's data.object.
 */
final readonly class GenerationSnapshot
{
    /** @param  array<string, string>  $metadata */
    public function __construct(
        public string $id,
        public GenerationStatus $status,
        public array $metadata,
        public ?Rates $rates,
        public ?TokenUsage $usage,
        public ?string $imageUrl,
        public ?CarbonImmutable $imageUrlExpiresAt,
        public ?string $errorCode,
        public ?string $errorMessage,
        public ?CarbonImmutable $createdAt,
        public ?CarbonImmutable $startedAt,
        public ?CarbonImmutable $completedAt,
    ) {}

    /** @param  array<mixed>  $generation */
    public static function fromArray(array $generation): self
    {
        $id = $generation['id'] ?? null;
        $status = GenerationStatus::tryFrom(is_string($generation['status'] ?? null) ? $generation['status'] : '');

        if (! is_string($id) || ! str_starts_with($id, 'gen_') || $status === null || $status === GenerationStatus::Pending) {
            throw new InvalidArgumentException('Not a Pixelforge generation object.');
        }

        $metadata = is_array($generation['metadata'] ?? null)
            ? array_filter($generation['metadata'], fn ($value, $key) => is_string($key) && is_string($value), ARRAY_FILTER_USE_BOTH)
            : [];
        $error = is_array($generation['error'] ?? null) ? $generation['error'] : [];

        return new self(
            id: $id,
            status: $status,
            metadata: $metadata,
            rates: is_array($generation['rates'] ?? null) ? Rates::fromArray($generation['rates']) : null,
            usage: is_array($generation['usage'] ?? null) ? TokenUsage::fromArray($generation['usage']) : null,
            imageUrl: self::string($generation, 'image_url'),
            imageUrlExpiresAt: self::time($generation, 'image_url_expires_at'),
            errorCode: self::string($error, 'code'),
            errorMessage: self::string($error, 'message'),
            createdAt: self::time($generation, 'created_at'),
            startedAt: self::time($generation, 'started_at'),
            completedAt: self::time($generation, 'completed_at'),
        );
    }

    /** Our own generation id, sent as metadata so webhooks can be matched before the create call returns. */
    public function localGenerationId(): ?string
    {
        return $this->metadata['generation_id'] ?? null;
    }

    /** @param  array<mixed>  $data */
    private static function string(array $data, string $key): ?string
    {
        return is_string($data[$key] ?? null) ? $data[$key] : null;
    }

    /** @param  array<mixed>  $data */
    private static function time(array $data, string $key): ?CarbonImmutable
    {
        $value = self::string($data, $key);

        return $value === null ? null : CarbonImmutable::parse($value)->utc();
    }
}
