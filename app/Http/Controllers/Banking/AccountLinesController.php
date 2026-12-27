<?php

namespace App\Http\Controllers\Banking;

use Anvil\Core\Clock;
use App\Banking\AccountLines;
use App\Banking\AccountsAtTheBank;
use App\Banking\BankLineReading;
use App\Banking\BankStartReading;
use App\Banking\StatementReading;
use App\Bills\PayablesSettings;
use App\Expenses\ExpenseAccounts;
use App\Http\Banking\BankPages;
use App\Http\Banking\ToMatch;
use App\Http\Books\Problems;
use App\Http\Controllers\Books\JournalController;
use App\Http\Controllers\Controller;
use App\Http\Expenses\ExpenseChoices;
use App\Http\Sales\ReadingDates;
use App\Ledger\Dates;
use App\Models\BankMatch;
use App\Models\BankRule;
use App\Models\BankStart;
use App\Models\Contact;
use App\Models\LedgerAccount;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * An account's lines from the bank (mockups/books-0.9, "Matching": match,
 * bank-matched, bank-all), as reading pages: those to match, the matches, and
 * every line with the bank's balance. The lists are App\Banking\AccountLines'
 * and, with the suggestions, App\Http\Banking\ToMatch's; nothing is changed
 * here (MatchesController, RecordingsController and ReturnsController do that).
 */
class AccountLinesController extends Controller
{
    public function __construct(
        private readonly AccountLines $lines,
        private readonly AccountsAtTheBank $accounts,
        private readonly BankLineReading $reading,
        private readonly BankStartReading $starts,
    ) {}

    public function toMatch(Request $request, LedgerAccount $account, ToMatch $toMatch): Response|RedirectResponse
    {
        $start = $this->startOf($account);

        return $start instanceof BankStart
            ? $this->page('to-match', $account, $start, [
                'list' => $toMatch->read($account, self::pageOf($request)),
                'withBills' => app(PayablesSettings::class)->startDate() !== null,
                'chart' => ExpenseChoices::chart(),
                'contacts' => Contact::query()->whereIn('id', BankRule::query()->whereNotNull('contact_id')->select('contact_id'))->get()->keyBy('id'),
            ])
            : $start;
    }

    public function matched(Request $request, LedgerAccount $account): Response|RedirectResponse
    {
        $start = $this->startOf($account);

        if ($start instanceof RedirectResponse) {
            return $start;
        }

        $list = $this->lines->matched($start, self::pageOf($request));

        return $this->page('matched', $account, $start, [
            'list' => $list,
            'inTheBooks' => BankPages::inTheBooksOfEach($list['rows']),
            'names' => BankPages::names(array_map(static fn (array $row): ?int => $row['match']->matched_by, $list['rows'])),
            'recorders' => BankPages::names(BankMatch::query()->where('account_id', $account->id)->whereDoesntHave('removal')->distinct()->pluck('matched_by')->all()),
        ]);
    }

    /** Every line of some days: those of the newest line's month, unless others are asked for. */
    public function all(Request $request, LedgerAccount $account): Response|RedirectResponse
    {
        $start = $this->startOf($account);

        if ($start instanceof RedirectResponse) {
            return $start;
        }

        $problems = new Problems;
        $newest = $this->reading->counting($start)->max('line_date');
        $newest = $newest === null ? Clock::date() : Dates::plain((string) $newest);
        [$first, $last] = [max(substr($newest, 0, 8).'01', Dates::addDays(Dates::plain($start->start_date), 1)), Dates::monthEnd($newest)];
        [$from, $to] = ReadingDates::between($request, $first, $last, 'a-from', 'a-to', $problems);
        $state = in_array($request->query('show'), AccountLines::STATES, true) ? $request->query('show') : null;
        $list = $from === null || $to === null || $problems->any() ? null : $this->lines->between($start, $from, $to, $state);

        if ($list !== null && $request->query('format') === 'csv') {
            return JournalController::csv(AccountLines::csv($list['rows']), "bank-lines-{$account->code}-{$from}-to-{$to}.csv");
        }

        return $this->page('all', $account, $start, [
            'list' => $list, 'inTheBooks' => BankPages::inTheBooksOfEach($list['rows'] ?? []), 'state' => $state, 'problems' => $problems,
            'from' => ReadingDates::shown($request, 'from', $from ?? $first), 'to' => ReadingDates::shown($request, 'to', $to ?? $last),
        ], $problems->any() ? 422 : 200);
    }

    /** The account's bank start, or the way to where one is given. Another kind of account has no such page. */
    private function startOf(LedgerAccount $account): BankStart|RedirectResponse
    {
        abort_unless(in_array($account->subtype, ExpenseAccounts::MONEY_SUBTYPES, true), 404);

        return $this->starts->standing($account->id) ?? redirect()->route('bank');
    }

    private static function pageOf(Request $request): int
    {
        return max(1, (int) $request->query('page', '1'));
    }

    /** @param array<string, mixed> $data */
    private function page(string $view, LedgerAccount $account, BankStart $start, array $data, int $code = 200): Response
    {
        return response()->view("bank.accounts.{$view}", [
            'account' => $account,
            'start' => $start,
            'toMatchCount' => $this->accounts->toMatch($start)->count(),
            'balance' => $this->accounts->lastBalance($start),
            'latest' => app(StatementReading::class)->latest($account->id),
            ...$data,
        ], $code);
    }
}
