<?php

namespace Tests\Feature\Ledger;

use Anvil\Core\Money;
use App\Csv\CsvReader;
use App\Ledger\ChartOfAccounts;
use App\Ledger\Dates;
use App\Ledger\Reasons;
use App\Ledger\Refused;
use App\Ledger\Reports\BalanceSheet;
use App\Ledger\Reports\BalanceSheetReport;
use App\Ledger\Reports\ByContact;
use App\Ledger\Reports\GeneralLedger;
use App\Ledger\Reports\IncomeStatement;
use App\Ledger\Reports\Journal;
use App\Ledger\Reports\TrialBalance;
use App\Models\LedgerAccount;
use App\Opening\OpeningBalances;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\ReplaysTheLarkspurYear;
use Tests\TestCase;

/**
 * The proof of the reports (order step 10): the fixture's year is posted
 * through the services (the chart, the contacts and the opening entry
 * included), and every report the fixture worked out by hand (expected.json)
 * is compared with what the report services give, to the cent: the trial
 * balance and the balance sheet on every report date, retained earnings
 * worked out, the income statement for every month, quarter, the year and
 * January 2027, the general ledger of every account for 2026 and for January
 * 2027 with its running balances, receivables and payables by contact, and
 * the accounting equation on every day from January 1, 2026 to January 31,
 * 2027. Then the reports are checked against each other, the CSVs against
 * the reports, the cut-offs, and the refusals the mockups word from this
 * ledger. Runs on whichever engine ANVIL_TEST_DB selects.
 */
class LarkspurReportsTest extends TestCase
{
    use ReplaysTheLarkspurYear;
    use RunsOnEngines;

    /** Every figure compared with expected.json, counted. */
    private int $figures = 0;

    private static function cents(Money $amount): int
    {
        return $amount->minor();
    }

    private function same(mixed $want, mixed $got, string $what): void
    {
        $this->assertSame($want, $got, $what);
        array_walk_recursive($want, function (mixed $value): void {
            if (is_int($value)) {
                $this->figures++;
            }
        });
    }

