<?php

namespace App\Http\Controllers\Sales;

use Anvil\Core\Clock;
use App\Http\Books\Problems;
use App\Http\Controllers\Books\JournalController;
use App\Http\Controllers\Controller;
use App\Http\Sales\ReadingDates;
use App\Invoicing\InvoicingSettings;
use App\Invoicing\Receivables;
use App\Models\LedgerAccount;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Sales › Receivables (mockups/books-0.7: receivables, receivables-credit,
 * receivables-empty): what customers owe on a chosen date, aged by customer
 * and invoice (App\Invoicing\Receivables::agingOn), checked against the
 * ledger's receivables, and its CSV (?format=csv). The open invoices are
 * listed INVOICES_PER_PAGE to a page; the aging itself is a fixed number of
 * queries however many invoices there are.
 */
class ReceivablesController extends Controller
{
    /** How many open invoices the page lists at once; more are on further pages. */
    public const INVOICES_PER_PAGE = 50;

    public function index(Request $request, Receivables $receivables, InvoicingSettings $settings): Response
    {
        $today = Clock::date();
        $problems = new Problems;
        $date = ReadingDates::one($request, 'date', $today, '"As of"', 'ar-date', $problems);
        $shown = ReadingDates::shown($request, 'date', $date);

        if ($date === null) {
            return response()->view('invoicing.receivables.index', [
                'report' => null, 'date' => $shown, 'problems' => $problems, 'startDate' => $settings->startDate(),
            ], 422);
        }

        $report = $receivables->agingOn($date);

        if ($request->query('format') === 'csv') {
            return JournalController::csv($report->csv(), "receivables-{$date}.csv");
        }

        $invoices = $report->invoices;
        usort($invoices, static fn (array $a, array $b): int => [$a['due_date'], $a['issue_date'], $a['invoice_id']] <=> [$b['due_date'], $b['issue_date'], $b['invoice_id']]);
        $last = max(1, (int) ceil(count($invoices) / self::INVOICES_PER_PAGE));
        $asked = $request->query('page');
        $at = is_string($asked) && ctype_digit($asked) ? min(max(1, (int) $asked), $last) : 1;

        return response()->view('invoicing.receivables.index', [
            'report' => $report,
            'date' => $date,
            'problems' => $problems,
            'invoices' => array_slice($invoices, ($at - 1) * self::INVOICES_PER_PAGE, self::INVOICES_PER_PAGE),
            'invoiceCount' => count($invoices),
            'page' => $at,
            'pages' => $last,
            'perPage' => self::INVOICES_PER_PAGE,
            'account' => LedgerAccount::query()->where('role', 'receivables')->first(),
            'startDate' => $settings->startDate(),
        ]);
    }
}
