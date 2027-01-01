<?php

namespace App\Search;

/** One document or entry that a search found, as the page shows it. */
final readonly class SearchResult
{
    public function __construct(
        public Kind $kind,
        public int $id,
        /** What it is called: "INV-1045", "Payment 3". */
        public string $name,
        /** The vendor's own number on a bill or a credit. */
        public ?string $theirNumber,
        /** "Void", "Reversed", an estimate's word ("Out of date"), or nothing. */
        public string $state,
        /** The document's own date. */
        public string $date,
        /** Its contact, and every contact its entry names, or nothing. */
        public string $who,
        /** What it was for, in one line. It is shown, and is not what was searched. */
        public string $what,
        /** Where what was typed was found: "Total 198.56", "Name". */
        public string $foundIn,
        /** Its total, without a sign. */
        public int $totalMinor,
    ) {}
}
