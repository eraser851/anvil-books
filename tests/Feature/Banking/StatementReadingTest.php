<?php

namespace Tests\Feature\Banking;

use App\Banking\BankMatches;
use App\Banking\BankStartReading;
use App\Banking\BankStatement;
use App\Banking\BankWords;
use App\Banking\MoneyItem;
use App\Banking\RecordAs;
use App\Banking\ReturnedPayments;
use App\Banking\StatementLine;
use App\Banking\StatementReading;
use App\Ledger\Reversal;
use App\Models\BankStart;
use App\Models\CustomerPayment;
use App\Models\LedgerLine;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\RecordsFromBankLines;
use Tests\TestCase;

/**
 * Statements worked out from the rows (App\Banking\StatementReading): what is
 * outstanding and what straddles where the bank fixture is silent, and that a
 * finished statement's report says the same whatever happens after it.
 */
class StatementReadingTest extends TestCase
{
    use RecordsFromBankLines;
    use RunsOnEngines;

    private BankStart $start;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startDepositBooks();
        $check = $this->moneyLine('2027-04-28', -85000);
        $this->start = $this->giveStart($this->startForm(['outstanding' => [$check->id], 'old_items' => [['date' => '2025-12-22', 'number' => '988', 'amount_minor' => -4000]]]));
    }

    private function upTo(string $end): BankStatement
    {
        return app(StatementReading::class)->upTo($this->start, $end, null);
    }

    /** @param list<MoneyItem> $items @return list<array{string, int}> */
    private function told(array $items): array
    {
        return array_map(static fn (MoneyItem $item): array => [$item->date, $item->amountMinor], $items);
    }

    /** What the bank has is what the books have and what explains the difference, at any moment. */
    private function assertItAddsUp(BankStatement $statement): void
    {
        $this->assertSame($statement->comesTo, $statement->books - $statement->outstandingTotal() + $statement->straddlingTotal() + $statement->unmatchedTotal());
        $this->assertSame($statement->comesTo, $statement->opening + $statement->moneyIn() + $statement->moneyOut());
    }

    public function test_what_is_outstanding_and_what_is_not(): void
    {
        [$check, $old] = [$this->start->items[0], $this->start->items[1]];
        $out = $this->moneyLine('2027-05-04', -300);
        $later = $this->moneyLine('2027-05-06', -400);
        // Posted now with a date before the start: it is open too.
        $this->moneyLine('2027-04-10', -70);
        [$bank] = $this->bankLines([['2027-05-05', -85000]]);
        $this->makeMatch($this->matchForm([$bank], [$check]));

        $statement = $this->upTo('2027-05-05');
        $this->assertSame([['2025-12-22', -4000], ['2027-04-10', -70], ['2027-05-04', -300]], $this->told($statement->outstanding));
        $this->assertSame('Outstanding at the bank start, 988', $statement->outstanding[0]->words());
        $this->assertStringEndsWith(': For the bank start tests', $statement->outstanding[1]->words());
        $this->assertItAddsUp($statement);

        // The day before the bank showed the check, it was outstanding.
        $this->assertSame([['2025-12-22', -4000], ['2027-04-10', -70], ['2027-04-28', -85000], ['2027-05-04', -300]], $this->told($this->upTo('2027-05-04')->outstanding));
        $this->assertCount(4, $this->upTo('2027-05-06')->outstanding);
        $this->assertNotNull($old);
        $this->assertNotNull($out->id + $later->id);
    }

    /** The bank shows it in one statement and the books have it in the next, or the other way about; and both at once. */
    public function test_matches_across_the_end_date(): void
    {
        [$fee, $a, $b, $c] = $this->bankLines([['2027-05-05', -500], ['2027-05-05', -300], ['2027-05-06', -200], ['2027-05-06', 900]]);
        $match = $this->makeMatch($this->matchForm([$fee], [$this->moneyLine('2027-05-07', -500)]));
        $both = $this->makeMatch($this->matchForm([$a, $b], [$this->moneyLine('2027-05-05', -500)]));
        $this->makeMatch($this->matchForm([$c], [$this->moneyLine('2027-05-02', 900)]));
        $statement = $this->upTo('2027-05-05');

        $this->assertSame([[$match->id, -500], [$both->id, 200]], array_map(static fn ($found): array => [$found->matchId, $found->amountMinor], $statement->straddling));
        $this->assertSame([[$a->id, $b->id], ['2027-05-05']], [array_column($statement->straddling[1]->bankLines, 'id'), array_column($statement->straddling[1]->books, 'date')]);
        $this->assertContains(['2027-05-02', 900], $this->told($statement->outstanding), 'the bank shows it after the end date, so by then it was outstanding');
        $this->assertItAddsUp($statement);

        // By the next day the group is whole; the fee is still ahead of the books.
        $this->assertSame([$match->id], array_column($this->upTo('2027-05-06')->straddling, 'matchId'));
        $this->assertSame([], $this->upTo('2027-05-07')->straddling);

        // It is kept with a finished statement, and explains the closing balance.
        $finished = $this->finishStatement('1010', '2027-05-05');
        $this->assertSame([-300, 2], [$finished->straddling_minor, $finished->straddling_count]);
        $this->assertTheBooksHold();
    }

    public function test_a_match_with_as_much_on_each_side_of_the_day_does_not_straddle(): void
    {
        [$one, $two] = $this->bankLines([['2027-05-05', -500], ['2027-05-06', -200]]);
        $this->makeMatch($this->matchForm([$one, $two], [$this->moneyLine('2027-05-05', -500), $this->moneyLine('2027-05-06', -200)]));
        $this->assertSame([], $this->upTo('2027-05-05')->straddling);
        $this->assertSame([0, 0], [$this->finishStatement('1010', '2027-05-05')->straddling_count, $this->upTo('2027-05-06')->straddlingTotal()]);
        $this->assertTheBooksHold();
    }

    /** Section I: a document and its void, neither at the bank, are nothing together. */
    public function test_an_entry_and_its_reversal_are_left_out_together(): void
    {
        $expense = $this->recordExpense($this->expenseForm(['account_id' => $this->accountId('1010'), 'expense_date' => '2027-05-04']), 'expense');
        $this->voidOf($expense, '2027-05-06');
        $line = $this->lineOn($expense->entry_id);

        // On the 5th the void was not there yet: the check was out.
        $this->assertContains($line->id, array_column($this->upTo('2027-05-05')->outstanding, 'ledgerLineId'));
        $this->assertSame([], $this->upTo('2027-05-05')->undone);

        $statement = $this->upTo('2027-05-06');
        $this->assertCount(2, $statement->outstanding, 'the start\'s two items alone');
        $this->assertSame([['2027-05-04', $line->amount_minor], ['2027-05-06', -$line->amount_minor]], $this->told($statement->undone));
        $this->assertItAddsUp($statement);
        $this->assertSame(2, $this->finishStatement('1010', '2027-05-06')->outstanding_count);
        $this->assertTheBooksHold();
    }

    /** Of an entry, its reversal and the reversal of that, one is left: the money is out. */
    public function test_a_reversal_reversed_leaves_the_last(): void
    {
        $line = $this->moneyLine('2027-05-02', -300);
        $undone = app(Reversal::class)->reverse($line->entry_id, '2027-05-03', 'Wrong');
        $this->assertCount(2, $this->upTo('2027-05-04')->outstanding);
        $this->assertCount(2, $this->upTo('2027-05-04')->undone);
        $this->assertNotNull($undone->id);

        // A line the start left open is undone the same.
        $check = LedgerLine::query()->findOrFail($this->start->items[0]->ledger_line_id);
        app(Reversal::class)->reverse($check->entry_id, '2027-05-05', 'Never sent');
        $this->assertSame([['2025-12-22', -4000]], $this->told($this->upTo('2027-05-05')->outstanding));
        $this->finishStatement('1010', '2027-05-05');
        $this->assertTheBooksHold();
    }

    /** One side of it is at the bank, so the other is not nothing. */
    public function test_a_reversal_of_what_the_bank_has_stays_on_the_list(): void
    {
        [$bank] = $this->bankLines([['2027-05-03', -300]]);
        $line = $this->moneyLine('2027-05-02', -300);
        app(Reversal::class)->reverse($line->entry_id, '2027-05-04', 'Wrong');
        $this->makeMatch($this->matchForm([$bank], [$line]));
        $this->assertContains(['2027-05-04', 300], $this->told($this->upTo('2027-05-05')->outstanding));
        $this->assertSame([], $this->upTo('2027-05-05')->undone);
        $this->finishStatement('1010', '2027-05-05');
        $this->assertTheBooksHold();
    }

    /** @return array<string, array{string, int, bool}> the later line's date, and how many are left on the list */
    public static function booksAlone(): array
    {
        return ['both by the end date' => ['2027-05-05', 2, false], 'one after it' => ['2027-05-06', 3, true]];
    }

    /** R13a. */
    #[DataProvider('booksAlone')]
    public function test_lines_in_the_books_alone(string $later, int $left, bool $listed): void
    {
        $first = $this->moneyLine('2027-05-03', -1000);
        $this->makeMatch(['reason' => 'Twice'] + $this->matchForm([], [$first, $this->moneyLine($later, 1000)]));
        $statement = $this->upTo('2027-05-05');
        $this->assertCount($left, $statement->outstanding);
        $this->assertSame($listed, in_array($first->id, array_column($statement->outstanding, 'ledgerLineId'), true));
        $this->assertItAddsUp($statement);
    }

    public function test_a_finished_statements_report_never_changes(): void
    {
        $lines = $this->bankLines([['2027-05-03', 4200], ['2027-05-04', -2500, 'CARD 4111111111111111'], ['2027-05-05', -500], ['2027-05-08', -85000], ['2027-05-08', -4200]]);
        $received = $this->recordFrom($lines[0], RecordAs::CustomerPayment);
        $this->makeMatch($this->matchForm([$lines[2]], [$this->moneyLine('2027-05-06', -500)]));
        $wait = $this->moneyLine('2027-05-04', -999);
        $pair = [$this->moneyLine('2027-05-04', -60), $this->moneyLine('2027-05-05', 60)];
        $statement = $this->finishStatement('1010', '2027-05-05');
        $reading = app(StatementReading::class);
        $before = $reading->report($statement);
        $this->assertNotNull($before);
        $this->assertSame([], $before->recordedSince);
        $csv = $before->csv();

        // Then: the check comes in, one that was out is reversed, two are matched to each other, one is posted late, and the bank returns the payment.
        $this->makeMatch($this->matchForm([$lines[3]], [$this->start->items[0]]));
        app(Reversal::class)->reverse($wait->entry_id, '2027-05-05', 'Never sent');
        $this->makeMatch(['reason' => 'Twice'] + $this->matchForm([], $pair));
        $late = $this->moneyLine('2027-05-02', -77);
        app(ReturnedPayments::class)->record($lines[4], CustomerPayment::query()->findOrFail($received->document_id), 0);

        $after = $reading->report($statement);
        $this->assertNotNull($after);
        $this->assertSame($csv, $after->csv());
        $figures = static fn (BankStatement $of): array => [$of->closing, $of->books, $of->outstandingTotal(), count($of->outstanding), $of->straddlingTotal(), count($of->straddling), $of->bankLineCount];
        $this->assertSame($figures($before), $figures($after));
        $this->assertSame([$statement->closing_minor, $statement->book_minor, $statement->outstanding_minor, $statement->outstanding_count, $statement->straddling_minor, $statement->straddling_count, $statement->bank_line_count], $figures($after));
        $this->assertTrue($after->addsUp());

        // What came later with a date in it is listed apart, and is not in the file.
        $this->assertSame([['2027-05-05', 999], ['2027-05-02', -77]], $this->told($after->recordedSince));
        $this->assertSame($late->id, $after->recordedSince[1]->ledgerLineId);
        $this->assertTheBooksHold();

        // The next statement starts from it, and takes the late ones in.
        $next = $this->finishStatement('1010', '2027-05-09');
        $report = $reading->report($next);
        $this->assertSame([$statement->closing_minor, '2027-05-05', 2], [$report?->opening, $report?->previousEnd, count($report->lines ?? [])]);
        $this->assertSame($csv, $reading->report($statement)?->csv());
        $this->assertTheBooksHold();

        // Undone, there is no report: its matches may go.
        $this->undoStatement($next);
        $this->undoStatement($statement);
        $this->assertNull($reading->report($statement));
    }

    public function test_the_lines_with_what_they_are_and_the_balance_after_each(): void
    {
        [$b, $a, $c] = $this->bankLines([['2027-05-05', -500, 'LATER'], ['2027-05-03', 700, 'FIRST'], ['2027-05-05', -100, 'LAST']]);
        $match = $this->makeMatch($this->matchForm([$a], [$this->moneyLine('2027-05-03', 700)]));
        $opening = $this->start->bank_minor;
        $statement = $this->upTo('2027-05-06');

        $this->assertSame([[$a->id, $opening + 700, $match->id, 1], [$b->id, $opening + 200, null, 0], [$c->id, $opening + 100, null, 0]], array_map(
            static fn (StatementLine $line): array => [$line->bankLineId, $line->balance, $line->matchId, count($line->books)], $statement->lines));
        $this->assertSame([null, '2027-04-30', $opening, 700, -600, $opening + 100], [$statement->previousEnd, $statement->openingDate(), $statement->opening, $statement->moneyIn(), $statement->moneyOut(), $statement->comesTo]);
        $this->assertSame([['date' => '2027-05-03', 'balance' => $opening + 700, 'bank' => null, 'apart' => null], ['date' => '2027-05-05', 'balance' => $opening + 100, 'bank' => null, 'apart' => null]], $statement->days());
        $this->assertStringContainsString('Not matched yet', $statement->csv());
    }

    /** A file's own balance is offered beside the boxes, and compared with the lines on its day. */
    public function test_the_balance_a_file_gives(): void
    {
        $reading = app(StatementReading::class);
        $this->assertNull($reading->offered($this->start));
        $opening = $this->start->bank_minor;
        $this->bankLines([['2027-05-03', 700]]);
        // The rows as an import of a file that carries a balance writes them.
        $import = static fn (string $date, int $minor): int => DB::table('bank_imports')->insertGetId([
            'bank_balance_minor' => $minor, 'bank_balance_date' => $date, 'file_name' => "{$date}.ofx", 'request_key' => bin2hex(random_bytes(16)),
        ] + array_diff_key((array) DB::table('bank_imports')->orderBy('id')->first(), ['id' => true]));
        $import('2027-05-04', $opening + 650);
        $newest = $import('2027-05-06', $opening + 700);

        $this->assertSame(['date' => '2027-05-06', 'minor' => $opening + 700, 'file' => '2027-05-06.ofx'], $reading->offered($this->start));
        $this->assertSame([['2027-05-03', null, null], ['2027-05-04', $opening + 650, 50], ['2027-05-06', $opening + 700, 0]], array_map(static fn (array $day): array => [$day['date'], $day['bank'], $day['apart']], $this->upTo('2027-05-07')->days()));

        DB::table('bank_import_removals')->insert(['bank_import_id' => $newest, 'reason' => 'x', 'removed_at' => now(), 'removed_by' => 1]);
        $this->assertSame('2027-05-04', $reading->offered($this->start)['date'] ?? null);
        $this->finishStatement('1010', '2027-05-04');
        $this->assertNull($reading->offered($this->start), 'no next statement ends on that day');
    }

    public function test_which_statements_there_are_and_how_far_each_account_is(): void
    {
        $reading = app(StatementReading::class);
        $this->giveStart($this->startForm([], '2010'), 'card');
        $told = static fn (): array => array_map(static fn (array $one): array => [$one['account']->code, $one['started'], $one['reconciled_through']], $reading->accounts());
        $this->assertSame([['1010', '2027-04-30', null], ['2010', '2027-04-30', null]], $told());

        $one = $this->finishStatement('1010', '2027-05-03');
        $two = $this->finishStatement('1010', '2027-05-06');
        $this->assertSame([['1010', '2027-04-30', '2027-05-06'], ['2010', '2027-04-30', null]], $told());
        $this->undoStatement($two);
        $this->assertSame('2027-05-03', $told()[0][2]);
        $this->assertSame([[$two->id, false], [$one->id, true]], array_map(static fn ($statement): array => [$statement->id, $statement->undo === null], $reading->all($one->account_id)));
        $this->assertSame([$one->id, null], [$reading->latest($one->account_id)?->id, $reading->latest($this->accountId('2010'))]);
    }

    public function test_the_csv_file(): void
    {
        [$bank, $fee] = $this->bankLines([['2027-05-03', -85000, 'CHECK 1204 CARD 4111111111111111', '1204'], ['2027-05-05', -500, 'FEE']]);
        $this->makeMatch($this->matchForm([$bank], [$this->start->items[0]]));
        $late = $this->makeMatch($this->matchForm([$fee], [$this->moneyLine('2027-05-06', -500)]));
        $statement = $this->finishStatement('1010', '2027-05-05');
        $number = $this->start->items[0]->ledgerLine?->entry->number;
        $feeNumber = $late->lines->last()?->ledgerLine?->entry->number;
        $money = static fn (int $minor): string => number_format($minor / 100, 2, '.', '');

        $rows = array_map(static fn (string $line): array => str_getcsv($line, ',', '"', ''), explode("\n", trim(str_replace("\r", '', app(StatementReading::class)->report($statement)?->csv() ?? ''))));
        $rows[0][0] = ltrim($rows[0][0], "\u{FEFF}");
        $this->assertSame([
            ['Part', 'Date', 'The bank\'s line', 'Check number', 'In the books', 'Amount', 'Balance'],
            ['The books\' balance', '2027-05-05', '', '', '', $money($statement->book_minor), ''],
            ['Add back what is outstanding', '2027-05-05', '', '', '', '40.00', ''],
            ['On the other side of the end date', '2027-05-05', '', '', '', '-5.00', ''],
            ['The statement\'s closing balance', '2027-05-05', '', '', '', $money($statement->closing_minor), ''],
            ['Outstanding', '2025-12-22', '', '', 'Outstanding at the bank start, 988', '-40.00', ''],
            ['Other side of the end date', '2027-05-05', 'FEE', '', '', '-5.00', ''],
            ['Other side of the end date', '2027-05-06', '', '', "{$feeNumber}: For the bank start tests", '-5.00', ''],
            ['Bank line', '2027-04-30', 'The bank\'s balance where this statement begins', '', '', '', $money($this->start->bank_minor)],
            ['Bank line', '2027-05-03', "CHECK 1204 CARD \u{2026}1111", '1204', "{$number}: For the bank start tests", '-850.00', $money($this->start->bank_minor - 85000)],
            ['Bank line', '2027-05-05', 'FEE', '', "{$feeNumber}: For the bank start tests", '-5.00', $money($statement->closing_minor)],
        ], $rows);
    }

    public function test_long_numbers_show_their_last_four(): void
    {
        foreach ([
            'CARD 4111111111111111 X' => "CARD \u{2026}1111 X", 'ACCT 123456789012' => "ACCT \u{2026}9012", '1234567890123456789' => "\u{2026}6789", '4111 1111 1111 1234' => "\u{2026}1234", '4111-1111-1111-1234' => "\u{2026}1234",
            'REF 12345678901' => 'REF 12345678901', '12345678901234567890' => '12345678901234567890', 'CHECK 1204' => 'CHECK 1204',
        ] as $words => $shown) {
            $this->assertSame($shown, BankWords::shown((string) $words));
        }
    }

    /** What the page of a statement being worked on asks for, on an account whose start is standing. */
    public function test_a_match_taken_off_puts_the_line_back(): void
    {
        [$bank] = $this->bankLines([['2027-05-03', -300]]);
        $match = $this->makeMatch($this->matchForm([$bank], [$this->moneyLine('2027-05-03', -300)]));
        $this->assertSame([], $this->upTo('2027-05-05')->unmatched());
        app(BankMatches::class)->takeOff($match);
        $statement = $this->upTo('2027-05-05');
        $this->assertSame([[$bank->id], 3], [array_column($statement->unmatched(), 'bankLineId'), count($statement->outstanding)]);
        $this->assertItAddsUp($statement);
        $this->assertSame($this->start->id, app(BankStartReading::class)->standing($this->start->account_id)?->id);
    }
}
