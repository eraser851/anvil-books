<?php

namespace App\Banking;

use App\Models\BankStartItem;
use App\Models\LedgerLine;

/**
 * One thing in the books that the bank has shown, or will show: a money line
 * of the account, or an item of its bank start. An item stands for its money
 * line, and an old item, which has none, for itself with its own date (rulings
 * R1 and R12); so a line that is an item is never here under its own name.
 */
final readonly class MoneyItem
{
    private function __construct(
        public ?int $startItemId,
        public ?int $ledgerLineId,
        public string $date,
        public int $amountMinor,
        public ?string $oldNumber,
        public ?LedgerLine $line,
    ) {}

    public static function ofLine(LedgerLine $line): self
    {
        return new self(null, $line->id, substr($line->entry_date, 0, 10), $line->amount_minor, null, $line);
    }

    public static function ofStartItem(BankStartItem $item): self
    {
        $date = $item->ledgerLine === null ? (string) $item->old_date : $item->ledgerLine->entry_date;

        return new self($item->id, $item->ledger_line_id, substr($date, 0, 10), $item->amount_minor, $item->old_number, $item->ledgerLine);
    }

    /** "J-0188: Expense 28, Ashgrove Accounting, check 1207", or, for an old item, "Outstanding at the bank start, 988". Its line's entry is read with it. */
    public function words(): string
    {
        return $this->line === null
            ? 'Outstanding at the bank start'.($this->oldNumber === null ? '' : ", {$this->oldNumber}")
            : "{$this->line->entry->number}: {$this->line->entry->memo}";
    }

    /** Whether a match names it by its start item (R12), not by its ledger line. */
    public function isStartItem(): bool
    {
        return $this->startItemId !== null;
    }
}
