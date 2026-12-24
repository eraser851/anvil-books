<?php

namespace Tests\Feature\Banking;

use App\Banking\BankMatches;
use App\Banking\Reconciliations;
use App\Banking\RecordAs;
use App\Banking\StatementReading;
use App\Ledger\Reversal;
use App\Models\BankMatch;
use App\Models\Expense;
use App\Models\Reconciliation;
use App\Models\ReconciliationUndo;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\RecordsFromBankLines;
use Tests\Support\StartsASecondWriter;
use Tests\TestCase;

/**
 * A statement finished or undone while somebody else writes. No key of the
 * database keeps two statements of the same days apart, or a match on a
 * finished one, so the ledger's lock is all that does.
 *
 * On MySQL and MariaDB (skipped on SQLite, which lets one writer in at a time)
 * the second is a process of its own (Tests\Support\StartsASecondWriter) that
 * waits for the first's open transaction and goes on when it commits. On every
 * engine, the same two writes one after the other end the same way.
 */
class ReconciliationsTwoProcessTest extends TestCase
{
    use RecordsFromBankLines;
    use RunsOnEngines;
    use StartsASecondWriter;

    private BankMatch $match;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startExpenseBooks();
        $this->giveStart($this->startForm());
        [$bank] = $this->bankLines([['2027-05-04', -750]]);
        $this->match = $this->makeMatch($this->matchForm([$bank], [$this->moneyLine('2027-05-04', -750)]));
    }

    protected function tearDown(): void
    {
        while (DB::transactionLevel() > 0) {
            DB::rollBack();
        }

        parent::tearDown();
    }

    private function finish(string $end, string $key): Reconciliation
    {
        return app(Reconciliations::class)->finish($this->statementForm($end), md5($key));
    }

    /** @return array<string, mixed> */
    private function finishing(string $end, string $key): array
    {
        return ['do' => 'finish_statement', 'fields' => $this->statementForm($end), 'key' => md5($key)];
    }

    /**
     * The first goes through, and the second, having waited for it, is refused.
     *
     * @param  Closure(): mixed  $first
     * @param  array<string, mixed>  $order  the second, for another process
     * @param  Closure(): mixed  $second  the same, here
     * @param  list<string>  $reasons
     */
    private function assertTheSecondIsRefused(Closure $first, array $order, Closure $second, array $reasons): void
    {
        if ($this->onMysqlFamily()) {
            DB::beginTransaction();
            $first();
            $this->assertTheSecondWriterWasRefused($reasons, $this->answerAfterCommitting($order), (string) $order['do']);
        } else {
            $first();
        }

        $this->assertChangesNothing($reasons, $second);
        $this->assertTheBooksHold();
    }

    /**
     * The first goes through, and the second, which waited for the ledger with its own locks held, goes through after it.
     *
     * @param  Closure(): mixed  $first
     * @param  array<string, mixed>  $order  the second, for another process
     * @param  Closure(): Model  $second  the same, here
     * @return int the id of what the second made
     */
    private function theSecondGoesThrough(Closure $first, array $order, Closure $second): int
    {
        if (! $this->onMysqlFamily()) {
            $first();

            return (int) $second()->getKey();
        }

        [, $answer] = $this->answerAtTheLedger($order, $first, (string) $order['do']);

        return (int) $this->assertTheSecondWriterWentThrough($answer, (string) $order['do'])['id'];
    }

    public function test_two_people_finishing_one_statement(): void
    {
        $this->assertTheSecondIsRefused(fn () => $this->finish('2027-05-05', 'first'), $this->finishing('2027-05-05', 'second'), fn () => $this->finish('2027-05-05', 'second'), ['end_date_not_later']);
        $this->assertSame(md5('first'), Reconciliation::query()->sole()->request_key);
    }

    public function test_the_same_form_from_a_second_process_answers_with_the_first(): void
    {
        $this->requireMysqlFamily();
        $order = $this->finishing('2027-05-05', 'form');

        DB::beginTransaction();
        $first = $this->finish('2027-05-05', 'form');
        $answer = $this->assertTheSecondWriterWentThrough($this->answerAfterCommitting($order), 'the same form');
        $this->assertSame([$first->id, false, 1], [$answer['id'], $answer['created'], Reconciliation::query()->count()]);
        $this->assertTheBooksHold();
    }

    public function test_a_match_taken_off_as_the_statement_is_finished(): void
    {
        $this->assertTheSecondIsRefused(
            fn () => $this->finish('2027-05-05', 'first'),
            ['do' => 'take_off_match', 'match' => $this->match->id, 'reason' => null],
            fn () => app(BankMatches::class)->takeOff($this->match),
            ['match_reconciled'],
        );
    }

    public function test_a_statement_finished_as_a_match_is_taken_off(): void
    {
        $this->assertTheSecondIsRefused(fn () => app(BankMatches::class)->takeOff($this->match), $this->finishing('2027-05-05', 'second'), fn () => $this->finish('2027-05-05', 'second'), ['bank_line_unmatched']);
        $this->assertSame(0, Reconciliation::query()->count());
    }

    public function test_an_entry_reversed_as_the_statement_is_finished(): void
    {
        $entry = (int) DB::table('ledger_entries')->max('id');
        $this->assertTheSecondIsRefused(
            fn () => $this->finish('2027-05-05', 'first'),
            ['do' => 'reverse', 'entry' => $entry, 'date' => '2027-05-10', 'memo' => 'Wrong'],
            fn () => app(Reversal::class)->reverse($entry, '2027-05-10', 'Wrong'),
            ['entry_reconciled'],
        );
    }

    /** A void of what is not matched goes through on either side of the statement, and the statement is of the books as they were at its turn. */
    public function test_a_document_voided_as_the_statement_is_finished(): void
    {
        $expense = $this->recordExpense($this->expenseForm(['account_id' => $this->accountId('1010'), 'expense_date' => '2027-05-03']), 'out');
        $this->requireMysqlFamily();

        DB::beginTransaction();
        $statement = $this->finish('2027-05-05', 'first');
        $this->assertTheSecondWriterWentThrough($this->answerAfterCommitting(['do' => 'void_expense', 'expense' => $expense->id, 'date' => '2027-05-04', 'reason' => 'Entered twice', 'key' => md5('void')]), 'the void');
        $this->assertSame([1, $expense->entry_id], [$statement->outstanding_count, $statement->last_entry_id]);
        $this->assertTheBooksHold();

        $this->undoStatement($statement);
        $other = $this->recordExpense($this->expenseForm(['account_id' => $this->accountId('1010'), 'expense_date' => '2027-05-03']), 'other');
        DB::beginTransaction();
        $this->voidOf($other, '2027-05-04');
        $last = (int) DB::table('ledger_entries')->max('id');
        $answer = $this->assertTheSecondWriterWentThrough($this->answerAfterCommitting($this->finishing('2027-05-05', 'second')), 'the statement');
        $row = Reconciliation::query()->findOrFail($answer['id']);
        $this->assertSame([0, $last], [$row->outstanding_count, $row->last_entry_id]);
        $this->assertTheBooksHold();
    }

    public function test_a_statement_undone_as_the_next_is_finished(): void
    {
        $first = $this->finish('2027-05-05', 'first');
        $this->assertTheSecondIsRefused(
            fn () => $this->finish('2027-05-08', 'next'),
            ['do' => 'undo_statement', 'statement' => $first->id, 'reason' => 'Wrong'],
            fn () => $this->undoStatement($first),
            ['not_the_latest_statement'],
        );
    }

    public function test_the_next_finished_as_a_statement_is_undone(): void
    {
        $this->requireMysqlFamily();
        $first = $this->finish('2027-05-05', 'first');

        DB::beginTransaction();
        $undo = $this->undoStatement($first);
        $answer = $this->assertTheSecondWriterWentThrough($this->answerAfterCommitting($this->finishing('2027-05-04', 'again')), 'days that were finished until now');
        $this->assertSame([$first->id + 1, true], [$answer['id'], $answer['created']]);
        $this->assertTheBooksHold();

        // Undone by two people at once, it is undone once.
        $second = Reconciliation::query()->findOrFail($answer['id']);
        DB::beginTransaction();
        $undone = $this->undoStatement($second);
        $answer = $this->assertTheSecondWriterWentThrough($this->answerAfterCommitting(['do' => 'undo_statement', 'statement' => $second->id, 'reason' => 'Another']), 'the same undo');
        $this->assertSame([$undone->id, false, 2], [$answer['id'], $answer['created'], ReconciliationUndo::query()->count()]);
        $this->assertNotNull($undo->id);
        $this->assertTheBooksHold();
    }

    /** The last line of the month is recorded, and the statement, which waited, is of the books with it in. */
    public function test_a_statement_finished_as_its_last_line_is_recorded(): void
    {
        [$line] = $this->bankLines([['2027-05-05', -4200]]);
        $fields = $this->fieldsOf(RecordAs::Expense, -4200);
        $id = $this->theSecondGoesThrough(fn () => $this->recordFrom($line, RecordAs::Expense, $fields), $this->finishing('2027-05-05', 'second'), fn () => $this->finish('2027-05-05', 'second'));
        $statement = Reconciliation::query()->findOrFail($id);
        $this->assertSame([2, 0, (int) DB::table('ledger_entries')->max('id')], [$statement->bank_line_count, $statement->outstanding_count, $statement->last_entry_id]);
        $this->assertTheBooksHold();
    }

    /** Recorded from a line after the statement and dated inside it: posted once it was finished, so it changes no figure of it. */
    public function test_a_line_recorded_into_a_statement_as_it_is_finished(): void
    {
        [$line] = $this->bankLines([['2027-05-06', -4200]]);
        $fields = ['expense_date' => '2027-05-04'] + $this->fieldsOf(RecordAs::Expense, -4200);
        $report = '';
        $first = function () use (&$report): void {
            $report = (string) app(StatementReading::class)->report($this->finish('2027-05-05', 'first'))?->csv();
        };
        $this->theSecondGoesThrough($first, ['do' => 'record_from_line', 'line' => $line->id, 'kind' => 'expense', 'fields' => $fields, 'attempt' => 0], fn () => $this->recordFrom($line, RecordAs::Expense, $fields));
        $statement = Reconciliation::query()->sole();
        $expense = Expense::query()->sole();
        $this->assertSame([1, 0], [$statement->bank_line_count, $statement->outstanding_count]);
        $this->assertLessThan($expense->entry_id, $statement->last_entry_id);
        $this->assertNotSame('', $report);
        $this->assertSame($report, app(StatementReading::class)->report($statement)?->csv());
        $this->assertTheBooksHold();
    }

    /** What was voided meanwhile is still a line in the books, so the match goes through; the void's own line is left to explain. */
    public function test_an_expense_matched_as_it_is_voided(): void
    {
        [$line] = $this->bankLines([['2027-05-06', -4200]]);
        $expense = $this->recordExpense($this->expenseForm(['expense_date' => '2027-05-05', 'account_id' => $this->accountId('1010'), 'amount_minor' => 4200, 'method' => 'other']), 'expense');
        $form = $this->matchForm([$line], [$this->lineOn($expense->entry_id)]);
        $this->theSecondGoesThrough(fn () => $this->voidOf($expense), ['do' => 'match_bank_lines', 'fields' => $form, 'key' => md5('second')], fn () => $this->makeMatch($form, 'second'));
        $this->assertSame([2, 1], [BankMatch::query()->count(), DB::table('voids')->count()]);
        $this->assertTheBooksHold();
    }
}
