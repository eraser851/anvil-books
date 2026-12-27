<?php

namespace App\Http\Controllers\Bills;

use Anvil\Core\Clock;
use App\Bills\Payables;
use App\Bills\PayablesSettings;
use App\Http\Books\Problems;
use App\Http\Controllers\Books\JournalController;
use App\Http\Controllers\Controller;
use App\Http\Sales\ReadingDates;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Expenses › What you owe (the bills plan's section G; mockups/books-0.11,
 * BM303, BM304 and BM317): what vendors are owed on a chosen date, by vendor
 * and age and then bill by bill (App\Bills\Payables::owedOn), beside payables
 * in the ledger, and its CSV (?format=csv). The twin of Sales › Receivables:
 * the open bills are listed BILLS_PER_PAGE to a page, their total is of all.
 */
class WhatYouOweController extends Controller
{
    /** How many open bills the page lists at once; more are on further pages. */
    public const BILLS_PER_PAGE = 50;

    public function index(Request $request, Payables $payables, PayablesSettings $settings): Response
    {
        $today = Clock::date();
        $problems = new Problems;
        $date = ReadingDates::one($request, 'date', $today, '"As of"', 'wo-date', $problems);

        if ($date === null) {
            return response()->view('expenses.owed.index', [
                'report' => null, 'date' => ReadingDates::shown($request, 'date', null), 'problems' => $problems, 'startDate' => $settings->startDate(),
            ], 422);
        }

        $report = $payables->owedOn($date);

        if ($request->query('format') === 'csv') {
            return JournalController::csv($report->csv(), "what-you-owe-{$date}.csv");
        }

        $last = max(1, (int) ceil(count($report->bills) / self::BILLS_PER_PAGE));
        $asked = $request->query('page');
        $page = is_string($asked) && ctype_digit($asked) ? min(max(1, (int) $asked), $last) : 1;

        return response()->view('expenses.owed.index', [
            'report' => $report,
            'date' => $date,
            'problems' => $problems,
            'bills' => array_slice($report->bills, ($page - 1) * self::BILLS_PER_PAGE, self::BILLS_PER_PAGE),
            'page' => $page,
            'pages' => $last,
            'perPage' => self::BILLS_PER_PAGE,
            'startDate' => $report->startDate,
        ]);
    }
}
