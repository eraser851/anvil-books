<?php

namespace App\Http\Controllers\Books;

use Anvil\Core\Clock;
use Anvil\Core\Money;
use App\Http\Banking\AccountStanding;
use App\Http\Books\Problems;
use App\Http\Controllers\Controller;
use App\Ledger\Balances;
use App\Ledger\Chart;
use App\Ledger\ChartOfAccounts;
use App\Ledger\FiscalYear;
use App\Ledger\Reasons;
use App\Ledger\Refused;
use App\Ledger\Reports\Earnings;
use App\Ledger\StarterChart;
use App\Models\LedgerAccount;
use App\Models\LedgerLine;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The chart of accounts (mockups/books-0.6: accounts, accounts-empty,
 * account-edit, account-code-used, account-retire): one table per type with
 * each account's balance today in a Debit or a Credit column, retired
 * accounts marked; adding, changing (the type is fixed once the account has
 * lines; the subtype may change within it), retiring and bringing back. The
 * rules are ChartOfAccounts'.
 */
class AccountsController extends Controller
{
    /** The sections of the chart, by type, with their headings. */
    public const SECTIONS = ['asset' => 'Assets', 'liability' => 'Liabilities', 'equity' => 'Equity', 'income' => 'Income', 'expense' => 'Expenses'];

    public function __construct(
        private readonly ChartOfAccounts $chart,
        private readonly Balances $balances,
        private readonly FiscalYear $fiscalYear,
    ) {}

    public function index(): Response
    {
        $accounts = LedgerAccount::query()->orderBy('code')->get();

        if ($accounts->isEmpty()) {
            return response()->view('books.accounts.empty');
        }

        $today = Clock::date();
        $balances = $this->balances->trialBalance($today);
        $retained = $accounts->firstWhere('role', 'retained_earnings');
        $sections = [];

        foreach (self::SECTIONS as $type => $heading) {
            $sections[$type] = ['heading' => $heading, 'rows' => []];
        }

        foreach ($accounts as $account) {
            $balance = $balances[$account->id] ?? Money::zero();
            $sections[$account->type]['rows'][] = [
                'account' => $account,
                'debit' => $balance->isPositive() ? $balance : Money::zero(),
                'credit' => $balance->isNegative() ? $balance->abs() : Money::zero(),
                'worked_out' => $retained !== null && $account->id === $retained->id,
            ];
        }

        return response()->view('books.accounts.index', [
            'sections' => $sections,
            'today' => $today,
            'yearStart' => $this->fiscalYear->start($this->fiscalYear->of($today)),
            'retained' => $retained,
        ]);
    }

    public function standard(StarterChart $starter): RedirectResponse
    {
        try {
            $starter->start('template');
        } catch (Refused $refused) {
            return redirect()->route('accounts')->with('status', $refused->getMessage());
        }

        return redirect()->route('accounts')->with('status', 'The standard chart is added. Change it as you go.');
    }

    public function create(): Response
    {
        return $this->form(null, ['code' => '', 'name' => '', 'subtype' => '', 'description' => ''], new Problems);
    }

    public function store(Request $request): Response|RedirectResponse
    {
        $values = self::typed($request);

        try {
            $account = $this->chart->create([
                'code' => $values['code'],
                'name' => $values['name'],
                'type' => Chart::SUBTYPES[$values['subtype']] ?? '',
                'subtype' => $values['subtype'],
                'description' => $values['description'] === '' ? null : $values['description'],
            ]);
        } catch (Refused $refused) {
            return $this->form(null, $values, self::problems($refused), 422);
        }

        return redirect()->route('accounts.edit', $account)->with('status', "{$account->code} {$account->name} is added.");
    }

    public function edit(LedgerAccount $account): Response
    {
        return $this->form($account, [
            'code' => $account->code,
            'name' => $account->name,
            'subtype' => $account->subtype,
            'description' => (string) $account->description,
        ], new Problems);
    }

    public function update(Request $request, LedgerAccount $account): Response|RedirectResponse
    {
        $values = self::typed($request);
        $fields = [
            'code' => $values['code'],
            'name' => $values['name'],
            'subtype' => $values['subtype'],
            'description' => $values['description'] === '' ? null : $values['description'],
        ];

        // The type follows the subtype, unless the account has lines: then its type is fixed, and a subtype of another type is refused.
        $fields['type'] = $this->chart->hasLines($account) ? $account->type : (Chart::SUBTYPES[$values['subtype']] ?? $account->type);

        try {
            $account = $this->chart->change($account, $fields);
        } catch (Refused $refused) {
            return $this->form($account, $values, self::problems($refused), 422);
        }

        return redirect()->route('accounts.edit', $account)->with('status', 'Saved.');
    }

