<?php

namespace Tests\Feature\Banking;

use App\Http\Books\Figures;
use App\Models\LedgerAccount;
use App\Models\Reconciliation;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\MakesDeposits;
use Tests\Support\ReadsBookPages;
use Tests\Support\StagesLarkspurBank;
use Tests\TestCase;

/**
 * The bank fixture's statements of August 2027 as the pages say them, against
 * expected.json: each report's sums, what was outstanding and its bank lines,
 * on the page and in the CSV file; and the strip on the account's own page.
 */
class LarkspurStatementPagesTest extends TestCase
{
    use MakesDeposits;
    use ReadsBookPages;
    use RunsOnEngines;
    use StagesLarkspurBank;

    public function test_each_august_report_has_the_fixtures_figures(): void
    {
        $this->through('none', 'imported', 'reconciled');
        $statements = array_filter($this->expected['reconciliations'], static fn (array $row): bool => $row['end_date'] === '2027-08-31');
        $this->assertCount(3, $statements);

        foreach ($statements as $expected) {
            $id = $this->accountId($expected['account']);
            $account = LedgerAccount::query()->findOrFail($id);
            $statement = Reconciliation::query()->where('account_id', $id)->sole();
            $card = $account->subtype === 'credit_card';
            $figure = static fn (int $minor): string => $card ? self::signed(-$minor).' owed' : self::signed($minor);
            $address = route('bank.statements.show', $statement);
            $html = (string) $this->get($address)->assertOk()->getContent();
            $this->assertStrictMarkup($html, $expected['key']);
            $this->assertPageSays($html, 'The books\' balance on August 31, 2027 '.$figure($expected['books']), 'The statement\'s closing balance '.$figure($expected['closing']), "on the entries up to {$expected['last_entry']}");

            // The bank's lines of the statement, from the fixture's own list, with the balance after each worked out here.
            $lines = $this->tableRows($html, 'Bank lines on this statement');
            $this->assertCount($expected['bank_lines'] + 1, $lines);
            $this->assertStringContainsString('July 31, 2027', $lines[0][0]);
            $this->assertSame($figure($expected['start_balance']), end($lines[0]));
            $balance = $expected['start_balance'];
            $rows = $this->linesOf($expected['account']);
            $this->assertCount($expected['bank_lines'], $rows);

            foreach ($rows as $index => $row) {
                $balance += $row['amount'];
                [, $date, $books, $amount, $after] = $lines[$index + 1];
                $this->assertSame([Figures::short($row['date']), self::signed($row['amount']), $figure($balance)], [$date, $amount, $after], "{$expected['key']}, line {$index}");
                $this->assertNotSame('', $books);
            }

            $this->assertSame($expected['closing'], $balance);

            if ($expected['outstanding'] === []) {
                $this->assertPageSays($html, 'Nothing: the bank has shown everything in the books by then.');
            } else {
                $this->assertCount($expected['outstanding_count'], $this->tableRows($html, 'Outstanding'));
                $this->assertSame([['Outstanding', self::signed($expected['outstanding_total'])]], $this->tableRows($html, 'Outstanding', 'tfoot'));
            }

            $csv = $this->get("{$address}?format=csv")->assertOk();
            $this->assertStringContainsString("reconciliation-{$expected['account']}-2027-08-31.csv", (string) $csv->headers->get('Content-Disposition'));

            foreach ($rows as $row) {
                $this->assertStringContainsString($row['date'], (string) $csv->getContent());
            }

            $this->assertPageSays((string) $this->get(route('reports.ledger', ['account' => $id]))->assertOk()->getContent(), 'Reconciled through', 'August 31, 2027', self::signed($expected['outstanding_total']));
        }

        $this->assertPageSays((string) $this->get(route('bank.undeposited'))->assertOk()->getContent(), 'Nothing is waiting');
        $this->assertPageSays((string) $this->get(route('bank.deposits'))->assertOk()->getContent(), 'Deposit 1', '548.56', 'Matched');
    }

    /** The last of the browser test's stages: a match with a side on each side of the end date, and an entry recorded after a report. */
    public function test_a_match_across_the_end_date_and_an_entry_recorded_since(): void
    {
        $this->through('none', 'imported', 'reconciled', 'typed', 'ruled', 'waiting');
        $savings = $this->accountId('1020');
        // The bank took 64.20 out on August 31, which the books have on September 1.
        $html = (string) $this->get(route('bank.reconcile', [$savings, 'end' => '2027-08-31', 'closing' => '4522.08']))->assertOk()->assertSee('Finish this statement')->getContent();
        $this->assertStrictMarkup($html, 'across the end date');
        $this->assertPageSays($html, 'The books\' balance on August 31, 2027 4,586.28', '1 matched, with one side after it', '−64.20', 'The statement\'s closing balance 4,522.08');
        $this->assertSame([['KEYLINE PARTS SUPPLY', 'Aug 31, 2027', 'Sep 1, 2027', '−64.20']], array_map(static fn (array $row): array => [$row[0], $row[1], $row[3], $row[4]], $this->tableRows($html, 'Matches with one side after the end date')));

        // The first file was taken on August 12, before that day's last line: its balance is no sign of where to look.
        // Checking, undone: a line of 7.50 that is on no statement, so the bank's lines come to that much more.
        $off = (string) $this->get(route('bank.reconcile', [$this->accountId('1010'), 'end' => '2027-08-31', 'closing' => '3746.71']))->assertOk()->getContent();
        $this->assertPageSays($off, 'They come to 3,754.21: $7.50 more than 3,746.71', 'A difference of $7.50: what to look for', 'Money in of 7.50 that is on the statement once.', 'They are apart on August 31, 2027.', 'The file\'s balance is from before the day\'s last line, or a line is here twice');

        $card = Reconciliation::query()->where('account_id', $this->accountId('2010'))->sole();
        $rows = $this->tableRows((string) $this->get(route('bank.statements.show', $card))->assertOk()->getContent(), 'posted after the report');
        $this->assertCount(1, $rows);
        $this->assertSame(['Aug 30, 2027', 'Sep 1, 2027', '−31.15'], [$rows[0][1], $rows[0][2], $rows[0][4]]);
        $this->assertTheBooksHold();
    }

    private function through(string ...$stages): void
    {
        $kept = tempnam(sys_get_temp_dir(), 'larkspur');

        foreach ($stages as $stage) {
            $this->stageOfTheBank($stage, $kept);
        }

        unlink($kept);
    }

    /** @return list<array<string, mixed>> the account's bank lines of August that stand, by date and id */
    private function linesOf(string $code): array
    {
        $rows = array_values(array_filter($this->expected['bank_lines'], static fn (array $row): bool => $row['account'] === $code && $row['date'] <= '2027-08-31' && $row['counts']));
        usort($rows, static fn (array $a, array $b): int => [$a['date'], $a['id']] <=> [$b['date'], $b['id']]);

        return $rows;
    }

    private static function signed(int $minor): string
    {
        return ($minor < 0 ? '−' : '').self::plainCents($minor);
    }
}
