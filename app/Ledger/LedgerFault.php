<?php

namespace App\Ledger;

/**
 * One thing `anvil:ledger:check` or `anvil:documents:check` found wrong: what
 * kind of fault (a code from the check) and a plain sentence naming where, as
 * the command prints it. A fault of the second also says what it is about, for
 * the page that says it in the owner's words (App\Checks\FaultWords).
 */
final readonly class LedgerFault
{
    public function __construct(
        public string $code,
        public string $sentence,
        public ?FaultPlace $about = null,
    ) {}
}