    public function retire(LedgerAccount $account): Response|RedirectResponse
    {
        try {
            $this->chart->retire($account);
        } catch (Refused $refused) {
            $today = Clock::date();
            $balance = Earnings::onItsSide($account, $this->balances->trialBalance($today)[$account->id] ?? Money::zero());

            return response()->view('books.accounts.retire-refused', [
                'account' => $account,
                'refused' => $refused,
                'today' => $today,
                'balance' => $balance,
            ], 422);
        }

        return redirect()->route('accounts.edit', $account)->with('status', "{$account->code} {$account->name} is retired. It takes no new lines.");
    }

    public function restore(LedgerAccount $account): RedirectResponse
    {
        $this->chart->restore($account);

        return redirect()->route('accounts.edit', $account)->with('status', "{$account->code} {$account->name} is back in use.");
    }

    /** @param array{code: string, name: string, subtype: string, description: string} $values */
    private function form(?LedgerAccount $account, array $values, Problems $problems, int $code = 200): Response
    {
        $activity = null;
        $used = $account !== null && $this->chart->hasLines($account);

        if ($account !== null) {
            $today = Clock::date();
            $year = $this->fiscalYear->of($today);
            $lastYearEnd = $this->fiscalYear->end($year - 1);
            $lines = LedgerLine::query()
                ->where('ledger_lines.account_id', $account->id)
                ->where('ledger_lines.entry_date', '>=', $this->fiscalYear->start($year))
                ->where('ledger_lines.entry_date', '<=', $today)
                ->join('ledger_entries', 'ledger_entries.id', '=', 'ledger_lines.entry_id')
                ->orderBy('ledger_lines.entry_date')->orderBy('ledger_entries.id')
                ->get(['ledger_entries.id as entry_id', 'ledger_entries.number']);
            $start = LedgerLine::query()->min('entry_date');

            $activity = [
                'year' => $year,
                'lines' => $lines,
                'balances' => array_values(array_filter([
                    $start !== null && $start <= $lastYearEnd ? [$lastYearEnd, Earnings::onItsSide($account, $this->balances->trialBalance($lastYearEnd)[$account->id] ?? Money::zero())] : null,
                    [$today, Earnings::onItsSide($account, $this->balances->trialBalance($today)[$account->id] ?? Money::zero())],
                ])),
            ];
        }

        return response()->view('books.accounts.form', [
            'account' => $account,
            'values' => $values,
            'problems' => $problems,
            'used' => $used,
            'activity' => $activity,
            'standing' => app(AccountStanding::class)->of($account),
        ], $code);
    }

    /** @return array{code: string, name: string, subtype: string, description: string} */
    private static function typed(Request $request): array
    {
        return [
            'code' => trim((string) $request->input('code', '')),
            'name' => trim((string) $request->input('name', '')),
            'subtype' => trim((string) $request->input('subtype', '')),
            'description' => trim((string) $request->input('description', '')),
        ];
    }

    /** A refused account, each reason on its field. */
    private static function problems(Refused $refused): Problems
    {
        $problems = new Problems;

        foreach ($refused->refusals() as $refusal) {
            $field = match ($refusal->reason) {
                Reasons::CODE_INVALID, Reasons::CODE_USED => 'acc-code',
                Reasons::NAME_REQUIRED => 'acc-name',
                Reasons::TOO_LONG => str_contains($refusal->sentence, 'name') ? 'acc-name' : 'acc-desc',
                Reasons::UNKNOWN_TYPE, Reasons::UNKNOWN_SUBTYPE, Reasons::SUBTYPE_MISMATCH, Reasons::TYPE_FIXED => 'acc-sub',
                default => null,
            };

            $sentence = $refusal->reason === Reasons::UNKNOWN_SUBTYPE || $refusal->reason === Reasons::UNKNOWN_TYPE ? 'Choose a subtype.' : $refusal->sentence;

            if ($refusal->reason === Reasons::UNKNOWN_TYPE && $field === 'acc-sub' && $problems->field('acc-sub') !== null) {
                continue;
            }

            $problems->add($sentence, $field);
        }

        return $problems;
    }
}
