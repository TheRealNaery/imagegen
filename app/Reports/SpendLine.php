<?php

namespace App\Reports;

use App\Support\Money;
use stdClass;

/**
 * Totals for one slice of finished generations (a day, a user, or a day for one user):
 * what users were charged, what Pixelforge charged us, and the tokens behind it.
 */
final readonly class SpendLine
{
    public function __construct(
        public int $succeeded = 0,
        public int $failed = 0,
        public int $chargedNanos = 0,
        public int $providerCostNanos = 0,
        public int $inputTextTokens = 0,
        public int $inputImageTokens = 0,
        public int $outputTokens = 0,
        public int $reasoningTokens = 0,
    ) {}

    /** A row of SpendReport's grouped query. Postgres returns SUMs of bigints as strings. */
    public static function fromRow(stdClass $row): self
    {
        return new self(
            succeeded: (int) $row->succeeded,
            failed: (int) $row->failed,
            chargedNanos: (int) $row->charged_nanos,
            providerCostNanos: (int) $row->provider_cost_nanos,
            inputTextTokens: (int) $row->input_text_tokens,
            inputImageTokens: (int) $row->input_image_tokens,
            outputTokens: (int) $row->output_tokens,
            reasoningTokens: (int) $row->reasoning_tokens,
        );
    }

    public function profitNanos(): int
    {
        return $this->chargedNanos - $this->providerCostNanos;
    }

    public function plus(self $other): self
    {
        return new self(
            succeeded: $this->succeeded + $other->succeeded,
            failed: $this->failed + $other->failed,
            chargedNanos: $this->chargedNanos + $other->chargedNanos,
            providerCostNanos: $this->providerCostNanos + $other->providerCostNanos,
            inputTextTokens: $this->inputTextTokens + $other->inputTextTokens,
            inputImageTokens: $this->inputImageTokens + $other->inputImageTokens,
            outputTokens: $this->outputTokens + $other->outputTokens,
            reasoningTokens: $this->reasoningTokens + $other->reasoningTokens,
        );
    }

    /**
     * @return array{succeeded: int, failed: int, charged: array{usd: string, display: string}, provider_cost: array{usd: string, display: string}, profit: array{usd: string, display: string}, tokens: array{input_text: int, input_image: int, output: int, reasoning: int}}
     */
    public function toArray(): array
    {
        return [
            'succeeded' => $this->succeeded,
            'failed' => $this->failed,
            'charged' => Money::present($this->chargedNanos),
            'provider_cost' => Money::present($this->providerCostNanos),
            'profit' => Money::present($this->profitNanos()),
            'tokens' => [
                'input_text' => $this->inputTextTokens,
                'input_image' => $this->inputImageTokens,
                'output' => $this->outputTokens,
                'reasoning' => $this->reasoningTokens,
            ],
        ];
    }
}
