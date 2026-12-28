<?php

namespace App\Recurring;

use Anvil\Core\Money;
use App\Models\Expense;
use App\Models\Schedule;

/**
 * One date that waits for an answer: the schedule, its due date, which attempt
 * the answer would be, the date the document would take, the amount, what
 * must be repaired before it can be made, and the expenses recorded already
 * that may be it.
 */
final readonly class DueLine
{
    /**
     * @param  string  $offeredDate  the due date, or the first open date when that is in closed books
     * @param  Money|null  $amount  null when it is left empty and asked for; an invoice's is before sales tax
     * @param  list<Repair>  $toRepair
     * @param  list<Expense>  $mayBe  the expenses recorded already that may be this one (ExpensesThatFit); the page offers "This is the one"
     */
    public function __construct(
        public Schedule $schedule,
        public string $dueDate,
        public int $attempt,
        public string $offeredDate,
        public ?Money $amount,
        public array $toRepair,
        public array $mayBe = [],
    ) {}

    /** Whether the due date is in closed books, so the document takes a later one; the page says so. */
    public function dateMoved(): bool
    {
        return $this->offeredDate !== $this->dueDate;
    }
}
