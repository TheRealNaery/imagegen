<?php

namespace App\Pixelforge\Exceptions;

/**
 * Pixelforge answered with an error body ({"error": {"type", "code", "message"}}).
 * We know exactly what happened, so callers branch on `errorCode`, as the docs advise.
 */
final class PixelforgeApiError extends PixelforgeException
{
    public function __construct(
        public readonly int $status,
        public readonly string $errorCode,
        public readonly string $errorType,
        string $message,
        public readonly ?int $retryAfter = null,
        public readonly ?string $param = null,
    ) {
        parent::__construct($message);
    }
}
