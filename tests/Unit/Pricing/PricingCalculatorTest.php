<?php

use App\Pricing\ImageQuality;
use App\Pricing\ImageSize;
use App\Pricing\PricingCalculator;
use App\Pricing\PricingTable;
use App\Pricing\Rates;
use App\Pricing\TokenUsage;
use Tests\Fixtures\Pixelforge;

beforeEach(function () {
    $this->calculator = new PricingCalculator;
    $this->rates = Rates::fromArray(Pixelforge::rates());
    $this->table = PricingTable::fromApi(Pixelforge::pricingResponse());
});

describe('provider cost', function () {
    it('matches the usage example in the docs to the nanodollar', function () {
        // GET /v1/usage example: 41 text, 0 image, 3,300 output, 2,950 reasoning = 0.169080000
        $usage = new TokenUsage(inputText: 41, inputImage: 0, output: 3300, reasoning: 2950);

        expect($this->calculator->providerCost($usage, $this->rates))->toBe(169_080_000);
    });

    it('matches the worked maximum in the docs', function () {
        // 115 text, 1,530 image, 6,450 output, 8,000 reasoning = 0.373875000
        $usage = new TokenUsage(inputText: 115, inputImage: 1530, output: 6450, reasoning: 8000);

        expect($this->calculator->providerCost($usage, $this->rates))->toBe(373_875_000);
    });

    it('costs nothing for no tokens', function () {
        expect($this->calculator->providerCost(new TokenUsage(0, 0, 0, 0), $this->rates))->toBe(0);
    });

    it('uses the rates it is given, not the current ones', function () {
        $doubled = Rates::fromArray([
            'input_text_tokens' => '10.00',
            'input_image_tokens' => '20.00',
            'output_tokens' => '80.00',
            'reasoning_tokens' => '25.00',
        ]);
        $usage = new TokenUsage(inputText: 41, inputImage: 0, output: 3300, reasoning: 2950);

        expect($this->calculator->providerCost($usage, $doubled))->toBe(338_160_000);
    });

    it('rounds the total, once, half up, if a future rate is finer than a nanodollar per token', function () {
        $fine = Rates::fromArray([
            'input_text_tokens' => '0.0001',
            'input_image_tokens' => '0',
            'output_tokens' => '0',
            'reasoning_tokens' => '0',
        ]);

        // 0.1 nanodollar per token: 5 tokens = 0.5 -> 1, 4 tokens = 0.4 -> 0
        expect($this->calculator->providerCost(new TokenUsage(5, 0, 0, 0), $fine))->toBe(1)
            ->and($this->calculator->providerCost(new TokenUsage(4, 0, 0, 0), $fine))->toBe(0);
    });
});

describe('user price', function () {
    it('adds exactly 25 percent', function () {
        expect($this->calculator->userPrice(373_875_000))->toBe(467_343_750)
            ->and($this->calculator->userPrice(169_080_000))->toBe(211_350_000)
            ->and($this->calculator->userPrice(0))->toBe(0);
    });

    it('rounds half up to the nanodollar when 25 percent is not whole', function () {
        expect($this->calculator->userPrice(1))->toBe(1)   // 1.25
            ->and($this->calculator->userPrice(2))->toBe(3)   // 2.5
            ->and($this->calculator->userPrice(3))->toBe(4);  // 3.75
    });

    it('is always whole with the published rates, so the rounding never fires in practice', function () {
        // Every published rate is a multiple of 4 nanodollars per token.
        foreach ([[1, 0, 0, 0], [0, 1, 0, 0], [0, 0, 1, 0], [0, 0, 0, 1]] as [$t, $i, $o, $r]) {
            $cost = $this->calculator->providerCost(new TokenUsage($t, $i, $o, $r), $this->rates);
            expect($cost % 4)->toBe(0);
        }
    });
});