    public function test_every_report_equals_the_hand_worked_fixture_to_the_cent(): void
    {
        $this->replayTheLarkspurYear();
        $expected = self::larkspurExpected();

        $trialBalance = app(TrialBalance::class);
        $balanceSheet = app(BalanceSheet::class);
        $incomeStatement = app(IncomeStatement::class);
        $byContact = app(ByContact::class);
        $generalLedger = app(GeneralLedger::class);

        foreach ($expected['trial_balances'] as $date => $want) {
            $report = $trialBalance->on($date);
            $this->same($want, [
                'rows' => array_map(static fn (array $row): array => ['code' => $row['code'], 'name' => $row['name'], 'debit' => self::cents($row['debit']), 'credit' => self::cents($row['credit'])], $report->rows),
                'debit_total' => self::cents($report->debitTotal),
                'credit_total' => self::cents($report->creditTotal),
            ], "trial balance on {$date}");
        }

        foreach ($expected['balance_sheets'] as $date => $want) {
            $this->same($want, self::balanceSheetAsTheFixtureWritesIt($balanceSheet->on($date)), "balance sheet on {$date}");
        }

        foreach ($expected['retained_earnings'] as $date => $want) {
            $report = $balanceSheet->on($date);
            $this->same($want, [
                'posted' => self::cents($report->retainedEarningsPosted),
                'earlier_years_net_income' => self::cents($report->earlierYearsNetIncome),
                'retained_earnings' => self::cents($report->retainedEarnings),
                'net_income_this_year' => self::cents($report->netIncomeThisYear),
            ], "retained earnings on {$date}");
        }

        foreach ($expected['income_statements'] as $label => $want) {
            $report = $incomeStatement->between($want['from'], $want['to']);
            $part = static fn (string $name): array => array_map(static fn (array $row): array => ['code' => $row['account']->code, 'name' => $row['account']->name, 'amount' => self::cents($row['amount'])], $report->parts[$name]['rows']);
            $this->same($want, [
                'from' => $report->from,
                'to' => $report->to,
                'income' => $part('income'),
                'total_income' => self::cents($report->parts['income']['total']),
                'cost_of_sales' => $part('cost_of_sales'),
                'total_cost_of_sales' => self::cents($report->parts['cost_of_sales']['total']),
                'gross_profit' => self::cents($report->grossProfit),
                'expenses' => $part('expense'),
                'total_expenses' => self::cents($report->parts['expense']['total']),
                'other_income' => $part('other_income'),
                'total_other_income' => self::cents($report->parts['other_income']['total']),
                'other_expenses' => $part('other_expense'),
                'total_other_expenses' => self::cents($report->parts['other_expense']['total']),
                'net_income' => self::cents($report->netIncome),
            ], "income statement {$label}");
            $this->assertTrue($report->showsGrossProfit, 'the chart has a cost of sales account');
        }

        foreach ($expected['ledgers'] as $label => $want) {
            [$from, $to] = explode(' to ', $label);
            $got = [];

            foreach ($generalLedger->between($from, $to)->ledgers as $ledger) {
                $got[$ledger['account']->code] = [
                    'name' => $ledger['account']->name,
                    'balance_before' => self::cents($ledger['balance_before']),
                    'lines' => array_map(static fn (array $line): array => [
                        'date' => $line['date'],
                        'number' => $line['number'],
                        'memo' => $line['memo'],
                        'contact' => $line['contact'],
                        'debit' => self::cents($line['debit']),
                        'credit' => self::cents($line['credit']),
                        'balance' => self::cents($line['balance']),
                    ], $ledger['lines']),
                    'balance_after' => self::cents($ledger['balance_after']),
                ];
            }

            $this->assertSame(array_map('strval', array_keys($want)), array_map('strval', array_keys($got)), "the accounts in the general ledger for {$label}");
            $this->same(array_values($want), array_values($got), "the general ledger for {$label}");
        }

        foreach (['receivables', 'payables'] as $side) {
            foreach ($expected[$side] as $date => $want) {
                $report = $byContact->on($date)->{$side};
                $got = [];

                foreach ($report['rows'] as $row) {
                    $got[$row['contact']] = self::cents($row['amount']);
                }

                $this->same($want, ['by_contact' => $got, 'total' => self::cents($report['total'])], "{$side} by contact on {$date}");
            }
        }

        // The accounting equation on every day, as the balance sheet shows it.
        foreach ($expected['equation_by_day']['days'] as $day => [$assets, $liabilities, $equity]) {
            $report = $balanceSheet->on($day);
            $this->same([$assets, $liabilities, $equity], [self::cents($report->totalAssets), self::cents($report->totalLiabilities), self::cents($report->totalEquity)], "the equation on {$day}");
            $this->assertTrue($report->balances(), "assets equal liabilities plus equity on {$day}");
        }

        // Every figure, counted once: none skipped, none differing.
        // 730 trial balance, 259 balance sheet, 56 retained earnings, 356 income statement, 1485 general ledger, 63 receivables,
        // 40 payables and 1188 equation figures.
        $this->assertSame(4177, $this->figures, 'figures compared with expected.json');
    }

