<?php

namespace App\Bills;

use App\Ledger\Dates;
use InvalidArgumentException;

/**
 * Which bills a list takes (BillList), by any of these together. Each left out
 * leaves nothing out.
 *
 *  - from, to: the bill's own date, both days included;
 *  - contactId: its vendor;
 *  - status: one of Payables' statuses, on the day the list is read on;
 *  - dueSoon: only those Home counts as due soon on the day the list is read
 *    on (BillsHome::isDueSoon());
 *  - showVoids: void bills too. They are left out otherwise, unless the status
 *    asked for is void.
 */
final readonly class BillFilter
{
    /** @throws InvalidArgumentException a date that is not one, a range that ends before it starts, or a status there is none of */
    public function __construct(
        public ?string $from = null,
        public ?string $to = null,
        public ?int $contactId = null,
        public ?string $status = null,
        public bool $showVoids = false,
        public bool $dueSoon = false,
    ) {
        foreach (array_filter([$from, $to], static fn (?string $date): bool => $date !== null) as $date) {
            Dates::require($date);
        }

        if ($from !== null && $to !== null && $to < $from) {
            throw new InvalidArgumentException("The range ends ({$to}) before it starts ({$from}).");
        }

        if ($status !== null && ! isset(Payables::STATUS_LABELS[$status])) {
            throw new InvalidArgumentException("\"{$status}\" is not a status of a bill.");
        }
    }

    /**
     * Whether it takes a bill, as Payables gives it on a day.
     *
     * @param  array{status: string, bill_date: string, due_date: string, owed_minor: int, ...}  $bill
     */
    public function takes(array $bill, string $date): bool
    {
        return $this->takesStatus($bill['status']) && (! $this->dueSoon || BillsHome::isDueSoon($bill, $date));
    }

    private function takesStatus(string $status): bool
    {
        return $this->status === null ? $this->showVoids || $status !== Payables::STATUS_VOID : $this->status === $status;
    }
}
