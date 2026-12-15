<?php

namespace Tests\Fixtures;

use Carbon\CarbonImmutable;

/**
 * Pixelforge payloads, copied from the shapes in the API docs
 * (https://pixelforge.promptedit.dev/docs) so tests speak the provider's language.
 */
final class Pixelforge
{
    /**
     * GET /v1/usage in the documented shape. Every day of the range is present, with
     * zeros where nothing was billed, as Pixelforge does.
     *
     * @param  array<string, array{generations?: int, input_text_tokens?: int, input_image_tokens?: int, output_tokens?: int, reasoning_tokens?: int, cost_usd?: string}>  $billed  keyed by YYYY-MM-DD
     */
    public static function usage(string $start, string $end, array $billed = []): array
    {
        $data = [];

        for ($day = CarbonImmutable::parse($start); $day->toDateString() <= $end; $day = $day->addDay()) {
            $data[] = [
                'date' => $day->toDateString(),
                'generations' => 0,
                'input_text_tokens' => 0,
                'input_image_tokens' => 0,
                'output_tokens' => 0,
                'reasoning_tokens' => 0,
                'cost_usd' => '0.000000000',
                ...($billed[$day->toDateString()] ?? []),
            ];
        }

        return ['object' => 'usage', 'start_date' => $start, 'end_date' => $end, 'data' => $data];
    }

    /** GET /v1/pricing, exactly as documented. */
    public static function pricingResponse(): array
    {
        return [
            'object' => 'pricing',
            'currency' => 'usd',
            'unit' => 'per_1m_tokens',
            'rates' => self::rates(),
            'tokens' => [
                'characters_per_text_token' => 4,
                'text_token_variance' => 0.15,
                'per_reference_image' => 765,
                'output' => [
                    'low' => ['1024x1024' => 280, '1536x1024' => 420, '1024x1536' => 420],
                    'medium' => ['1024x1024' => 1100, '1536x1024' => 1650, '1024x1536' => 1650],
                    'high' => ['1024x1024' => 4300, '1536x1024' => 6450, '1024x1536' => 6450],
                ],
                'reasoning' => [
                    'low' => ['min' => 0, 'max' => 500],
                    'medium' => ['min' => 200, 'max' => 2000],
                    'high' => ['min' => 1000, 'max' => 8000],
                ],
            ],
        ];
    }

    /** @return array<string, string> */
    public static function rates(): array
    {
        return [
            'input_text_tokens' => '5.00',
            'input_image_tokens' => '10.00',
            'output_tokens' => '40.00',
            'reasoning_tokens' => '12.50',
        ];
    }

    /**
     * A generation object in the given status. Succeeded ones carry usage and an image,
     * failed ones an error, as the docs show.
     */
    public static function generation(string $status, array $overrides = []): array
    {
        $base = [
            'id' => 'gen_01JC2Z8Q4N6V0M3H7X5T9R2B1K',
            'object' => 'generation',
            'status' => $status,
            'prompt' => 'A lighthouse on a cliff at dawn, oil painting',
            'size' => '1536x1024',
            'quality' => 'high',
            'reference_images' => ['https://example.com/style.png'],
            'metadata' => [],
            'image_url' => null,
            'image_url_expires_at' => null,
            'usage' => null,
            'rates' => self::rates(),
            'error' => null,
            'created_at' => '2026-11-04T14:03:11Z',
            'started_at' => in_array($status, ['processing', 'succeeded', 'failed'], true) ? '2026-11-04T14:03:13Z' : null,
            'completed_at' => in_array($status, ['succeeded', 'failed'], true) ? '2026-11-04T14:03:29Z' : null,
        ];

        if ($status === 'succeeded') {
            $base['image_url'] = 'https://pixelforge.promptedit.dev/images/gen_01JC2Z8Q4N6V0M3H7X5T9R2B1K.png?expires=1762351409&signature=abc';
            $base['image_url_expires_at'] = '2026-11-05T14:03:29Z';
            $base['usage'] = [
                'input_text_tokens' => 12,
                'input_image_tokens' => 765,
                'output_tokens' => 6450,
                'reasoning_tokens' => 3184,
                'total_tokens' => 10411,
            ];
        }

        if ($status === 'failed') {
            $base['error'] = [
                'code' => 'generation_failed',
                'message' => "The model couldn't produce an image for this prompt. You were not charged.",
            ];
        }

        return array_replace($base, $overrides);
    }

    /** A webhook event wrapping a generation object. */
    public static function event(string $id, string $type, array $generation): array
    {
        return [
            'id' => $id,
            'object' => 'event',
            'type' => $type,
            'created_at' => '2026-11-04T14:03:29Z',
            'data' => ['object' => $generation],
        ];
    }

    /** The Pixelforge-Signature header for a raw body. */
    public static function signature(string $rawBody, string $secret, ?int $timestamp = null): string
    {
        $timestamp ??= time();

        return 't='.$timestamp.',v1='.hash_hmac('sha256', $timestamp.'.'.$rawBody, $secret);
    }
}
