<?php

namespace App\Pricing;

use InvalidArgumentException;

/**
 * Pixelforge's prices, in US dollars per 1M tokens, kept as the exact decimal strings
 * the API sends ("12.50"). A generation is billed at the rates fixed when it was
 * created, which come back on the generation object itself.
 */
final readonly class Rates
{
    public function __construct(
        public string $inputText,
        public string $inputImage,
        public string $output,
        public string $reasoning,
    ) {
        foreach ([$inputText, $inputImage, $output, $reasoning] as $rate) {
            if (preg_match('/^\d+(\.\d+)?$/', $rate) !== 1) {
                throw new InvalidArgumentException("Not a valid rate: [{$rate}].");
            }
        }
    }

    /** @param  array<string, mixed>  $rates  Pixelforge's `rates` object */
    public static function fromArray(array $rates): self
    {
        foreach (['input_text_tokens', 'input_image_tokens', 'output_tokens', 'reasoning_tokens'] as $key) {
            if (! is_string($rates[$key] ?? null)) {
                throw new InvalidArgumentException("Rates are missing a decimal string [{$key}].");
            }
        }

        return new self(
            inputText: $rates['input_text_tokens'],
            inputImage: $rates['input_image_tokens'],
            output: $rates['output_tokens'],
            reasoning: $rates['reasoning_tokens'],
        );
    }

    /** @return array{input_text_tokens: string, input_image_tokens: string, output_tokens: string, reasoning_tokens: string} */
    public function toArray(): array
    {
        return [
            'input_text_tokens' => $this->inputText,
            'input_image_tokens' => $this->inputImage,
            'output_tokens' => $this->output,
            'reasoning_tokens' => $this->reasoning,
        ];
    }
}
