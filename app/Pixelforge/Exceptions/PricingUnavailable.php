<?php

namespace App\Pixelforge\Exceptions;

/** Pixelforge's pricing could not be read and no earlier copy exists, so nothing can be priced. */
final class PricingUnavailable extends PixelforgeException {}