    public function test_the_reports_agree_with_each_other_and_their_csvs_carry_the_same_figures(): void
    {
        $this->replayTheLarkspurYear();
        $year = self::larkspurYear();

        $trialBalance = app(TrialBalance::class);
        $balanceSheet = app(BalanceSheet::class);
        $byContact = app(ByContact::class);
        $generalLedger = app(GeneralLedger::class);
        $incomeStatement = app(IncomeStatement::class);

        foreach ($year['report_dates']['as_of'] as $date) {
            $tb = $trialBalance->on($date);
            $bs = $balanceSheet->on($date);
            $contacts = $byContact->on($date);
            $this->assertTrue($tb->balances(), "the trial balance balances on {$date}");
            $this->assertTrue($bs->balances(), "the balance sheet balances on {$date}");

            $figure = static function (string $code) use ($tb): Money {
                foreach ($tb->rows as $row) {
                    if ($row['code'] === $code) {
                        return $row['debit']->minus($row['credit']);
                    }
                }

                return Money::zero();
            };

            // By contact adds up to the role accounts.
            $this->assertTrue($contacts->receivables['total']->equals($figure('1200')), "receivables by contact equal 1200 on {$date}");
            $this->assertTrue($contacts->payables['total']->equals($figure('2100')->negated()), "payables by contact equal 2100 on {$date}");

            // Each general ledger ends at the trial balance's figure (retained earnings at what is posted to it).
            $yearStart = Dates::plain($tb->yearStart);
            foreach ($generalLedger->between($yearStart, $date)->ledgers as $ledger) {
                $code = $ledger['account']->code;
                $want = $code === '3800' ? $figure('3800')->plus($tb->retainedEarnings['earlier_years']) : $figure($code);
                $this->assertTrue($ledger['balance_after']->equals($want), "the ledger of {$code} ends at the trial balance's figure on {$date}");
            }

            // The trial balance's CSV carries its figures.
            $rows = array_values((new CsvReader)->read($tb->csv()));
            $this->assertSame(['Code', 'Account', 'Debit', 'Credit', 'Note'], $rows[0]);
            $this->assertSame(['', 'Totals', $tb->debitTotal->toPlainString(), $tb->creditTotal->toPlainString()], array_slice($rows[count($rows) - 1], 0, 4));
            $this->assertCount(count($tb->rows) + 2, $rows);

            // The balance sheet's CSV carries its totals.
            $last = array_values((new CsvReader)->read($bs->csv()));
            $this->assertSame($bs->totalLiabilitiesAndEquity()->toPlainString(), $last[count($last) - 1][4]);
        }

        // Net income on the income statement equals the change in worked-out earnings over the period, for every period.
        foreach ($year['report_dates']['periods'] as $period) {
            $before = $balanceSheet->on(Dates::addDays($period['from'], -1));
            $after = $balanceSheet->on($period['to']);
            $change = $after->retainedEarnings->plus($after->netIncomeThisYear)->minus($before->retainedEarnings)->minus($before->netIncomeThisYear);
            $this->assertTrue($incomeStatement->between($period['from'], $period['to'])->netIncome->equals($change), "net income for {$period['label']} is the change in earnings");
        }

        // The CSVs: plain numbers, no symbol, every figure of the report.
        $is = $incomeStatement->between('2026-01-01', '2026-12-31');
        $isRows = array_values((new CsvReader)->read($is->csv()));
        $this->assertSame(['', '', 'Net income', '9172.62'], $isRows[count($isRows) - 1]);
        $this->assertContains(['', '', 'Gross profit', '29941.80'], $isRows);
        $this->assertStringNotContainsString('$', $is->csv());

        $gl = $generalLedger->between('2026-01-01', '2026-12-31', LedgerAccount::query()->where('code', '1010')->value('id'));
        $glRows = array_values((new CsvReader)->read($gl->csv()));
        $this->assertCount(52 + 3, $glRows, 'header, balance before, 52 lines, balance after');
        $this->assertSame(['1010', 'Checking', '2026-01-01', 'OB-0001', 'Opening balances moved in from the spreadsheet', '', '', '18240.55', '', '18240.55'], $glRows[2]);
        $this->assertSame('5604.43', $glRows[54][9]);

        $contacts = $byContact->on('2026-03-31');
        $this->assertSame([['Side', 'Contact', 'Amount'], ['Owed to you', 'Westbrook Community Choir', '810.00'], ['Owed to you', 'Hollis Academy of Music', '679.64'], ['Owed to you', 'Tamsin Okafor', '515.00'], ['Owed to you', 'Pinecrest Senior Living', '-54.88'], ['Owed to you', 'Total, 1200 Accounts receivable', '1949.76'], ['You owe', 'Keyline Parts Supply', '276.30'], ['You owe', 'Cedar Lane Properties', '188.60'], ['You owe', 'Total, 2100 Accounts payable', '464.90']], array_values((new CsvReader)->read($contacts->csv())));

        // The journal: April 2026 as the mockup draws it, 8 entries, the reversal named both ways.
        $april = app(Journal::class)->between('2026-04-01', '2026-04-30');
        $this->assertSame(['J-0052', 'J-0053', 'J-0054', 'J-0055', 'J-0056', 'J-0057', 'J-0058', 'J-0059'], array_column($april->entries, 'number'));
        $this->assertSame(['4776', '200464', '36619', '36619', '70359', '404309', '295700', '38000'], array_map(static fn (array $entry): string => (string) $entry['total']->minor(), $april->entries));
        $this->assertSame('J-0045', $april->entries[2]['reverses']);
        $march = app(Journal::class)->between('2026-03-01', '2026-03-31')->entries;
        $reversed = $march[array_search('J-0045', array_column($march, 'number'), true)];
        $this->assertSame('J-0054', $reversed['reversed_by']);
        $this->assertSame(['type' => 'ledger_entry', 'id' => $reversed['id'], 'event' => 'reversed'], $april->entries[2]['source']);
        $withSavings = app(Journal::class)->between('2026-01-01', '2026-12-31', LedgerAccount::query()->where('code', '1020')->value('id'));
        $this->assertSame(['OB-0001', 'J-0050', 'J-0069', 'J-0080', 'J-0090', 'J-0107'], array_slice(array_column($withSavings->entries, 'number'), 0, 6));
        $journalCsv = array_values((new CsvReader)->read($april->csv()));
        $this->assertSame(['Date', 'Number', 'Kind', 'Memo', 'Source', 'Reverses', 'Reversed by', 'Line', 'Code', 'Account', 'Contact', 'Debit', 'Credit', 'Line memo'], $journalCsv[0]);
        $this->assertSame(array_sum(array_map(static fn (array $entry): int => count($entry['lines']), $april->entries)) + 1, count($journalCsv));
    }

