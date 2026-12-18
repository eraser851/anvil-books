<?php

namespace App\Ledger;

/** What one year close check found: the value kept in the checklist, whether it passes, and a sentence when it does not. */
final readonly class YearCloseResult
{
    public function __construct(
        public bool|int|string $value,
        public bool $passes,
        public ?string $problem = null,
    ) {}
}
