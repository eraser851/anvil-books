<?php

namespace Tests\Support;

use Anvil\Core\Money;
use App\Bills\BillFilter;
use App\Bills\BillList;
use App\Bills\BillsHome;
use App\Bills\Payables;
use App\Bills\PaymentsByVendor;
use App\Expenses\ExpenseFilter;
use App\Expenses\ExpenseList;
use App\Expenses\MoneyOut;
use App\Expenses\PaidToVendors;
use App\Invoicing\Receivables;
use App\Invoicing\Settlements;
use App\Ledger\Reports\BalanceSheet;
use App\Ledger\Reports\ByContact;
use App\Ledger\Reports\GeneralLedger;
use App\Ledger\Reports\IncomeStatement;
use App\Models\Contact;
use App\Models\CustomerPayment;
use App\Models\Expense;
use App\Models\LedgerEntry;
use Illuminate\Support\Facades\DB;

/**
 * The readings of the bills fixture (the bills plan's order step 8) through the
 * app's own reading classes, beside expected.json: what you owe with its ages
 * and days late, Home, the payments by vendor, paid to vendors, money out, and
 * what the reports say of the two months. For a test that replayed the fixture
 * (ReplaysLarkspurBills).
 */
trait ComparesLarkspurBillsReadings
{
    /** @param array<string, mixed> $expected */
    private function assertTheReadings(array $expected): void
    {
        $this->assertWhatYouOwe($expected['what_you_owe']);
        $this->assertDaysLateByDay($expected['owed_by_day']);
        $this->assertHome($expected['home']);
        $this->assertPaymentsByVendor($expected['bill_payments_by_vendor']);
        $this->assertPaidInTheYear($expected['paid_to_vendors']);
        $this->assertMoneyOut($expected['money_out']);
        $this->assertTheReports($expected);
        $this->assertTheBalancesByDay($expected);
        $this->assertTheOtherDocuments($expected);
    }

    /** @param array<string, array<string, mixed>> $expected date => what is owed on it */
    private function assertWhatYouOwe(array $expected): void
    {
        $ages = ['not_due' => 'not-due', 'late_1_to_30' => '1-30', 'late_31_to_60' => '31-60', 'late_61_to_90' => '61-90', 'late_over_90' => 'over-90'];
        $row = static fn (array $of): array => [...array_map(static fn (string $age): int => $of['buckets'][$age], $ages), 'credits' => $of['credit_minor'], 'total' => $of['total_minor']];

        foreach ($expected as $date => $want) {
            $report = app(Payables::class)->owedOn($date);
            $names = array_column($report->vendors, 'vendor', 'contact_id');

            // assertSame on the rows' keys and order too: vendors by name, bills by due date.
            $this->assertSame($want['by_vendor'], array_combine($names, array_map($row, $report->vendors)), $date);
            $this->assertSame($want['total'], $row($report->totals), $date);
            $this->assertSame($want['open_bills'], array_map(static fn (array $bill): array => [
                'bill' => $bill['label'], 'vendor' => $names[$bill['contact_id']], 'due_date' => $bill['due_date'], 'days_late' => $bill['days_late'], 'owed' => $bill['owed_minor'],
            ], $report->bills), $date);
            $this->assertSame([$want['payables_on_the_trial_balance'], 0, true, null, []], [$report->payablesMinor, $report->differenceMinor, $report->matchesTheLedger(), $report->from, $report->apart()], $date);

            // The bills list comes to the same, before the credits.
            $list = app(BillList::class)->read(new BillFilter(to: $date), $date);
            $this->assertSame($report->owedMinor() + $report->creditsMinor(), $list->owedMinor, $date);
        }
    }