    public function test_each_report_cuts_off_at_its_date_before_the_books_start_and_in_closed_years(): void
    {
        $this->replayTheLarkspurYear();

        // Before the books start: nothing.
        $tb = app(TrialBalance::class)->on('2025-12-31');
        $this->assertSame([], $tb->rows);
        $this->assertTrue($tb->debitTotal->isZero() && $tb->creditTotal->isZero());
        $bs = app(BalanceSheet::class)->on('2025-12-31');
        $this->assertSame(['asset' => [], 'liability' => [], 'equity' => []], $bs->sections);
        $this->assertTrue($bs->totalAssets->isZero() && $bs->balances());
        $this->assertSame([], app(ByContact::class)->on('2025-12-31')->receivables['rows']);
        $this->assertSame([], app(GeneralLedger::class)->between('2025-01-01', '2025-12-31')->ledgers);
        $this->assertSame([], app(Journal::class)->between('2025-01-01', '2025-12-31')->entries);
        $this->assertTrue(app(IncomeStatement::class)->between('2025-01-01', '2025-12-31')->netIncome->isZero());

        // A date in the closed year reads as it was worked out, whatever has been closed since; the late bill (posted in
        // 2027, dated December 2026) is in it, as the fixture's convention says.
        $this->assertSame('78288.87', app(TrialBalance::class)->on('2026-12-31')->debitTotal->toPlainString());

        // The first day of a fiscal year: last year's income and expense have moved to retained earnings, worked out.
        $first = app(TrialBalance::class)->on('2027-01-01');
        $retained = array_values(array_filter($first->rows, static fn (array $row): bool => $row['code'] === '3800'))[0];
        $this->assertSame(['0.00', '9172.62', true], [$retained['debit']->toPlainString(), $retained['credit']->toPlainString(), $retained['worked_out']]);
        $this->assertSame([], array_values(array_filter($first->rows, static fn (array $row): bool => (int) $row['code'] >= 4000)));

        // A ledger over the year end starts income and expense again at zero on the first day of the new year.
        $rent = app(GeneralLedger::class)->between('2026-12-01', '2027-01-31', LedgerAccount::query()->where('code', '6010')->value('id'))->ledgers[0];
        $this->assertSame('9350.00', $rent['balance_before']->toPlainString(), 'January to November 2026');
        $this->assertSame([false, true], array_column($rent['lines'], 'year_start'));
        $this->assertSame(['10200.00', '850.00'], array_map(static fn (array $line): string => $line['balance']->toPlainString(), $rent['lines']));
        $this->assertSame('850.00', $rent['balance_after']->toPlainString());
    }

