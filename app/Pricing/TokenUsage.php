<?php

namespace App\Pricing;

use InvalidArgumentException;

/** Token counts for one generation, as Pixelforge reports them in `usage`. */
final readonly class TokenUsage
{
    public function __construct(
        public int $inputText,
        public int $inputImage,
        public int $output,
        public int $reasoning,
    ) {
        foreach ([$inputText, $inputImage, $output, $reasoning] as $count) {
            if ($count < 0) {
                throw new InvalidArgumentException('Token counts cannot be negative.');
            }
        }
    }

    /** @param  array<string, mixed>  $usage  Pixelforge's `usage` object */
    public static function fromArray(array $usage): self
    {
        foreach (['input_text_tokens', 'input_image_tokens', 'output_tokens', 'reasoning_tokens'] as $key) {
            if (! is_int($usage[$key] ?? null)) {
                throw new InvalidArgumentException("Usage is missing an integer [{$key}].");
            }
        }

        return new self(
            inputText: $usage['input_text_tokens'],
            inputImage: $usage['input_image_tokens'],
            output: $usage['output_tokens'],
            reasoning: $usage['reasoning_tokens'],
        );
    }

    public function total(): int
    {
        return $this->inputText + $this->inputImage + $this->output + $this->reasoning;
    }

    /** @return array{input_text_tokens: int, input_image_tokens: int, output_tokens: int, reasoning_tokens: int} */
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
