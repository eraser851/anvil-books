<?php

namespace App\Bills;

use Anvil\Core\Money;

/** What a vendor is owed on its open bills on a day, for the notice that an expense may be paying one (OpenBillNotices). */
final readonly class OpenBills
{
    public function __construct(
        public int $contactId,
        public string $vendor,
        public int $count,
        public int $owedMinor,
    ) {}

    /** The notice of an expense's own form. */
    public function whenAnExpenseIsRecorded(): string
    {
        return "{$this->has()} If this pays {$this->them()}, record a bill payment instead, so the cost is counted once. If it is something else, go on.";
    }

    /** The notice at the bank, of a line of money out. */
    public function atTheBank(): string
    {
        return "{$this->has()} If this paid {$this->them()}, record it as a bill payment, so the cost is counted once.";
    }

    /** "Cedar Lane Properties has 1 open bill of $850.00." */
    private function has(): string
    {
        $owed = Money::ofMinor($this->owedMinor)->format();

        return $this->count === 1 ? "{$this->vendor} has 1 open bill of {$owed}." : "{$this->vendor} has {$this->count} open bills, {$owed} in all.";
    }

    private function them(): string
    {
        return $this->count === 1 ? 'it' : 'any of them';
    }
}
