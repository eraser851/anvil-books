<?php

namespace Tests\Feature\Books;

use App\History\Action;
use App\History\History;
use App\Ledger\LedgerCheck;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\ReadsBookPages;
use Tests\Support\ReplaysTheLarkspurYear;
use Tests\TestCase;

/**
 * The report pages on the fixture's whole year, posted through the services
 * (order step 11): the figures each page draws, read out of its HTML, equal
 * the hand-worked expected.json, to the cent, on several dates; every
 * page's CSV comes as a file; no table writes a currency symbol, and the
 * statements write an amount on the other side in brackets. Then the states
 * the mockups draw: nothing posted yet, and the last ledger check failed.
 */
class ReportPagesTest extends TestCase
{
    use ReadsBookPages;
    use ReplaysTheLarkspurYear;
    use RunsOnEngines;

    public function test_the_report_pages_draw_the_fixture_figures_to_the_cent(): void
    {
        $this->replayTheLarkspurYear();
        $expected = self::larkspurExpected();
        $pages = 0;

        foreach (['2026-03-31', '2026-06-30', '2026-12-31', '2027-01-31'] as $date) {
            $want = $expected['trial_balances'][$date];
            $html = $this->get(route('reports', ['date' => $date]))->assertOk()->getContent();
            $this->assertStrictMarkup($html, "trial balance {$date}");
            $pages++;

            $got = array_map(static fn (array $row): array => [$row[0], $row[1], $row[2]], $this->tableRows($html, 'Trial balance on'));
            $this->assertSame(array_map(static fn (array $row): array => [$row['code'].' '.$row['name'], self::cellCents($row['debit']), self::cellCents($row['credit'])], $want['rows']), $got, "trial balance rows on {$date}");
            $this->assertSame([['Totals', self::plainCents($want['debit_total']), self::plainCents($want['credit_total'])]], $this->tableRows($html, 'Trial balance on', 'tfoot'));
            $this->assertStringNotContainsString('$', implode('', array_merge(...$got)), 'no symbol in the trial balance');
        }

        // December 31, 2026: 78,288.87 each side; 2027 shows retained earnings worked out.
        $this->get(route('reports', ['date' => '2026-12-31']))->assertSee('Debits equal credits: <strong>78,288.87</strong> each side.', false);
        $this->get(route('reports', ['date' => '2027-01-31']))->assertSee('class="worked-out"', false)->assertSee("earlier years' net income, \$9,172.62", false);

        foreach (['2026-03-31', '2026-12-31', '2027-01-31'] as $date) {
            $want = $expected['balance_sheets'][$date];
            $html = $this->get(route('reports.balance-sheet', ['date' => $date]))->assertOk()->getContent();
            $this->assertStrictMarkup($html, "balance sheet {$date}");
            $pages++;

            $lines = [];

            foreach ($this->tableRows($html, 'Balance sheet on') as $row) {
                if (count($row) === 2) {
                    $lines[$row[0]] = $row[1];
                }
            }

            foreach (['assets', 'liabilities', 'equity'] as $section) {
                foreach ($want[$section] as $group) {
                    foreach ($group as $row) {
                        $this->assertSame(self::bracketedCents($row['amount']), $lines[$row['code'].' '.$row['name']] ?? null, "{$row['code']} on the balance sheet on {$date}");
                    }
                }
            }

            $this->assertSame(self::bracketedCents($want['total_assets']), $lines['Total assets']);
            $this->assertSame(self::bracketedCents($want['total_liabilities']), $lines['Total liabilities']);
            $this->assertSame(self::bracketedCents($want['total_equity']), $lines['Total equity']);
            $this->assertSame(self::bracketedCents($want['total_liabilities_and_equity']), $lines['Total liabilities and equity']);
            $this->assertSame(self::bracketedCents($want['net_income_this_year']), $lines['Net income this year']);
            $this->assertSame(self::bracketedCents($want['retained_earnings']), $lines["Retained earnings worked out: earlier years' net income"]);
        }

        $this->get(route('reports.balance-sheet', ['date' => '2026-12-31']))
            ->assertSee('Assets equal liabilities plus equity: <strong>23,499.36</strong> = <strong>23,499.36</strong>', false)
            ->assertSee('(5,310.00)')
            ->assertSee('(24,500.00)');

        foreach (['2026', '2026-Q1', '2027-01'] as $label) {
            $want = $expected['income_statements'][$label];
            $html = $this->get(route('reports.income-statement', ['from' => $want['from'], 'to' => $want['to']]))->assertOk()->getContent();
            $this->assertStrictMarkup($html, "income statement {$label}");
            $pages++;

            $lines = [];

            foreach ($this->tableRows($html, 'Income statement,') as $row) {
                if (count($row) === 2) {
                    $lines[$row[0]] = $row[1];
                }
            }

            foreach (['income', 'cost_of_sales', 'expenses', 'other_income', 'other_expenses'] as $part) {
                foreach ($want[$part] as $row) {
                    $this->assertSame(self::bracketedCents($row['amount']), $lines[$row['code'].' '.$row['name']] ?? null, "{$row['code']} in {$label}");
                }
            }

            $this->assertSame(self::bracketedCents($want['total_income']), $lines['Total income']);
            $this->assertSame(self::bracketedCents($want['total_expenses']), $lines['Total expenses']);
            $this->assertSame(self::bracketedCents($want['net_income']), $lines['Net income']);
        }

        $this->get(route('reports.income-statement', ['from' => '2026-01-01', 'to' => '2026-12-31']))->assertSeeInOrder(['Gross profit', '29,941.80', 'Net income', '9,172.62']);

        foreach (['2026-03-31', '2027-01-31'] as $date) {
            $html = $this->get(route('reports.by-contact', ['date' => $date]))->assertOk()->getContent();
            $this->assertStrictMarkup($html, "by contact {$date}");
            $pages++;

            foreach (['Receivables' => $expected['receivables'][$date], 'Payables' => $expected['payables'][$date]] as $caption => $want) {
                $got = $this->tableRows($html, "{$caption} by contact");
                $this->assertEqualsCanonicalizing(array_map(fn (string $name, int $amount): array => [$name, self::bracketedCents($amount)], array_keys($want['by_contact']), $want['by_contact']), $got, "{$caption} on {$date}");
                $this->assertSame(self::bracketedCents($want['total']), $this->tableRows($html, "{$caption} by contact", 'tfoot')[0][1]);
            }
        }

        $this->get(route('reports.by-contact', ['date' => '2026-03-31']))->assertSee('(54.88)');

        foreach (['2026-01-01 to 2026-12-31' => ['1010', '4010', '1510'], '2027-01-01 to 2027-01-31' => ['1010', '2100']] as $range => $codes) {
            [$from, $to] = explode(' to ', $range);

            foreach ($codes as $code) {
                $want = $expected['ledgers'][$range][$code];
                $html = $this->get(route('reports.ledger', ['account' => $this->accountIds[$code], 'from' => $from, 'to' => $to]))->assertOk()->getContent();
                $this->assertStrictMarkup($html, "general ledger {$code} {$range}");
                $pages++;

                if ($want['lines'] === []) {
                    $this->assertStringContainsString('Nothing posted to this account between these dates', $html);
                    $this->assertStringContainsString('Its balance is '.self::bracketedCents(abs($want['balance_after'])).'.', $html);

                    continue;
                }

                $rows = $this->tableRows($html, "{$code} ");
                $lines = array_values(array_filter($rows, static fn (array $row): bool => count($row) === 7));
                $this->assertCount(count($want['lines']), $lines, "{$code} lines in {$range}");

                foreach ($want['lines'] as $i => $line) {
                    $this->assertSame($line['number'], $lines[$i][1]);
                    $this->assertSame(self::cellCents($line['debit']), $lines[$i][4]);
                    $this->assertSame(self::cellCents($line['credit']), $lines[$i][5]);
                }

                $this->assertStringEndsWith(self::bracketedCents(abs($want['balance_after'])), $this->tableRows($html, "{$code} ", 'tfoot')[0][1]);
            }
        }

        $this->assertSame(17, $pages);
    }

