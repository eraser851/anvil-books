<?php

namespace App\Ledger;

use InvalidArgumentException;

/**
 * What posted an entry: a type ("journal_draft", "opening", "ledger_entry";
 * later "invoice", "payment" ...), its id (0 for a source that is the install
 * itself) and the event ("posted", "reversed"; later "issued", "voided" ...).
 * The same source event posts once (a unique key), which is what makes
 * posting idempotent.
 */
final readonly class Source
{
    public function __construct(
        public string $type,
        public int $id,
        public string $event,
    ) {
        if ($type === '' || strlen($type) > 40 || $event === '' || strlen($event) > 20 || $id < 0) {
            throw new InvalidArgumentException('A source needs a type of 1 to 40 characters, an id of 0 or more and an event of 1 to 20 characters.');
        }
    }

    public function __toString(): string
    {
        return "{$this->type} {$this->id} {$this->event}";
    }
}
