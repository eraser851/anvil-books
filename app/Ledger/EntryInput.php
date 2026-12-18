<?php

namespace App\Ledger;

/**
 * What a caller asks Posting to post (the framework plan's section E): the
 * source event, the date, a memo, the kind ("journal", "opening", "reversal";
 * the port adds its own, and the kind chooses the numbering sequence), and
 * the lines. reversesEntryId is set by Reversal only.
 */
final readonly class EntryInput
{
    /**
     * @param  list<LineInput>  $lines
     */
    public function __construct(
        public Source $source,
        public string $date,
        public string $memo,
        public string $kind,
        public array $lines,
        public ?int $reversesEntryId = null,
    ) {
        Dates::require($date);

        if ($kind === '' || strlen($kind) > 20) {
            throw new \InvalidArgumentException('An entry\'s kind is 1 to 20 characters.');
        }

        if (mb_strlen($memo) > 500) {
            throw new \InvalidArgumentException('An entry\'s memo is at most 500 characters.');
        }
    }
}