    public function test_the_refusals_the_mockups_word_from_this_ledger(): void
    {
        $this->replayTheLarkspurYear();
        $this->travelTo('2027-01-31 12:00:00');
        $chart = app(ChartOfAccounts::class);
        $id = static fn (string $code): int => (int) LedgerAccount::query()->where('code', $code)->value('id');

        // BM20: retiring an account with a balance.
        try {
            $chart->retire($id('1020'));
            $this->fail('Savings was retired with a balance');
        } catch (Refused $refused) {
            $this->assertSame([Reasons::RETIRE_WITH_BALANCE], $refused->reasons());
            $this->assertSame('Savings wasn\'t retired. It has a balance of $6,085.13 on January 31, 2027. Move the balance to another account with a journal entry, then retire it.', $refused->getMessage());
        }

        // BM19: a code used.
        try {
            $chart->change($id('6070'), ['code' => '6050']);
            $this->fail('6070 took a code in use');
        } catch (Refused $refused) {
            $this->assertSame('Code 6050 is already 6050 Office supplies. Each code is used once.', $refused->getMessage());
        }

        // BM18: the type of an account with lines.
        try {
            $chart->change($id('6070'), ['type' => 'asset', 'subtype' => 'other_asset']);
            $this->fail('6070 changed type');
        } catch (Refused $refused) {
            $this->assertSame([Reasons::TYPE_FIXED], $refused->reasons());
            $this->assertSame('The type can\'t change: entries are posted to this account.', $refused->getMessage());
        }

        // An expense account at zero this fiscal year retires: Advertising had $240.00 in 2026 and nothing in 2027.
        $this->assertNotNull($chart->retire($id('6070'))->retired_at);

        // BM39: the opening entry, once its date is closed.
        $state = app(OpeningBalances::class)->state();
        $this->assertSame('OB-0001', $state['entry']?->number);
        $this->assertFalse($state['correctable']);
        $this->assertSame(Reasons::OPENING_ENTRY_LOCKED, $state['refusal']?->reason);
        $this->assertSame('January 1, 2026 is in closed books (closed through December 31, 2026), so the opening entry can\'t be reversed now. Correct an opening balance with an ordinary journal entry, dated in open books.', $state['refusal']?->sentence);
    }

    /**
     * A balance sheet in expected.json's shape.
     *
     * @return array<string, mixed>
     */
    private static function balanceSheetAsTheFixtureWritesIt(BalanceSheetReport $report): array
    {
        $section = static function (array $groups): array {
            $out = [];

            foreach ($groups as $subtype => $group) {
                $out[$subtype] = array_map(static fn (array $row): array => ['code' => $row['account']->code, 'name' => $row['account']->name, 'amount' => self::cents($row['amount'])], $group['rows']);
            }

            return $out;
        };

        return [
            'assets' => $section($report->sections['asset']),
            'liabilities' => $section($report->sections['liability']),
            'equity' => $section($report->sections['equity']),
            'retained_earnings' => self::cents($report->retainedEarnings),
            'net_income_this_year' => self::cents($report->netIncomeThisYear),
            'total_assets' => self::cents($report->totalAssets),
            'total_liabilities' => self::cents($report->totalLiabilities),
            'total_equity' => self::cents($report->totalEquity),
            'total_liabilities_and_equity' => self::cents($report->totalLiabilitiesAndEquity()),
        ];
    }
}
