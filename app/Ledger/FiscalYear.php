<?php

namespace App\Ledger;

use App\Models\LedgerEntry;
use InvalidArgumentException;

/**
 * The fiscal year (the framework plan's F9): it starts on the first day of a
 * month chosen at setup and runs twelve months. Periods are months worked out
 * from it; there is no table of periods.
 *
 * Setup asks the start month (App\Install\FiscalYearStep) and keeps it as
 * "fiscal_year_start_month" in settings.json; the container's FiscalYear is
 * made from it (AppServiceProvider). An install set up before that step has
 * no such field and starts in January. A fiscal year is named by the calendar
 * year it ends in, which for a January start is simply the calendar year.
 */
final class FiscalYear
{
    public function __construct(public readonly int $startMonth = 1)
    {
        if ($startMonth < 1 || $startMonth > 12) {
            throw new InvalidArgumentException("A fiscal year starts in month 1 to 12, not {$startMonth}.");
        }
    }

    /**
     * Whether the fiscal year's first month may still change: only until the
     * first entry posts (F9; the owner's decision of December 18, 2026). Setup
     * and Settings > General ask this before they change the setting, and
     * refuse once it says no.
     */
    public static function startMayChange(): bool
    {
        return ! LedgerEntry::query()->exists();
    }

    /** The fiscal year a date falls in. */
    public function of(string $date): int
    {
        $year = (int) substr(Dates::require($date), 0, 4);
        $month = (int) substr($date, 5, 2);

        return $this->startMonth === 1 || $month < $this->startMonth ? $year : $year + 1;
    }

    /** The first day of a fiscal year. */
    public function start(int $year): string
    {
        $startYear = $this->startMonth === 1 ? $year : $year - 1;

        return sprintf('%04d-%02d-01', $startYear, $this->startMonth);
    }

    /** The last day of a fiscal year. */
    public function end(int $year): string
    {
        return Dates::addDays($this->start($year + 1), -1);
    }

    public function isYearEnd(string $date): bool
    {
        return $this->end($this->of($date)) === $date;
    }
}
