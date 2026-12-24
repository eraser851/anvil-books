<?php

namespace App\Http\Controllers\Expenses;

use Anvil\Core\Clock;
use App\Expenses\CardAccounts;
use App\Http\Banking\AccountStanding;
use App\Http\Books\Problems;
use App\Http\Controllers\Controller;
use App\Http\Sales\ReadingDates;
use App\Ledger\Dates;
use App\Ledger\Reports\GeneralLedger;
use App\Models\LedgerAccount;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * A card account's page (mockups/books-0.8, BM171 and BM172): what is owed on
 * it today and at the last month end, when it was last paid, and its lines
 * with what it was owed after each. The figures are App\Expenses\CardAccounts'
 * and the general ledger's. Another kind of account has no such page.
 */
class CardController extends Controller
{
    public function show(Request $request, LedgerAccount $account, CardAccounts $cards, GeneralLedger $ledger): Response
    {
        abort_unless($account->subtype === CardAccounts::SUBTYPE, 404);

        $today = Clock::date();
        $monthStart = substr($today, 0, 8).'01';
        $monthEnd = Dates::addDays($monthStart, -1);
        $problems = new Problems;
        [$from, $to] = ReadingDates::between($request, $monthStart, $today, 'c-from', 'c-to', $problems);

        return response()->view('expenses.card', [
            'card' => $account,
            'today' => $today,
            'owed' => $cards->owed($account, $today),
            'monthEnd' => $monthEnd,
            'owedAtMonthEnd' => $cards->owed($account, $monthEnd),
            'lastPaid' => $cards->lastPaid($account, $today),
            'ledger' => $from === null || $to === null ? null : $ledger->between($from, $to, $account)->ledgers[0],
            'standing' => app(AccountStanding::class)->of($account),
            'before' => $from === null ? null : Dates::addDays($from, -1),
            'from' => ReadingDates::shown($request, 'from', $from ?? $monthStart),
            'to' => ReadingDates::shown($request, 'to', $to ?? $today),
            'problems' => $problems,
        ], $problems->any() ? 422 : 200);
    }
}