    public function test_every_report_gives_its_csv_as_a_file(): void
    {
        $this->replayTheLarkspurYear();

        foreach ([
            route('reports', ['date' => '2026-12-31', 'format' => 'csv']) => 'trial-balance-2026-12-31.csv',
            route('reports.balance-sheet', ['date' => '2026-12-31', 'format' => 'csv']) => 'balance-sheet-2026-12-31.csv',
            route('reports.income-statement', ['from' => '2026-01-01', 'to' => '2026-12-31', 'format' => 'csv']) => 'income-statement-2026-01-01-to-2026-12-31.csv',
            route('reports.by-contact', ['date' => '2026-03-31', 'format' => 'csv']) => 'by-contact-2026-03-31.csv',
            route('reports.ledger', ['account' => $this->accountIds['1010'], 'from' => '2026-01-01', 'to' => '2026-12-31', 'format' => 'csv']) => 'general-ledger-1010-2026-01-01-to-2026-12-31.csv',
        ] as $url => $name) {
            $response = $this->get($url)->assertOk();
            $this->assertStringContainsString('text/csv', (string) $response->headers->get('Content-Type'));
            $this->assertStringContainsString($name, (string) $response->headers->get('Content-Disposition'));
        }

        $this->assertStringContainsString('78288.87', str_replace(',', '', (string) $this->get(route('reports', ['date' => '2026-12-31', 'format' => 'csv']))->getContent()));
    }

    public function test_before_anything_is_posted_every_report_says_so(): void
    {
        $this->signInTheOwner();

        foreach (['reports', 'reports.ledger', 'reports.balance-sheet', 'reports.income-statement', 'reports.by-contact'] as $route) {
            $html = $this->get(route($route))->assertOk()->assertSee('Nothing posted yet')->assertSee('Start with your opening balances.')->getContent();
            $this->assertStrictMarkup($html, $route);
        }
    }

    public function test_every_report_says_when_the_last_ledger_check_found_a_problem(): void
    {
        $this->replayTheLarkspurYear();

        History::record(Action::LEDGER_CHECKED, Action::SUBJECT_LEDGER, null, null, [
            'passed' => false, 'entries' => 112, 'lines' => 467, 'debits' => 0, 'credits' => 0,
            'faults' => [['code' => LedgerCheck::CHAIN_BROKEN, 'sentence' => 'J-0045 does not match its fingerprint: the entry, its lines or the entry before it changed after it was posted.']],
        ]);

        foreach (['reports', 'reports.balance-sheet', 'reports.income-statement', 'reports.by-contact', 'reports.ledger'] as $route) {
            $this->get(route($route))
                ->assertOk()
                ->assertSee('The ledger check found a problem.')
                ->assertSee('Entry J-0045 no longer matches its fingerprint: something changed it outside '.config('anvil.name').', such as a database tool or a restore.');
        }
    }
}
