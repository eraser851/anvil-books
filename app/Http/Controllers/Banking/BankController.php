<?php

namespace App\Http\Controllers\Banking;

use Anvil\Core\Clock;
use App\Banking\AccountsAtTheBank;
use App\Http\Controllers\Controller;
use App\Ledger\Balances;
use Illuminate\Http\Response;

/**
 * The Bank page (the bank import plan; mockups/books-0.9, BM bank-none and
 * bank): each bank and card account, what is left to match, the bank's last
 * balance, and how far it is reconciled. The figures are
 * App\Banking\AccountsAtTheBank's.
 */
class BankController extends Controller
{
    public function index(AccountsAtTheBank $accounts, Balances $balances): Response
    {
        $rows = $accounts->all();

        return response()->view('bank.index', [
            'rows' => $rows,
            'started' => array_values(array_filter($rows, static fn (array $row): bool => $row['start'] !== null)),
            'today' => Clock::date(),
            'books' => $balances->asOf(Clock::date()),
        ]);
    }
}
