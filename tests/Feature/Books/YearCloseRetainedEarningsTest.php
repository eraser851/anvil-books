<?php

namespace Tests\Feature\Books;

use App\Journal\JournalDrafts;
use App\Ledger\YearClose;
use App\Opening\OpeningBalances;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\ReadsBookPages;
use Tests\Support\ReplaysTheLarkspurYear;
use Tests\TestCase;

/**
 * The year close page's "Retained earnings from {the next year's first day}":
 * the net income of every year up to and including the one being closed, as the
 * balance sheet of that day says it. In a first year it is that year's own net
 * income; from the second on it is not.
 */
class YearCloseRetainedEarningsTest extends TestCase
{
    use ReadsBookPages;
    use ReplaysTheLarkspurYear;
    use RunsOnEngines;

    /** @return array<string, string> the two figures over the button that closes the year */
    private function figures(int $year): array
    {
        $html = (string) $this->get(route('close.year', $year))->assertOk()->getContent();
        $this->assertStrictMarkup($html, "close {$year}");
        $this->assertSame(1, preg_match('~<dl class="figure-rows">(.*?)</dl>~s', $html, $list), 'the year can be closed');
        preg_match_all('~<dt>(.*?)</dt><dd>(.*?)</dd>~s', $list[1], $rows);

        return array_combine($rows[1], $rows[2]);
    }

    /** What the balance sheet page says of retained earnings on a day. */
    private function onTheBalanceSheet(string $day): string
    {
        return $this->statementLines((string) $this->get(route('reports.balance-sheet', ['date' => $day]))->assertOk()->getContent(), 'Balance sheet')["Retained earnings worked out: earlier years' net income"];
    }

    /** An entry through a draft, as a person posts one. */
    private function entry(string $date, string $debit, string $credit, int $amount): void
    {
        $drafts = app(JournalDrafts::class);
        $drafts->post($drafts->create($date, 'One entry', [['account_id' => $this->accountIds[$debit], 'amount_minor' => $amount], ['account_id' => $this->accountIds[$credit], 'amount_minor' => -$amount]]));
    }

    public function test_the_next_years_retained_earnings_hold_every_year_before_it(): void
    {
        $this->signInTheOwner();
        $this->loadTheLarkspurChart();
        $this->stepOn('2026-01-01');
        app(OpeningBalances::class)->enter('2026-01-01', $this->larkspurLines(self::larkspurYear()['entries'][0]['lines']));

        // 2026: income 2,000.00 and rent 500.00. 2027: rent 120.00 and nothing earned.
        $this->entry('2026-03-01', '1010', '4010', 200000);
        $this->entry('2026-03-02', '6010', '1010', 50000);
        $this->entry('2027-06-30', '6010', '1010', 12000);

        $this->stepOn('2028-01-10');
        $this->assertSame(['Net income of 2026' => '1,500.00', 'Retained earnings from January 1, 2027' => '1,500.00, worked out'], $this->figures(2026));
        app(YearClose::class)->close(2026);

        $this->assertSame(['Net income of 2027' => '(120.00)', 'Retained earnings from January 1, 2028' => '1,380.00, worked out'], $this->figures(2027));
        $this->assertSame('1,380.00', $this->onTheBalanceSheet('2028-01-01'));

        // What is posted to the account itself counts too, as on the balance sheet.
        $this->entry('2027-07-01', '1010', '3800', 2500);
        $this->assertSame('1,405.00, worked out', $this->figures(2027)['Retained earnings from January 1, 2028']);
        $this->assertSame('1,405.00', $this->onTheBalanceSheet('2028-01-01'));

        // The close itself changes neither.
        app(YearClose::class)->close(2027);
        $this->assertSame('1,405.00', $this->onTheBalanceSheet('2028-01-01'));
    }
}
