<?php

namespace App\Ledger;

/** One thing `anvil:ledger:check` found wrong: what kind of fault (a code from LedgerCheck) and a plain sentence naming where. */
final readonly class LedgerFault
{
    public function __construct(
        public string $code,
        public string $sentence,
    ) {}
}
