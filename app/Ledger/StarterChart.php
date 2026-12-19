<?php

namespace App\Ledger;

use App\History\Action;
use App\History\History;
use App\Install\ChartStep;
use App\Models\LedgerAccount;
use Illuminate\Support\Facades\DB;

/**
 * The charts setup offers (the framework plan's section D; setup's chart
 * step, App\Install\ChartStep, keeps the choice):
 * - "template", the standard chart: 40 accounts for a small service business,
 *   numbered in the plan's ranges (1000s assets, 2000s liabilities, 3000s
 *   equity, 4000s income, 5000s cost of sales, 6000s and 7000s expenses,
 *   8000s other income and expense), with every role assigned;
 * - "empty": only the two accounts the engine needs, retained earnings (3800)
 *   and opening balance equity (3900);
 * - "import-later": nothing; the chart comes from a CSV file (ChartCsv).
 *
 * The standard chart is drawn up here for the owner to read; it is not the
 * fixture's chart. It holds a Bad debts expense (6090) so invoicing can write
 * a debt off without editing the chart; it holds the bad_debts role, the
 * account a write-off goes to by default.
 *
 * A chart is started only on an empty chart of accounts (chart_not_empty).
 * Starting the same chart again when it is already there exactly is a retry:
 * it writes nothing. Everything is written in one transaction: one history
 * line per account and one for the chart, in one batch.
 */
final class StarterChart
{
    /**
     * The standard chart: code => [name, type, subtype, role].
     *
     * @var array<string, array{0: string, 1: string, 2: string, 3: string|null}>
     */
    public const STANDARD = [
        '1010' => ['Checking', 'asset', 'bank', null],
        '1020' => ['Savings', 'asset', 'bank', null],
        '1050' => ['Undeposited funds', 'asset', 'other_current_asset', 'undeposited_funds'],
        '1060' => ['Card processor clearing', 'asset', 'other_current_asset', 'card_processor_clearing'],
        '1200' => ['Accounts receivable', 'asset', 'receivable', 'receivables'],
        '1300' => ['Prepaid expenses', 'asset', 'other_current_asset', null],
        '1500' => ['Equipment', 'asset', 'fixed_asset', null],
        '1510' => ['Accumulated depreciation, equipment', 'asset', 'accumulated_depreciation', null],
        '1520' => ['Vehicles', 'asset', 'fixed_asset', null],
        '1530' => ['Accumulated depreciation, vehicles', 'asset', 'accumulated_depreciation', null],
        '2010' => ['Credit card', 'liability', 'credit_card', null],
        '2100' => ['Accounts payable', 'liability', 'payable', 'payables'],
        '2200' => ['Sales tax payable', 'liability', 'other_current_liability', 'sales_tax_payable'],
        '2300' => ['Accrued expenses', 'liability', 'other_current_liability', null],
        '2700' => ['Loans payable', 'liability', 'long_term_liability', null],
        '3010' => ['Owner\'s capital', 'equity', 'owners_equity', null],
        '3020' => ['Owner\'s draws', 'equity', 'owners_draws', null],
        '3800' => ['Retained earnings', 'equity', 'retained_earnings', 'retained_earnings'],
        '3900' => ['Opening balance equity', 'equity', 'opening_balance_equity', 'opening_balance_equity'],
        '4010' => ['Services', 'income', 'income', null],
        '4020' => ['Parts and materials sold', 'income', 'income', null],
        '5010' => ['Parts and materials used', 'expense', 'cost_of_sales', null],
        '5020' => ['Subcontractors', 'expense', 'cost_of_sales', null],
        '6010' => ['Rent', 'expense', 'expense', null],
        '6020' => ['Insurance', 'expense', 'expense', null],
        '6030' => ['Vehicle expenses', 'expense', 'expense', null],
        '6040' => ['Bank and card fees', 'expense', 'expense', null],
        '6050' => ['Office supplies', 'expense', 'expense', null],
        '6060' => ['Phone and internet', 'expense', 'expense', null],
        '6065' => ['Utilities', 'expense', 'expense', null],
        '6070' => ['Advertising', 'expense', 'expense', null],
        '6080' => ['Depreciation', 'expense', 'expense', null],
        '6090' => ['Bad debts', 'expense', 'expense', 'bad_debts'],
        '6100' => ['Professional fees', 'expense', 'expense', null],
        '6110' => ['Software and subscriptions', 'expense', 'expense', null],
        '6120' => ['Repairs and maintenance', 'expense', 'expense', null],
        '6130' => ['Travel and meals', 'expense', 'expense', null],
        '7010' => ['Taxes and licenses', 'expense', 'expense', null],
        '8010' => ['Interest earned', 'income', 'other_income', null],
        '8510' => ['Interest paid', 'expense', 'other_expense', null],
    ];

    /** The accounts of an "empty" chart: the two the engine needs. */
    public const EMPTY = ['3800', '3900'];

    public function __construct(private readonly ChartOfAccounts $chart) {}

    /**
     * Make setup's choice true: "template", "empty" or "import-later".
     * Returns the accounts added (none for "import-later", or for a retry).
     *
     * @return list<LedgerAccount>
     *
     * @throws Refused chart_not_empty: the chart has accounts, and not exactly these
     */
    public function start(string $choice): array
    {
        $codes = match ($choice) {
            'template' => array_map('strval', array_keys(self::STANDARD)),
            'empty' => self::EMPTY,
            'import-later' => [],
            default => throw new \InvalidArgumentException("\"{$choice}\" is not one of setup's chart choices: ".implode(', ', array_keys(ChartStep::CHOICES)).'.'),
        };

        if ($codes === []) {
            return [];
        }

        return DB::transaction(function () use ($choice, $codes): array {
            $existing = LedgerAccount::query()->orderBy('code')->get();

            if ($existing->isNotEmpty()) {
                if ($existing->pluck('code')->map(static fn (mixed $code): string => (string) $code)->sort()->values()->all() === collect($codes)->sort()->values()->all()
                    && $existing->every(fn (LedgerAccount $account): bool => $this->matches($account))) {
                    return [];
                }

                throw Refused::because(Reasons::CHART_NOT_EMPTY, sprintf(
                    'The chart already has %d %s; the %s is added only to an empty chart. Add accounts one at a time or from a CSV file instead.',
                    $existing->count(),
                    $existing->count() === 1 ? 'account' : 'accounts',
                    $choice === 'template' ? 'standard chart' : 'pair of retained earnings and opening balance equity accounts',
                ));
            }

            $batch = History::batch();
            $added = [];

            foreach ($codes as $code) {
                [$name, $type, $subtype, $role] = self::STANDARD[$code];
                $added[] = $this->chart->create(['code' => $code, 'name' => $name, 'type' => $type, 'subtype' => $subtype, 'role' => $role], $batch);
            }

            History::record(Action::CHART_ADDED, Action::SUBJECT_ACCOUNT, null, null, ['from' => $choice === 'template' ? 'standard chart' : 'empty chart', 'accounts' => count($added)], $batch);

            return $added;
        });
    }

    private function matches(LedgerAccount $account): bool
    {
        $want = self::STANDARD[$account->code] ?? null;

        return $want !== null && [$account->name, $account->type, $account->subtype, $account->role] === $want && $account->contra === in_array($want[2], Chart::CONTRA_SUBTYPES, true);
    }
}
