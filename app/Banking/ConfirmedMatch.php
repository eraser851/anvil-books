<?php

namespace App\Banking;

use App\Ledger\Refused;
use App\Models\BankMatch;

/** What became of one match of a list that was confirmed together: the match, or why it was refused. */
final readonly class ConfirmedMatch
{
    public function __construct(
        public ?BankMatch $match,
        public ?Refused $refused = null,
    ) {}
}
