<?php

namespace App\References;

use App\Models\ReferenceUpload;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;

/**
 * The signed link to an uploaded reference image. It is made once, at upload, and stored
 * as the reference like any pasted URL: a retry must send Pixelforge the same body under
 * the same Idempotency-Key, so a link is never re-signed later.
 */
final class ReferenceLink
{
    public static function for(ReferenceUpload $upload): string
    {
        return URL::temporarySignedRoute(
            'references.show',
            $upload->created_at?->addHours(ReferenceUpload::LINK_HOURS) ?? now()->addHours(ReferenceUpload::LINK_HOURS),
            ['ulid' => $upload->ulid],
        );
    }

    /**
     * Whether a reference URL points at one of our uploads that can no longer be opened:
     * expired, changed, or already pruned. Any other URL is the user's own business.
     */
    public static function isDead(string $url): bool
    {
        $parts = parse_url($url);

        if (! is_array($parts) || self::host($parts['host'] ?? '') !== self::host((string) parse_url(URL::to('/'), PHP_URL_HOST))
            || preg_match('#^/references/([0-9a-z]{26})$#i', $parts['path'] ?? '', $match) !== 1) {
            return false;
        }

        return ! URL::hasValidSignature(Request::create($url))
            || ! ReferenceUpload::query()->where('ulid', strtolower($match[1]))->exists();
    }

    /** Hosts compare without case or a trailing dot, so a respelled link is still recognised. */
    private static function host(string $host): string
    {
        return rtrim(strtolower($host), '.');
    }
}
