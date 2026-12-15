<?php

namespace App\Pixelforge;

/** One UTC day of GET /v1/usage. */
final readonly class UsageDay
{
    public function __construct(
        public string $date,
        public int $generations,
        public int $inputTextTokens,
        public int $inputImageTokens,
        public int $outputTokens,
        public int $reasoningTokens,
        public int $costNanos,
    ) {}
}
