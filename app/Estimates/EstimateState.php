<?php

namespace App\Estimates;

/**
 * The one word an estimate reads (EstimateReader works it out; it is never
 * stored). The three answers have the names estimate_answers keeps them by.
 */
enum EstimateState: string
{
    case Open = 'open';

    case Accepted = 'accepted';

    case Declined = 'declined';

    case Withdrawn = 'withdrawn';

    case OutOfDate = 'out of date';

    case Replaced = 'replaced';

    /** The word as a page shows it: "Out of date". */
    public function label(): string
    {
        return ucfirst($this->value);
    }
}
