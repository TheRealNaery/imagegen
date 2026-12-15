<?php

use App\Pixelforge\Exceptions\PricingUnavailable;
use App\Pixelforge\PricingRepository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\Fixtures\Pixelforge;

beforeEach(function () {
    config()->set('services.pixelforge.base_url', 'https://pixelforge.test/v1');
});

it('reads the current pricing from Pixelforge and caches it', function () {
    Http::fake(['pixelforge.test/v1/pricing' => Http::response(Pixelforge::pricingResponse())]);

    $first = app(PricingRepository::class)->current();
    $second = app(PricingRepository::class)->current();

    expect($first->rates->output)->toBe('40.00')
        ->and($second)->toEqual($first);
    Http::assertSentCount(1);
});

it('falls back to the last good copy when Pixelforge cannot be reached', function () {
    Http::fake(['pixelforge.test/v1/pricing' => Http::sequence()
        ->push(Pixelforge::pricingResponse())
        ->push('down', 503)]);

    $good = app(PricingRepository::class)->current();
    Cache::forget(PricingRepository::CACHE_KEY);

    expect(app(PricingRepository::class)->current())->toEqual($good);
});

it('says pricing is unavailable when there is no copy at all', function () {
    Http::fake(['pixelforge.test/v1/pricing' => Http::response('down', 503)]);

    app(PricingRepository::class)->current();
})->throws(PricingUnavailable::class);
