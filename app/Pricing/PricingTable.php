<?php

namespace App\Pricing;

use InvalidArgumentException;

/**
 * Everything needed to estimate a price before submitting, as published by
 * GET /v1/pricing: the current rates and how many tokens each part of a request uses.
 */
final readonly class PricingTable
{
    /**
     * @param  array<string, array<string, int>>  $outputTokens  quality => size => tokens
     * @param  array<string, array{min: int, max: int}>  $reasoningTokens  quality => range
     */
    public function __construct(
        public Rates $rates,
        public int $charactersPerTextToken,
        public string $textTokenVariance,
        public int $perReferenceImage,
        private array $outputTokens,
        private array $reasoningTokens,
    ) {}

    /**
     * Build the table from a decoded GET /v1/pricing response, checking every number it
     * needs for every quality and size, so a bad response fails here and not mid-estimate.
     *
     * @param  array<mixed>  $body
     */
    public static function fromApi(array $body): self
    {
        $tokens = $body['tokens'] ?? null;

        if (! is_array($body['rates'] ?? null) || ! is_array($tokens)) {
            throw new InvalidArgumentException('The pricing response has no rates or token tables.');
        }

        $output = [];
        $reasoning = [];

        foreach (ImageQuality::cases() as $quality) {
            foreach (ImageSize::cases() as $size) {
                $output[$quality->value][$size->value] = self::integer($tokens, ['output', $quality->value, $size->value]);
            }

            $reasoning[$quality->value] = [
                'min' => self::integer($tokens, ['reasoning', $quality->value, 'min']),
                'max' => self::integer($tokens, ['reasoning', $quality->value, 'max']),
            ];
        }

        $variance = $tokens['text_token_variance'] ?? null;

        if (! is_int($variance) && ! is_float($variance) && ! is_string($variance)) {
            throw new InvalidArgumentException('The pricing response has no text token variance.');
        }

        return new self(
            rates: Rates::fromArray($body['rates']),
            charactersPerTextToken: self::integer($tokens, ['characters_per_text_token']),
            // JSON gives 0.15 as a float; PHP's shortest string form of it is exactly
            // "0.15", which is then used as a decimal. It never touches money directly.
            textTokenVariance: (string) $variance,
            perReferenceImage: self::integer($tokens, ['per_reference_image']),
            outputTokens: $output,
            reasoningTokens: $reasoning,
        );
    }

    public function outputTokens(ImageQuality $quality, ImageSize $size): int
    {
        return $this->outputTokens[$quality->value][$size->value]
            ?? throw new InvalidArgumentException("No output token count for {$quality->value} {$size->value}.");
    }

    /** @return array{0: int, 1: int} min and max reasoning tokens */
    public function reasoningRange(ImageQuality $quality): array
    {
        $range = $this->reasoningTokens[$quality->value]
            ?? throw new InvalidArgumentException("No reasoning range for {$quality->value}.");

        return [$range['min'], $range['max']];
    }

    /**
     * The same shape GET /v1/pricing returns, so the last good copy can be cached and
     * read back with fromApi().
     *
     * @return array<string, mixed>
     */
    public function toApiArray(): array
    {
        return [
            'rates' => $this->rates->toArray(),
            'tokens' => [
                'characters_per_text_token' => $this->charactersPerTextToken,
                'text_token_variance' => $this->textTokenVariance,
                'per_reference_image' => $this->perReferenceImage,
                'output' => $this->outputTokens,
                'reasoning' => $this->reasoningTokens,
            ],
        ];
    }

    /**
     * @param  array<mixed>  $data
     * @param  list<string>  $path
     */
    private static function integer(array $data, array $path): int
    {
        $value = $data;

        foreach ($path as $key) {
            $value = is_array($value) ? ($value[$key] ?? null) : null;
        }

        if (! is_int($value)) {
            throw new InvalidArgumentException('The pricing response has no integer at ['.implode('.', $path).'].');
        }

        return $value;
    }
}