    /** @param array<string, array<string, mixed>> $expected day => what stood */
    private function assertDaysLateByDay(array $expected): void
    {
        foreach ($expected as $day => $want) {
            $report = app(Payables::class)->owedOn($day);
            $late = array_filter(array_column($report->bills, 'days_late', 'label'));
            $names = array_column($report->vendors, 'vendor', 'contact_id');

            $this->assertEquals($want['days_late'], $late, "days late on {$day}");
            $this->assertEquals($want['bills'], array_column($report->bills, 'owed_minor', 'label'), "each bill on {$day}");
            $this->assertEquals($want['vendors'], array_combine($names, array_map(static fn (array $row): array => ['owed' => array_sum($row['buckets']), 'credit' => -$row['credit_minor'], 'balance' => $row['total_minor']], $report->vendors)), "each vendor on {$day}");
            $this->assertSame([$want['payables'], true], [$report->owedMinor(), $report->matchesTheLedger()], "what you owe on {$day}");
        }
    }

    /** @param array<string, array<string, array{bills: int, owed: int}>> $expected */
    private function assertHome(array $expected): void
    {
        foreach ($expected as $date => $want) {
            $home = app(BillsHome::class)->on($date);
            $this->assertSame($want, ['due_in_seven_days' => ['bills' => $home['due_soon_count'], 'owed' => $home['due_soon_minor']], 'late' => ['bills' => $home['overdue_count'], 'owed' => $home['overdue_minor']]], $date);
            $this->assertSame([$home['payables_minor'], 0], [$home['owed_minor'], $home['difference_minor']], $date);
        }
    }

    /** @return array{0: string, 1: string} "2027-10" or "2027-10-to-11" as its first and last day */
    private static function daysOf(string $period): array
    {
        $last = strlen($period) === 7 ? $period : '2027-'.substr($period, -2);

        return [substr($period, 0, 7).'-01', $last === '2027-10' ? '2027-10-31' : '2027-11-30'];
    }

    /** @param array<string, array<string, mixed>> $expected */
    private function assertPaymentsByVendor(array $expected): void
    {
        $minor = static fn (array $of): array => ['paid' => $of['paid']->minor(), 'refunded' => $of['refunded']->minor(), 'net' => $of['net']->minor()];

        foreach ($expected as $period => $want) {
            $read = app(PaymentsByVendor::class)->between(...self::daysOf($period));
            $this->assertSame($want, ['by_vendor' => array_combine(array_column($read['rows'], 'vendor'), array_map($minor, $read['rows']))] + $minor($read), $period);
        }
    }

    /** @param array<int, array<string, mixed>> $expected */
    private function assertPaidInTheYear(array $expected): void
    {
        $minor = static fn (array $of): array => ['by_bank' => $of['by_bank']->minor(), 'by_card' => $of['by_card']->minor(), 'total' => $of['total']->minor()];

        foreach ($expected as $year => $want) {
            $read = app(PaidToVendors::class)->in($year);
            $names = array_map(static fn (array $row): string => $row['vendor'] ?? 'No vendor', $read['rows']);
            $this->assertSame([$want['from'], $want['rows'], $want['totals']], [$read['from'], array_combine($names, array_map($minor, $read['rows'])), $minor($read)]);
        }
    }

    /** The expenses list of the period, and Home's figure for a whole month. @param array<string, array{total: int, by_account: array<string, int>}> $expected */
    private function assertMoneyOut(array $expected): void
    {
        foreach ($expected as $period => $want) {
            [$from, $to] = self::daysOf($period);
            $list = app(ExpenseList::class)->read(new ExpenseFilter($from, $to));
            $got = [];

            foreach ($list->byAccount as $row) {
                $got[$row['account']->code] = $row['amount']->minor();
            }

            $got += array_filter(['payment of bills' => $list->ofBills['bill_payments']->minor(), 'vendor credits refunded' => $list->ofBills['credits_refunded']->minor()]);
            $this->assertEquals($want, ['total' => $list->total->minor(), 'by_account' => $got], $period);

            foreach ([$list->rows, $list->byVendor, $list->byMoneyAccount] as $rows) {
                $this->assertSame($want['total'], Money::sum(array_column($rows, 'amount'))->minor(), "{$period}: each way of adding it up");
            }

            if (strlen($period) === 7) {
                $this->assertSame($want['total'], app(MoneyOut::class)->on($to)['this_month']['total']->minor(), "Home's money out of {$period}");
            }
        }
    }

