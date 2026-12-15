<?php

namespace App\Pixelforge\Exceptions;

/**
 * No usable answer: a timeout, a dropped connection, or a 5xx that did not come from
 * Pixelforge's API. The outcome is UNKNOWN: a create request may or may not have been
 * accepted, so it is only ever retried with the same Idempotency-Key.
 */
final class PixelforgeUnreachable extends PixelforgeException {}
