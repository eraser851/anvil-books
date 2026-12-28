<?php

namespace App\Recurring;

use App\Ledger\Refusal;

/**
 * Something a schedule names that stops its document from being made: an
 * account ("6120 Website and software") or a contact, with what the document's
 * own form would say of it.
 */
final readonly class Repair
{
    public function __construct(
        public string $name,
        public Refusal $refusal,
    ) {}
}
