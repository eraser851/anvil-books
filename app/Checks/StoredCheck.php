<?php

namespace App\Checks;

use App\Bills\BillsCheck;
use App\Estimates\EstimatesCheck;
use App\Expenses\ReceiptsCheck;
use App\Invoicing\DocumentsCheck;
use App\Recurring\SchedulesCheck;

/**
 * The check of stored documents and files, part by part, in the one order
 * there is. `php artisan anvil:documents:check` prints what it finds, and
 * Settings › About keeps it (StoredCheckRecord), so the two check the same
 * things. It only reads.
 */
final class StoredCheck
{
    public const DOCUMENTS = 'documents';

    public const RECEIPTS = 'receipts';

    public const BILLS = 'bills';

    public const SCHEDULES = 'schedules';

    public const ESTIMATES = 'estimates';

    public const PARTS = [self::DOCUMENTS, self::RECEIPTS, self::BILLS, self::SCHEDULES, self::ESTIMATES];

    public function __construct(
        public readonly DocumentsCheck $documents,
        public readonly ReceiptsCheck $receipts,
        public readonly BillsCheck $bills,
        public readonly SchedulesCheck $schedules,
        public readonly EstimatesCheck $estimates,
    ) {}

    /** Check one of PARTS. */
    public function part(string $part): CheckedPart
    {
        // The faults first: each part counts while it runs.
        $faults = match ($part) {
            self::DOCUMENTS => $this->documents->run(),
            self::RECEIPTS => $this->receipts->run(),
            self::BILLS => $this->bills->run(),
            self::SCHEDULES => $this->schedules->run(),
            self::ESTIMATES => $this->estimates->run(),
        };

        return new CheckedPart($part, match ($part) {
            self::DOCUMENTS => true,
            self::RECEIPTS => $this->receipts->count() > 0,
            self::BILLS => $this->bills->covers(),
            self::SCHEDULES => $this->schedules->covers(),
            self::ESTIMATES => $this->estimates->covers(),
        }, match ($part) {
            self::DOCUMENTS => $this->documents->counts(),
            self::RECEIPTS => ['receipts' => $this->receipts->count()],
            self::BILLS => ['bills' => $this->bills->count()],
            self::SCHEDULES => ['schedules' => $this->schedules->schedules(), 'answers' => $this->schedules->count()],
            self::ESTIMATES => ['estimates' => $this->estimates->count()],
        }, $faults);
    }
}
