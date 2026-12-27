<?php

namespace App\Bills;

/**
 * A page of the bills list, as BillList read it on a day. $rows are the page's
 * bills, newest first; everything else is of all the filter takes:
 *
 *  - $count: the bills listed, void ones among them when they are shown;
 *  - $voids: the void ones among them, or left out of them;
 *  - $totalMinor: what the bills listed are of, a void one as nothing;
 *  - $owedMinor: what is owed on them on the day. With no filter it is what is
 *    owed on every bill, before the credits vendors hold (Payables takes those
 *    off).
 */
final readonly class BillListReport
{
    /**
     * @param  list<array{bill_id: int, label: string, number: string|null, carried_in: bool, contact_id: int, bill_date: string, due_date: string, total_minor: int, owed_minor: int, settled_minor: int, void_date: string|null, status: string, status_label: string, days_late: int, bucket: string, vendor: string}>  $rows
     */
    public function __construct(
        public BillFilter $filter,
        public string $date,
        public array $rows,
        public int $count,
        public int $voids,
        public int $totalMinor,
        public int $owedMinor,
        public int $page,
        public int $lastPage,
    ) {}
}
