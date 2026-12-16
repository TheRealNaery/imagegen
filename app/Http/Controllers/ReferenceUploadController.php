<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreReferenceUploadRequest;
use App\Models\ReferenceUpload;
use App\References\ReferenceLink;
use App\References\StoreReferenceUpload;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Symfony\Component\HttpFoundation\Response;

/**
 * Reference images uploaded from the generate form, beyond the brief's URL field. The
 * upload becomes a signed link that is used exactly like a pasted URL.
 */
class ReferenceUploadController extends Controller implements HasMiddleware
{
    /** Switched off, both routes answer 404 before the upload or the image is read. */
    public static function middleware(): array
    {
        return [
            new Middleware(function (Request $request, Closure $next): Response {
                abort_unless(config()->boolean('app.reference_uploads'), 404);

                return $next($request);
            }),
        ];
    }

    /**
     * Keep the image and hand back its signed link for the form.
     */
    public function store(StoreReferenceUploadRequest $request, StoreReferenceUpload $store): JsonResponse
    {
        /** @var UploadedFile $file */
        $file = $request->file('image');
        $upload = $store->handle($request->user(), $file);

        return response()->json([
            'url' => ReferenceLink::for($upload),
            'width' => $upload->width,
            'height' => $upload->height,
            'expires_at' => $upload->created_at?->addHours(ReferenceUpload::LINK_HOURS)->toIso8601String(),
        ], 201);
    }

    /**
     * Serve the image to whoever holds a valid link: the user's browser for the
     * thumbnail, or a provider that fetches references. The route has checked the signature.
     */
    public function show(string $ulid): Response
    {
        $upload = ReferenceUpload::query()->where('ulid', strtolower($ulid))->firstOrFail();
        $bytes = (string) base64_decode($upload->data, true);

        return response($bytes, 200, [
            'Content-Type' => 'image/webp',
            'Content-Length' => (string) strlen($bytes),
            'Content-Disposition' => 'inline; filename="reference.webp"',
            'Cache-Control' => 'private, max-age=3600',
            'X-Content-Type-Options' => 'nosniff',
            'X-Robots-Tag' => 'noindex',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
        ]);
    }
}
