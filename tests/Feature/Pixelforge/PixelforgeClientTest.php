<?php

use App\Generations\GenerationStatus;
use App\Pixelforge\Exceptions\LocalRateLimitReached;
use App\Pixelforge\Exceptions\PixelforgeApiError;
use App\Pixelforge\Exceptions\PixelforgeUnreachable;
use App\Pixelforge\PixelforgeClient;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Fixtures\Pixelforge;

beforeEach(function () {
    config()->set('services.pixelforge.api_key', 'pf_test_key');
    config()->set('services.pixelforge.base_url', 'https://pixelforge.test/v1');
    $this->client = app(PixelforgeClient::class);
});

it('creates a generation with the bearer token, an idempotency key and only documented fields', function () {
    Http::fake([
        'pixelforge.test/v1/generations' => Http::response(Pixelforge::generation('queued', [
            'metadata' => ['generation_id' => '01JTESTULID'],
        ]), 202),
    ]);

    $snapshot = $this->client->createGeneration([
        'prompt' => 'A lighthouse',
        'size' => '1536x1024',
        'quality' => 'high',
        'reference_images' => ['https://example.com/style.png'],
        'metadata' => ['generation_id' => '01JTESTULID'],
    ], idempotencyKey: '01JTESTULID');

    expect($snapshot->id)->toBe('gen_01JC2Z8Q4N6V0M3H7X5T9R2B1K')
        ->and($snapshot->status)->toBe(GenerationStatus::Queued)
        ->and($snapshot->localGenerationId())->toBe('01JTESTULID')
        ->and($snapshot->rates?->output)->toBe('40.00');

    Http::assertSent(fn (Request $request) => $request->method() === 'POST'
        && $request->hasHeader('Authorization', 'Bearer pf_test_key')
        && $request->hasHeader('Idempotency-Key', '01JTESTULID')
        && $request['prompt'] === 'A lighthouse'
        && array_keys($request->data()) === ['prompt', 'size', 'quality', 'reference_images', 'metadata']);
});

it('reads a succeeded generation with usage, rates, image and times', function () {
    Http::fake([
        'pixelforge.test/v1/generations/gen_*' => Http::response(Pixelforge::generation('succeeded')),
    ]);

    $snapshot = $this->client->getGeneration('gen_01JC2Z8Q4N6V0M3H7X5T9R2B1K');

    expect($snapshot->status)->toBe(GenerationStatus::Succeeded)
        ->and($snapshot->usage?->reasoning)->toBe(3184)
        ->and($snapshot->imageUrl)->toStartWith('https://pixelforge.promptedit.dev/images/')
        ->and($snapshot->completedAt?->toIso8601ZuluString())->toBe('2026-11-04T14:03:29Z');
});

it('reads a failed generation with its error', function () {
    Http::fake(['pixelforge.test/v1/generations/*' => Http::response(Pixelforge::generation('failed'))]);

    $snapshot = $this->client->getGeneration('gen_x');

    expect($snapshot->status)->toBe(GenerationStatus::Failed)
        ->and($snapshot->errorCode)->toBe('generation_failed')
        ->and($snapshot->usage)->toBeNull();
});

it('turns a Pixelforge error body into an API error with its code and Retry-After', function () {
    Http::fake([
        'pixelforge.test/v1/generations' => Http::response([
            'error' => [
                'type' => 'rate_limit_error',
                'code' => 'concurrency_limit_exceeded',
                'message' => 'Too many generations queued or processing.',
            ],
        ], 429, ['Retry-After' => '5']),
    ]);

    try {
        $this->client->createGeneration(['prompt' => 'x'], 'key-1');
        $this->fail('Expected an API error.');
    } catch (PixelforgeApiError $error) {
        expect($error->status)->toBe(429)
            ->and($error->errorCode)->toBe('concurrency_limit_exceeded')
            ->and($error->errorType)->toBe('rate_limit_error')
            ->and($error->retryAfter)->toBe(5);
    }
});

it('treats a timeout or dropped connection as unreachable, because the outcome is unknown', function () {
    Http::fake(fn () => throw new ConnectionException('cURL error 28: Operation timed out'));

    $this->client->createGeneration(['prompt' => 'x'], 'key-1');
})->throws(PixelforgeUnreachable::class);

it('treats a 5xx without a Pixelforge error body as unreachable', function () {
    Http::fake(['pixelforge.test/*' => Http::response('<html>Bad gateway</html>', 502)]);

    $this->client->createGeneration(['prompt' => 'x'], 'key-1');
})->throws(PixelforgeUnreachable::class);

it('stops itself before the account-wide request limit instead of burning it', function () {
    config()->set('services.pixelforge.requests_per_minute', 2);
    $client = app(PixelforgeClient::class);
    Http::fake(['pixelforge.test/v1/generations/*' => Http::response(Pixelforge::generation('queued'))]);

    $client->getGeneration('gen_1');
    $client->getGeneration('gen_2');

    expect(fn () => $client->getGeneration('gen_3'))->toThrow(LocalRateLimitReached::class);
    Http::assertSentCount(2);
});

it('reads usage per UTC day as exact nanodollars', function () {
    Http::fake([
        'pixelforge.test/v1/usage*' => Http::response([
            'object' => 'usage',
            'start_date' => '2026-11-01',
            'end_date' => '2026-11-02',
            'data' => [
                ['date' => '2026-11-01', 'generations' => 3, 'input_text_tokens' => 41, 'input_image_tokens' => 0,
                    'output_tokens' => 3300, 'reasoning_tokens' => 2950, 'cost_usd' => '0.169080000'],
                ['date' => '2026-11-02', 'generations' => 0, 'input_text_tokens' => 0, 'input_image_tokens' => 0,
                    'output_tokens' => 0, 'reasoning_tokens' => 0, 'cost_usd' => '0.000000000'],
            ],
            'total' => ['generations' => 3, 'cost_usd' => '0.169080000'],
        ]),
    ]);

    $usage = $this->client->usage(CarbonImmutable::parse('2026-11-01'), CarbonImmutable::parse('2026-11-02'));

    expect($usage->days)->toHaveCount(2)
        ->and($usage->days['2026-11-01']->costNanos)->toBe(169_080_000)
        ->and($usage->days['2026-11-01']->generations)->toBe(3)
        ->and($usage->days['2026-11-02']->costNanos)->toBe(0)
        ->and($usage->totalCostNanos)->toBe(169_080_000);

    Http::assertSent(fn (Request $request) => str_contains($request->url(), 'start_date=2026-11-01')
        && str_contains($request->url(), 'end_date=2026-11-02'));
});

it('fetches the pricing table without an API key', function () {
    Http::fake(['pixelforge.test/v1/pricing' => Http::response(Pixelforge::pricingResponse())]);

    $table = $this->client->pricing();

    expect($table->rates->reasoning)->toBe('12.50');
    Http::assertSent(fn (Request $request) => ! $request->hasHeader('Authorization'));
});
