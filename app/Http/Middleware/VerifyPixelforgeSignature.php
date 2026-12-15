<?php

namespace App\Http\Middleware;

use App\Pixelforge\WebhookSignature;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/** Anyone can POST to the webhook URL: only signed, fresh requests get through. */
class VerifyPixelforgeSignature
{
    public function __construct(private readonly WebhookSignature $signature) {}

    public function handle(Request $request, Closure $next): Response
    {
        // Verify the raw body, before anything decodes it.
        if (! $this->signature->verify($request->getContent(), $request->header('Pixelforge-Signature'))) {
            Log::warning('Rejected a Pixelforge webhook with a missing, invalid or stale signature.', [
                'event_id' => $request->header('Pixelforge-Event-Id'),
                'ip' => $request->ip(),
            ]);

            return response()->json(['error' => 'invalid_signature'], 400);
        }

        return $next($request);
    }
}
