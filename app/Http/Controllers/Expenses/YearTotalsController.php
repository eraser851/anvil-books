<?php

namespace App\Http\Controllers\Expenses;

use Anvil\Core\Clock;
use App\Bills\BillMoney;
use App\Bills\PayablesSettings;
use App\Expenses\PaidToVendors;
use App\Http\Books\Problems;
use App\Http\Controllers\Books\JournalController;
use App\Http\Controllers\Controller;
use App\Http\Expenses\PaidToVendorsCsv;
use App\Http\Sales\ReadingDates;
use App\Models\Expense;
use App\Models\LedgerEntry;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Year totals (the expenses plan's X18; mockups/books-0.8, BM181 and BM182):
 * what was paid to each vendor in a calendar year, by bank and by card
 * (App\Expenses\PaidToVendors). It names no form and no threshold, and is no
 * tax advice; the words are the service's.
 */
class YearTotalsController extends Controller
{
    /** This year, or the year asked for. ?format=csv is its totals as a CSV. */
    public function show(Request $request, PaidToVendors $paid, PayablesSettings $payables): Response
    {
        $today = Clock::date();
        $thisYear = (int) substr($today, 0, 4);
        $typed = ReadingDates::typed($request, 'year');
        $problems = new Problems;
        $year = $typed === null ? $thisYear : (preg_match('/^[1-9]\d{3}$/', $typed) === 1 ? (int) $typed : null);

        if ($year === null) {
            $problems->add("\"Year\" isn't a year Anvil Books can read. Choose a year, such as {$thisYear}.", 'py-year');
        }

        $totals = $year === null ? null : $paid->in($year);

        if ($totals !== null && $request->query('format') === 'csv') {
            return JournalController::csv(PaidToVendorsCsv::contents($totals), "paid-to-vendors-{$year}.csv");
        }

        return response()->view('expenses.totals', [
            'totals' => $totals,
            'today' => $today,
            'thisYear' => $thisYear,
            'withBills' => $payables->startDate() !== null,
            'years' => self::years($thisYear, $year),
            'problems' => $problems,
        ], $problems->any() ? 422 : 200);
    }

    /** @return list<int> the years the books have anything in, this year and last, and the year shown, newest first */
    private static function years(int $thisYear, ?int $shown): array
    {
        $dates = array_filter([LedgerEntry::query()->min('entry_date'), Expense::query()->max('expense_date'), BillMoney::lastDate()]);
        $years = array_map(static fn (string $date): int => (int) substr($date, 0, 4), $dates);
        // max() and min() of the list, never of this year alone: books with nothing posted have no other year.
        $offered = range(max([$thisYear, ...$years]), min([$thisYear - 1, ...$years]));

        if ($shown !== null && ! in_array($shown, $offered, true)) {
            $offered[] = $shown;
            rsort($offered);
        }

        return $offered;
    }
}