    /** The statements, receivables and the general ledger. @param array<string, mixed> $expected */
    private function assertTheReports(array $expected): void
    {
        $rows = static fn (array $rows): array => array_map(static fn (array $row): array => ['code' => $row['account']->code, 'name' => $row['account']->name, 'amount' => $row['amount']->minor()], $rows);

        foreach ($expected['balance_sheets'] as $date => $want) {
            $report = app(BalanceSheet::class)->on($date);
            $section = static fn (string $name): array => array_map(static fn (array $subtype): array => $rows($subtype['rows']), $report->sections[$name]);
            $this->assertEquals($want, [
                'assets' => $section('asset'), 'liabilities' => $section('liability'), 'equity' => $section('equity'),
                'retained_earnings' => $report->retainedEarnings->minor(), 'net_income_this_year' => $report->netIncomeThisYear->minor(),
                'total_assets' => $report->totalAssets->minor(), 'total_liabilities' => $report->totalLiabilities->minor(), 'total_equity' => $report->totalEquity->minor(),
                'total_liabilities_and_equity' => $report->totalLiabilitiesAndEquity()->minor(),
            ], "the balance sheet at {$date}");
            $this->assertEquals($expected['retained_earnings'][$date], [
                'posted' => $report->retainedEarningsPosted->minor(), 'earlier_years_net_income' => $report->earlierYearsNetIncome->minor(),
                'retained_earnings' => $report->retainedEarnings->minor(), 'net_income_this_year' => $report->netIncomeThisYear->minor(),
            ], "retained earnings at {$date}");
        }

        foreach ($expected['income_statements'] as $label => $want) {
            $report = app(IncomeStatement::class)->between($want['from'], $want['to']);
            $got = ['from' => $report->from, 'to' => $report->to, 'gross_profit' => $report->grossProfit->minor(), 'net_income' => $report->netIncome->minor()];

            foreach (['income' => 'income', 'cost_of_sales' => 'cost_of_sales', 'expense' => 'expenses', 'other_income' => 'other_income', 'other_expense' => 'other_expenses'] as $part => $name) {
                $got[$name] = $rows($report->parts[$part]['rows']);
                $got["total_{$name}"] = $report->parts[$part]['total']->minor();
            }

            $this->assertEquals($want, $got, "the income statement for {$label}");
        }

        foreach ($expected['receivables'] as $date => $want) {
            $receivables = app(ByContact::class)->on($date)->receivables;
            $this->assertEquals($want, ['by_contact' => collect($receivables['rows'])->mapWithKeys(static fn (array $row): array => [$row['contact'] => $row['amount']->minor()])->all(), 'total' => $receivables['total']->minor()], "receivables on {$date}");
        }

        foreach ($expected['ledgers'] as $label => $want) {
            $got = [];

            foreach (app(GeneralLedger::class)->between(...explode(' to ', $label))->ledgers as $ledger) {
                $got[$ledger['account']->code] = [
                    'name' => $ledger['account']->name,
                    'balance_before' => $ledger['balance_before']->minor(),
                    'lines' => array_map(static fn (array $line): array => [
                        'date' => $line['date'], 'number' => $line['number'], 'memo' => $line['memo'], 'line_memo' => $line['line_memo'], 'contact' => $line['contact'],
                        'debit' => $line['debit']->minor(), 'credit' => $line['credit']->minor(), 'balance' => $line['balance']->minor(),
                    ], $ledger['lines']),
                    'balance_after' => $ledger['balance_after']->minor(),
                ];
            }

            $this->assertEquals($want, $got, "the general ledger, {$label}");
        }
    }

