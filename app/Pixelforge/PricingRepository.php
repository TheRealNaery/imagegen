<?php

namespace App\Pixelforge;

use App\Pixelforge\Exceptions\PixelforgeException;
use App\Pixelforge\Exceptions\PricingUnavailable;
use App\Pricing\PricingTable;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

/**
 * Pixelforge's current pricing, read from GET /v1/pricing as the docs ask rather than
 * hardcoded. Cached for ten minutes; if Pixelforge cannot be reached the last good copy
 * is used, and with no copy at all estimates (and so new generations) pause.
 *
 * These rates are only used for ESTIMATES. What a generation actually costs is worked
 * out from the rates Pixelforge returns on the generation itself.
 */
final class PricingRepository
{
    public const string CACHE_KEY = 'pixelforge.pricing';

    public const string LAST_GOOD_KEY = 'pixelforge.pricing.last_good';

    private const int CACHE_SECONDS = 600;

    public function __construct(
        private readonly PixelforgeClient $client,
        private readonly Cache $cache,
    ) {}

    public function current(): PricingTable
    {
        $cached = $this->cache->get(self::CACHE_KEY);

        if (is_array($cached)) {
            return PricingTable::fromApi($cached);
        }

        try {
            $table = $this->client->pricing();
        } catch (PixelforgeException|InvalidArgumentException $exception) {
            return $this->lastGood($exception);
        }

        $this->cache->put(self::CACHE_KEY, $table->toApiArray(), self::CACHE_SECONDS);
        $this->cache->forever(self::LAST_GOOD_KEY, $table->toApiArray());

        return $table;
    }

    private function lastGood(\Throwable $exception): PricingTable
    {
        $lastGood = $this->cache->get(self::LAST_GOOD_KEY);

        if (! is_array($lastGood)) {
            throw new PricingUnavailable('Pixelforge pricing is unavailable: '.$exception->getMessage(), previous: $exception);
        }

        Log::warning('Using the last good Pixelforge pricing; the live read failed.', ['error' => $exception->getMessage()]);

        return PricingTable::fromApi($lastGood);
    }
}
