<?php

namespace App\Pixelforge;

use App\Pixelforge\Exceptions\LocalRateLimitReached;
use App\Pixelforge\Exceptions\PixelforgeApiError;
use App\Pixelforge\Exceptions\PixelforgeException;
use App\Pixelforge\Exceptions\PixelforgeUnreachable;
use App\Pricing\PricingTable;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use InvalidArgumentException;

/**
 * Thin wrapper over the Pixelforge REST API. It never retries: whether and when to retry
 * depends on what was being done, so that decision lives with the caller (the submission
 * job and the reconciler). It does tell callers precisely what happened:
 *
 * - PixelforgeApiError: Pixelforge answered with an error code (branch on errorCode);
 * - PixelforgeUnreachable: no usable answer, so the outcome is unknown;
 * - LocalRateLimitReached: we held the request back ourselves; nothing was sent.
 */
final class PixelforgeClient
{
    private const string RATE_LIMITER_KEY = 'pixelforge-api';

    public function __construct(
        private readonly string $baseUrl,
        private readonly ?string $apiKey,
        private readonly int $timeoutSeconds,
        private readonly int $connectTimeoutSeconds,
        private readonly int $requestsPerMinute,
    ) {}

    /**
     * POST /v1/generations. The idempotency key makes a retry after a timeout safe:
     * the same key returns the same generation instead of creating a second one.
     *
     * @param  array<string, mixed>  $payload
     */
    public function createGeneration(array $payload, string $idempotencyKey): GenerationSnapshot
    {
        $response = $this->send(fn (PendingRequest $http) => $http
            ->withHeaders(['Idempotency-Key' => $idempotencyKey])
            ->post('generations', $payload));

        return $this->snapshot($response);
    }

    /** GET /v1/generations/{id}: the polling fallback. */
    public function getGeneration(string $id): GenerationSnapshot
    {
        return $this->snapshot($this->send(fn (PendingRequest $http) => $http->get('generations/'.rawurlencode($id))));
    }

    /** GET /v1/usage for this key, per UTC day, inclusive of both dates (at most 92 days). */
    public function usage(CarbonImmutable $start, CarbonImmutable $end): UsageReport
    {
        $response = $this->send(fn (PendingRequest $http) => $http->get('usage', [
            'start_date' => $start->toDateString(),
            'end_date' => $end->toDateString(),
        ]));

        return UsageReport::fromArray($this->body($response));
    }

    /** GET /v1/pricing. Public, so it goes out without the key and outside our limiter. */
    public function pricing(): PricingTable
    {
        $response = $this->send(fn (PendingRequest $http) => $http->get('pricing'), authenticated: false);

        return PricingTable::fromApi($this->body($response));
    }

    /** @param  Closure(PendingRequest): Response  $request */
    private function send(Closure $request, bool $authenticated = true): Response
    {
        $http = Http::baseUrl($this->baseUrl)
            ->acceptJson()
            ->asJson()
            ->timeout($this->timeoutSeconds)
            ->connectTimeout($this->connectTimeoutSeconds)
            ->withUserAgent('imagegen/1.0');

        if ($authenticated) {
            if (blank($this->apiKey)) {
                throw new PixelforgeApiError(0, 'missing_api_key', 'configuration_error', 'PIXELFORGE_API_KEY is not set.');
            }

            $this->throttle();
            $http = $http->withToken((string) $this->apiKey);
        }

        try {
            $response = $request($http);
        } catch (ConnectionException $exception) {
            throw new PixelforgeUnreachable('Pixelforge did not answer: '.$exception->getMessage(), previous: $exception);
        }

        if ($response->successful()) {
            return $response;
        }

        throw $this->errorFrom($response);
    }

    /** Count every authenticated request against our own share of the account's per-minute limit. */
    private function throttle(): void
    {
        if (RateLimiter::tooManyAttempts(self::RATE_LIMITER_KEY, $this->requestsPerMinute)) {
            throw new LocalRateLimitReached(max(1, RateLimiter::availableIn(self::RATE_LIMITER_KEY)));
        }

        RateLimiter::hit(self::RATE_LIMITER_KEY, 60);
    }

    private function errorFrom(Response $response): PixelforgeException
    {
        $error = $response->json('error');

        if (! is_array($error) || ! is_string($error['code'] ?? null)) {
            // Not Pixelforge's own error shape: a proxy, a gateway, a crash. For a 5xx
            // we cannot know whether the request took effect.
            return $response->serverError()
                ? new PixelforgeUnreachable("Pixelforge answered HTTP {$response->status()} without an error body.")
                : new PixelforgeApiError($response->status(), 'unknown_error', 'unknown', "Pixelforge answered HTTP {$response->status()}.");
        }

        $retryAfter = $response->header('Retry-After');

        return new PixelforgeApiError(
            status: $response->status(),
            errorCode: $error['code'],
            errorType: is_string($error['type'] ?? null) ? $error['type'] : 'unknown',
            message: is_string($error['message'] ?? null) ? $error['message'] : $error['code'],
            retryAfter: is_numeric($retryAfter) ? (int) $retryAfter : null,
            param: is_string($error['param'] ?? null) ? $error['param'] : null,
        );
    }

    private function snapshot(Response $response): GenerationSnapshot
    {
        try {
            return GenerationSnapshot::fromArray($this->body($response));
        } catch (InvalidArgumentException $exception) {
            throw new PixelforgeUnreachable('Pixelforge answered with something that is not a generation.', previous: $exception);
        }
    }

    /** @return array<mixed> */
    private function body(Response $response): array
    {
        $body = $response->json();

        if (! is_array($body)) {
            throw new PixelforgeUnreachable('Pixelforge answered with a body that is not JSON.');
        }

        return $body;
    }
}
