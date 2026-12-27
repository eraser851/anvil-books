<?php

namespace App\Http\Controllers\Books;

use Anvil\Core\Clock;
use Anvil\Platform\SettingsStore;
use App\Bills\PayablesSettings;
use App\Http\Banking\AccountStanding;
use App\Http\Books\Choices;
use App\Http\Controllers\Controller;
use App\Ledger\Dates;
use App\Ledger\FiscalYear;
use App\Ledger\LedgerCheckRecord;
use App\Ledger\Reports\BalanceSheet;
use App\Ledger\Reports\ByContact;
use App\Ledger\Reports\GeneralLedger;
use App\Ledger\Reports\IncomeStatement;
use App\Ledger\Reports\TrialBalance;
use App\Models\LedgerAccount;
use App\Models\LedgerEntry;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The reports (mockups/books-0.6: trial-balance and its 2027, check-failed
 * and empty states, ledger and ledger-empty, balance-sheet, income-statement,
 * by-contact), each read from its report service (App\Ledger\Reports) and
 * each with its CSV (?format=csv). Amounts in a table have no currency
 * symbol; a statement shows an amount on the other side in brackets. When the
 * last ledger check found a fault, every report says so first.
 */
class ReportsController extends Controller
{
    public function __construct(
        private readonly FiscalYear $fiscalYear,
        private readonly LedgerCheckRecord $check,
    ) {}

    public function trialBalance(Request $request, TrialBalance $reports): Response
    {
        if (($empty = $this->empty('trial-balance')) !== null) {
            return $empty;
        }

        $date = self::date($request->query('date'), Clock::date());
        $report = $reports->on($date);

        if ($request->query('format') === 'csv') {
            return JournalController::csv($report->csv(), "trial-balance-{$date}.csv");
        }

        return $this->page('trial-balance', ['report' => $report, 'date' => $date]);
    }

    public function generalLedger(Request $request, GeneralLedger $reports): Response
    {
        if (($empty = $this->empty('ledger')) !== null) {
            return $empty;
        }

        [$from, $to] = $this->period($request);
        $id = $request->query('account');
        $account = is_string($id) && ctype_digit($id) ? LedgerAccount::query()->find((int) $id) : null;
        $account ??= LedgerAccount::query()->whereHas('lines')->orderBy('code')->first() ?? LedgerAccount::query()->orderBy('code')->first();
        $report = $reports->between($from, $to, $account);

        if ($request->query('format') === 'csv') {
            return JournalController::csv($report->csv(), "general-ledger-{$account?->code}-{$from}-to-{$to}.csv");
        }

        return $this->page('ledger', ['report' => $report, 'account' => $account, 'accounts' => Choices::allAccounts(), 'from' => $from, 'to' => $to, 'standing' => app(AccountStanding::class)->of($account)]);
    }

    public function balanceSheet(Request $request, BalanceSheet $reports): Response
    {
        if (($empty = $this->empty('balance-sheet')) !== null) {
            return $empty;
        }

        $date = self::date($request->query('date'), Clock::date());
        $report = $reports->on($date);

        if ($request->query('format') === 'csv') {
            return JournalController::csv($report->csv(), "balance-sheet-{$date}.csv");
        }

        return $this->page('balance-sheet', ['report' => $report, 'date' => $date]);
    }

    public function incomeStatement(Request $request, IncomeStatement $reports): Response
    {
        if (($empty = $this->empty('income-statement')) !== null) {
            return $empty;
        }

        [$from, $to] = $this->period($request);
        $report = $reports->between($from, $to);

        if ($request->query('format') === 'csv') {
            return JournalController::csv($report->csv(), "income-statement-{$from}-to-{$to}.csv");
        }

        return $this->page('income-statement', ['report' => $report]);
    }

    public function byContact(Request $request, ByContact $reports): Response
    {
        if (($empty = $this->empty('by-contact')) !== null) {
            return $empty;
        }

        $date = self::date($request->query('date'), Clock::date());
        $report = $reports->on($date);

        if ($request->query('format') === 'csv') {
            return JournalController::csv($report->csv(), "by-contact-{$date}.csv");
        }

        return $this->page('by-contact', ['report' => $report, 'date' => $date, 'withBills' => app(PayablesSettings::class)->startDate() !== null]);
    }

    /** @param array<string, mixed> $data */
    private function page(string $tab, array $data): Response
    {
        return response()->view("books.reports.{$tab}", $data + [
            'tab' => $tab,
            'business' => self::business(),
            'failedCheck' => $this->check->lastFailed(),
        ]);
    }

    /** The reports before anything is posted (mockups/books-0.6, trial-balance-empty). */
    private function empty(string $tab): ?Response
    {
        return LedgerEntry::query()->exists() ? null : response()->view('books.reports.empty', ['tab' => $tab]);
    }

    /** From and to: as asked, or the fiscal year so far. @return array{0: string, 1: string} */
    private function period(Request $request): array
    {
        $today = Clock::date();
        $from = self::date($request->query('from'), $this->fiscalYear->start($this->fiscalYear->of($today)));
        $to = self::date($request->query('to'), $today);

        return $from > $to ? [$to, $from] : [$from, $to];
    }

    private static function date(mixed $asked, string $otherwise): string
    {
        return is_string($asked) && Dates::isDate($asked) ? $asked : $otherwise;
    }

    /** The business's name, for the statement's heading. */
    public static function business(): string
    {
        try {
            $business = (new SettingsStore)->business()['name'] ?? null;
        } catch (\Throwable) {
            $business = null;
        }

        return is_string($business) && trim($business) !== '' ? $business : (string) config('anvil.name');
    }
}