    /** Checking, savings, the card, receivables and payables, and the equation, on every day. @param array<string, mixed> $expected */
    private function assertTheBalancesByDay(array $expected): void
    {
        // As a balance sheet has them: what is owed is above zero.
        $accounts = ['checking' => ['1010', 1], 'savings' => ['1020', 1], 'card_owed' => ['2010', -1], 'receivables' => ['1200', 1], 'payables' => ['2100', -1]];
        $this->assertSame(array_keys($accounts), $expected['balances_by_day']['columns']);

        foreach ($expected['balances_by_day']['days'] as $day => $want) {
            $this->assertSame($want, array_map(fn (array $of): int => $of[1] * (int) DB::table('ledger_lines')->where('account_id', $this->accountId($of[0]))->where('entry_date', '<=', $day)->sum('amount_minor'), array_values($accounts)), "the accounts on {$day}");
        }

        foreach ($expected['equation_by_day']['days'] as $day => $want) {
            $report = app(BalanceSheet::class)->on($day);
            $this->assertSame($want, [$report->totalAssets->minor(), $report->totalLiabilities->minor(), $report->totalEquity->minor()], "assets, liabilities and equity on {$day}");
        }
    }

    /** The expense and the customer's payment among the bills, what that customer has after it, and the last id of each table. @param array<string, mixed> $expected */
    private function assertTheOtherDocuments(array $expected): void
    {
        $this->assertSame($expected['expenses'], Expense::query()->with(['contact', 'account', 'entry'])->where('id', '>=', $expected['expenses'][0]['id'])->orderBy('id')->get()->map(fn (Expense $expense): array => [
            'id' => $expense->id, 'key' => array_search($expense->id, $this->replayedExpenses, true), 'label' => $expense->label(), 'date' => substr((string) $expense->expense_date, 0, 10), 'vendor' => $expense->contact->name,
            'account' => $expense->account->code, 'method' => $expense->method, 'amount' => $expense->amount_minor, 'entry' => $expense->entry->number,
        ])->all());

        foreach ($expected['customer_payments'] as $want) {
            $payment = CustomerPayment::query()->findOrFail($want['id']);
            $this->assertSame([$want['customer'], $want['date'], $want['amount'], $want['method'], $want['reference'], $want['account'], $want['entry']], [
                Contact::query()->findOrFail($payment->contact_id)->name, substr((string) $payment->payment_date, 0, 10), $payment->amount_minor, $payment->method, $payment->reference,
                DB::table('ledger_accounts')->where('id', $payment->account_id)->value('code'), LedgerEntry::query()->findOrFail($payment->entry_id)->number,
            ]);
        }

        $hollis = Contact::query()->where('name', 'Hollis Academy of Music')->firstOrFail();
        $open = array_filter(app(Receivables::class)->invoicesOn('2027-10-08', $hollis->id), static fn (array $invoice): bool => $invoice['open_minor'] !== 0);
        $credit = app(Settlements::class)->creditsOn('2027-10-08')[$hollis->id] ?? 0;
        $this->assertSame($expected['hollis_after_it_pays'], ['invoices_open' => array_column($open, 'open_minor', 'number'), 'credit' => $credit, 'receivables' => array_sum(array_column($open, 'open_minor')) - $credit]);

        // A draft that was thrown away or became its invoice or entry leaves no row to read its id from.
        foreach (array_diff_key($expected['last_ids'], ['invoice_drafts' => 0, 'journal_drafts' => 0]) as $table => $id) {
            $this->assertSame($id, (int) DB::table($table)->max('id'), "the last id of {$table}");
        }

        foreach (['entries' => 'ledger_entries', 'bills' => 'vendor_bills', 'bill_payments' => 'bill_payments', 'vendor_credits' => 'vendor_credits', 'bill_applications' => 'bill_applications'] as $count => $table) {
            $this->assertSame($expected['counts'][$count], DB::table($table)->count(), $table);
        }
    }
}
