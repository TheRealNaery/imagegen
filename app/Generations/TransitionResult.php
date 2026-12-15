<?php

namespace App\Generations;

enum TransitionResult: string
{
    /** The report moved the generation forward. */
    case Applied = 'applied';

    /** The report was old news (a duplicate, out of order, or after a final status). */
    case Ignored = 'ignored';
}
