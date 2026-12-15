<?php

namespace App\Http\Controllers;

use App\Pixelforge\WebhookProcessor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * POST /webhooks/pixelforge. The signature is already checked by middleware. Work here
 * is a few indexed queries in one transaction, well inside Pixelforge's 10-second limit,
 * so it is done inline: a 2xx then means the event is stored AND applied.
 */
class PixelforgeWebhookController extends Controller
{
    public function __invoke(Request $request, WebhookProcessor $processor): JsonResponse
    {
        $event = json_decode($request->getContent(), true);

        if (! is_array($event) || ! is_string($event['id'] ?? null) || ! is_string($event['type'] ?? null)) {
            return response()->json(['error' => 'malformed_event'], 400);
        }

        $attempt = $request->header('Pixelforge-Delivery-Attempt');

        $outcome = $processor->handle(
            event: $event,
            eventId: $event['id'],
            type: $event['type'],
            deliveryAttempt: is_numeric($attempt) ? (int) $attempt : null,
        );

        return response()->json(['received' => true, 'outcome' => $outcome]);
    }
}