describe('estimate before submitting', function () {
    it('reproduces the worked maximum from the docs', function () {
        $estimate = $this->calculator->estimate(
            prompt: str_repeat('a', 400),
            size: ImageSize::Landscape,
            quality: ImageQuality::High,
            referenceImageCount: 2,
            table: $this->table,
        );

        expect($estimate->max)->toEqual(new TokenUsage(inputText: 115, inputImage: 1530, output: 6450, reasoning: 8000))
            ->and($estimate->maxCost)->toBe(373_875_000)
            ->and($estimate->maxPrice)->toBe(467_343_750);
    });

    it('gives the cheapest outcome as the minimum', function () {
        $estimate = $this->calculator->estimate(str_repeat('a', 400), ImageSize::Landscape, ImageQuality::High, 2, $this->table);

        // 85 text (100 - 15%), 1,530 image, 6,450 output, 1,000 reasoning
        expect($estimate->min)->toEqual(new TokenUsage(inputText: 85, inputImage: 1530, output: 6450, reasoning: 1000))
            ->and($estimate->minCost)->toBe(286_225_000)
            ->and($estimate->minPrice)->toBe(357_781_250);
    });

    it('counts Unicode characters, not bytes', function () {
        // 8 emoji are 32 bytes but 8 characters: ceil(8 / 4) = 2 tokens, max ceil(2.3) = 3
        $estimate = $this->calculator->estimate(str_repeat('🎨', 8), ImageSize::Square, ImageQuality::Low, 0, $this->table);

        expect($estimate->max->inputText)->toBe(3)
            ->and($estimate->min->inputText)->toBe(1);
    });

    it('rounds the text range outwards so the maximum is never too low', function () {
        // 7 characters -> 2 tokens; 2 x 1.15 = 2.3 -> 3; 2 x 0.85 = 1.7 -> 1
        $estimate = $this->calculator->estimate('a lamp.', ImageSize::Square, ImageQuality::Low, 0, $this->table);

        expect($estimate->max->inputText)->toBe(3)
            ->and($estimate->min->inputText)->toBe(1);
    });

    it('uses the output table and reasoning range for the quality and size', function () {
        $estimate = $this->calculator->estimate('cat', ImageSize::Portrait, ImageQuality::Medium, 0, $this->table);

        expect($estimate->min->output)->toBe(1650)
            ->and($estimate->max->output)->toBe(1650)
            ->and($estimate->min->reasoning)->toBe(200)
            ->and($estimate->max->reasoning)->toBe(2000)
            ->and($estimate->min->inputImage)->toBe(0);
    });

    it('bills 765 image tokens per reference image', function () {
        $estimate = $this->calculator->estimate('cat', ImageSize::Square, ImageQuality::Low, 4, $this->table);

        expect($estimate->min->inputImage)->toBe(3060)
            ->and($estimate->max->inputImage)->toBe(3060);
    });

    it('prices with the table rates', function () {
        $estimate = $this->calculator->estimate('cat', ImageSize::Square, ImageQuality::Low, 0, $this->table);

        // max: 2 text (ceil 1.15) + 280 output + 500 reasoning
        expect($estimate->maxCost)->toBe(2 * 5_000 + 280 * 40_000 + 500 * 12_500)
            ->and($estimate->maxPrice)->toBe($this->calculator->userPrice($estimate->maxCost));
    });
});

describe('the pricing table from GET /v1/pricing', function () {
    it('reads rates and token tables as documented', function () {
        expect($this->table->rates)->toEqual($this->rates)
            ->and($this->table->outputTokens(ImageQuality::High, ImageSize::Portrait))->toBe(6450)
            ->and($this->table->reasoningRange(ImageQuality::Low))->toBe([0, 500])
            ->and($this->table->perReferenceImage)->toBe(765)
            ->and($this->table->charactersPerTextToken)->toBe(4);
    });

    it('round-trips through an array so the last good copy can be cached', function () {
        expect(PricingTable::fromApi($this->table->toApiArray()))->toEqual($this->table);
    });

    it('refuses a response without rates', function () {
        PricingTable::fromApi(['object' => 'pricing']);
    })->throws(InvalidArgumentException::class);
});
