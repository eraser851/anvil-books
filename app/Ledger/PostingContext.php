<?php

namespace App\Ledger;

use App\Models\Contact;
use App\Models\LedgerAccount;

/**
 * What the posting checks read, gathered once inside the posting transaction,
 * after the ledger's writer lock is held: the entry asked for, each line's
 * account (null when there is none), the contacts the lines name, today's date
 * on the install's clock, the lock date and the books' start date.
 */
final readonly class PostingContext
{
    /**
     * @param  array<int, LedgerAccount|null>  $accounts  by line index
     * @param  array<int, Contact>  $contacts  by contact id
     */
    public function __construct(
        public EntryInput $entry,
        public array $accounts,
        public array $contacts,
        public string $today,
        public ?string $closedThrough,
        public ?string $booksStart,
    ) {}

    /** A line's number as a person reads it: the first line is line 1. */
    public static function lineNo(int $index): int
    {
        return $index + 1;
    }
}
