<?php

namespace Tests\Feature\Banking;

use App\Banking\BankImports;
use App\Banking\BankMatches;
use App\Banking\BankStarts;
use App\Banking\BankStatement;
use App\Banking\ImportTicks;
use App\Banking\Reconciliations;
use App\Ledger\Lock;
use App\Ledger\Refusal;
use App\Ledger\Reversal;
use App\Models\BankLine;
use App\Models\HistoryEntry;
use App\Models\LedgerEntry;
use App\Models\Reconciliation;
use App\Models\ReconciliationUndo;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\MatchesBankLines;
use Tests\TestCase;

/**
 * Finishing a bank's statement and undoing it (App\Banking\Reconciliations):
 * the two conditions, every refusal, each of which changes nothing, what a
 * finished statement holds and what is free once it is undone, and the same
 * form twice. The books are those of RecordsExpenses on May 10, 2027, with
 * checking started on April 30 with one check outstanding.
 */
class ReconciliationsTest extends TestCase
{
    use MatchesBankLines;
    use RunsOnEngines;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startExpenseBooks();
        $check = $this->moneyLine('2027-04-28', -85000);
        $this->giveStart($this->startForm(['outstanding' => [$check->id]]));
    }

    private function service(): Reconciliations
    {
        return app(Reconciliations::class);
    }

    /** @param array<string, mixed> $form */
    private function finish(array $form, string $key = 'form'): Reconciliation
    {
        return $this->service()->finish($form, md5($key));
    }

    /**
     * The form is refused for these reasons, changes nothing, and the preview says the same.
     *
     * @param  list<string>  $reasons
     * @param  array<string, mixed>  $form
     */
    private function assertNotFinished(array $reasons, array $form, string $says = ''): ?BankStatement
    {
        $this->assertChangesNothing($reasons, fn () => $this->finish($form, 'refused'), $says);
        $before = $this->digestOfTheBank();
        $preview = $this->service()->preview($form);
        $this->assertSame($reasons, array_map(static fn (Refusal $refusal): string => $refusal->reason, $preview['refusals']));
        $this->assertSame($before, $this->digestOfTheBank(), 'a preview writes nothing');

        return $preview['statement'];
    }

    private function assertTheCheckPasses(): string
    {
        [$exit, $output] = $this->artisanRun('anvil:ledger:check');
        $this->assertSame(0, $exit, $output);

        return $output;
    }

    public function test_the_first_statement_after_the_start_and_the_next(): void
    {
        [$one, $two, $three] = $this->bankLines([['2027-05-03', -2500], ['2027-05-04', 9000], ['2027-05-07', -1200]]);
        $this->explained($one, $two);
        $entries = LedgerEntry::query()->count();
        $opening = $this->bankOn('1010', '2027-04-30');

        $first = $this->finish($this->statementForm('2027-05-05'), 'first');
        $this->assertSame([
            'account_id' => $this->accountId('1010'), 'end_date' => '2027-05-05', 'closing_minor' => $opening + 6500, 'book_minor' => $opening - 85000 + 6500, 'outstanding_minor' => -85000, 'straddling_minor' => 0,
            'bank_line_count' => 2, 'outstanding_count' => 1, 'straddling_count' => 0, 'last_entry_id' => (int) DB::table('ledger_entries')->max('id'), 'last_match_id' => (int) DB::table('bank_matches')->max('id'),
            'request_key' => md5('first'), 'finished_by' => auth()->id(),
        ], array_diff_key($first->refresh()->getAttributes(), ['id' => 1, 'finished_at' => 1]));
        $this->assertSame($entries, LedgerEntry::query()->count(), 'finishing posts nothing');
        $line = HistoryEntry::query()->orderByDesc('id')->firstOrFail();
        $this->assertSame(['reconciliation.finished', 'reconciliation', $first->id], [$line->action, $line->subject_type, $line->subject_id]);
        $this->assertSame([$first->closing_minor, 1, '2027-05-05'], [$line->new_values['closing_minor'], $line->new_values['outstanding_count'], $line->new_values['end_date']]);

        // The next begins where this one ended, counts from the start all the same (R3), and says the old check is still out.
        $this->explained($three);
        $second = $this->finish($this->statementForm('2027-05-09'), 'second');
        $this->assertSame([$first->id + 1, 3, $first->closing_minor - 1200, -85000], [$second->id, $second->bank_line_count, $second->closing_minor, $second->outstanding_minor]);
        $this->assertStringContainsString('PASS: 2 finished statements checked; the bank\'s lines come to each closing balance, all are matched, and the books say the same as when it was finished.', $this->assertTheCheckPasses());
    }

    public function test_a_month_with_no_line_of_the_banks_can_be_finished(): void
    {
        $statement = $this->finish($this->statementForm('2027-05-10'));
        $this->assertSame([0, -85000], [$statement->bank_line_count, $statement->outstanding_minor]);
        $this->assertTheCheckPasses();
    }

    public function test_a_difference_is_never_taken(): void
    {
        [$line, $later] = $this->bankLines([['2027-05-03', -2500], ['2027-05-08', -700]]);
        $form = $this->statementForm('2027-05-05');
        $right = $form['closing_minor'];

        $statement = $this->assertNotFinished(['bank_line_unmatched'], $form, 'One of the bank\'s lines up to May 5, 2027 is not matched yet. Match it first, or record what it is.');
        $this->assertSame([[$line->id], -2500, 0, false], [array_column($statement?->unmatched() ?? [], 'bankLineId'), $statement?->unmatchedTotal(), $statement?->difference(), $statement?->canBeFinished()]);
        $this->assertNotFinished(['bank_line_unmatched', 'closing_balance_differs'], ['closing_minor' => $right + 1] + $form);
        $this->assertNotFinished(['bank_line_unmatched'], $this->statementForm('2027-05-09'), "2 of the bank's lines up to May 9, 2027 are not matched yet. Match them first, or record what they are.");

        $this->explained($line);
        $this->assertNotFinished(['closing_balance_differs'], ['closing_minor' => $right + 1] + $form, 'a difference of $0.01.');
        $this->assertNotFinished(['closing_balance_differs'], ['closing_minor' => $right - 250000] + $form, 'a difference of $2,500.00.');

        // The end date itself counts, and the day after does not.
        $this->assertNotFinished(['closing_balance_differs'], ['end_date' => '2027-05-02'] + $form, 'a difference of $25.00.');
        $this->assertSame($right, $this->finish(['end_date' => '2027-05-03'] + $form)->closing_minor);
        $this->assertNotFinished(['bank_line_unmatched'], $this->statementForm('2027-05-08'));
        $this->assertNotNull($later);
    }

    public function test_a_cards_balance_is_said_as_what_is_owed(): void
    {
        $this->moneyLine('2027-04-20', -12500, '2010');
        $this->giveStart($this->startForm([], '2010'), 'card');
        $form = $this->statementForm('2027-05-05', code: '2010');
        $owed = $form['closing_minor'];
        $this->assertLessThan(0, $owed);
        $say = static fn (int $minor): string => '$'.number_format(-$minor / 100, 2).' owed';
        $this->assertNotFinished(['closing_balance_differs'], ['closing_minor' => $owed - 100] + $form, "The bank's lines come to {$say($owed)}, and the closing balance given is {$say($owed - 100)}: a difference of $1.00.");
        $this->assertSame($owed, $this->finish($form)->closing_minor);
    }

    public function test_what_cannot_be_used_is_refused(): void
    {
        $form = $this->statementForm('2027-05-05');

        $this->assertNotFinished(['account_not_money'], ['account_id' => $this->accountId('6030')] + $form);
        $this->assertNotFinished(['account_not_money'], ['account_id' => 999999] + $form);
        $this->assertNotFinished(['account_not_money'], []);
        $this->assertNotFinished(['no_bank_start'], ['account_id' => $this->accountId('1020')] + $form, 'has no bank start yet');

        foreach ([null, '', '2027-02-30', '05/05/2027', ['x']] as $date) {
            $this->assertNull($this->assertNotFinished(['date_invalid'], ['end_date' => $date] + $form));
        }

        foreach ([null, '12.50', 'x', ['1']] as $amount) {
            // What stands is told all the same, with no closing balance to compare.
            $statement = $this->assertNotFinished(['amount_invalid'], ['closing_minor' => $amount] + $form);
            $this->assertSame([null, null, false], [$statement?->closing, $statement?->difference(), $statement?->canBeFinished()]);
        }

        $this->assertNotFinished(['amount_too_large'], ['closing_minor' => 99999999999999 + 1] + $form);
        $this->assertNotFinished(['date_invalid', 'amount_invalid'], ['end_date' => null, 'closing_minor' => null] + $form);
        $this->assertNotFinished(['statement_not_ended'], $this->statementForm('2027-05-11'), 'The end date is after today.');

        $this->expectException(InvalidArgumentException::class);
        $this->service()->finish($form, 'not a key');
    }

    /** R2: each ends after the one before it, and the first after the bank start. */
    public function test_statements_go_forward(): void
    {
        foreach (['2027-04-29', '2027-04-30'] as $early) {
            $this->assertNotFinished(['end_date_not_later'], $this->statementForm($early), 'The bank start of 1010 Checking is on April 30, 2027. Its first statement ends after that.');
        }

        $first = $this->finish($this->statementForm('2027-05-05'), 'first');

        foreach (['2027-04-30', '2027-05-04', '2027-05-05'] as $early) {
            $this->assertNotFinished(['end_date_not_later'], $this->statementForm($early), '1010 Checking is reconciled through May 5, 2027 already.');
        }

        // Undone, the day is open again; and another account has its own.
        $this->giveStart($this->startForm([], '1020'), 'savings');
        $this->finish($this->statementForm('2027-05-02', code: '1020'), 'savings');
        $this->undoStatement($first);
        $this->assertNotNull($this->finish($this->statementForm('2027-05-02'), 'earlier')->id);
        $this->assertTheCheckPasses();
    }

    public function test_the_same_form_twice_is_one_statement(): void
    {
        $form = $this->statementForm('2027-05-05');
        $first = $this->finish($form);
        $before = $this->digestOfTheBank();
        $this->assertSame([$first->id, false], [$this->finish($form)->id, $this->finish($form)->wasRecentlyCreated]);
        // Another form is another statement, and this day is finished.
        $this->assertChangesNothing(['end_date_not_later'], fn () => $this->finish($form, 'another'));
        $this->assertSame($before, $this->digestOfTheBank());

        // Undone since, the first form still answers with what it finished, and does not finish it again.
        $this->undoStatement($first);
        $this->assertNotNull($this->finish($form)->undo);
        $this->assertSame(1, Reconciliation::query()->count());
    }

    public function test_it_works_in_closed_books(): void
    {
        [$line] = $this->bankLines([['2027-05-03', -2500]]);
        $this->explained($line);
        $this->travelTo('2027-06-05 12:00:00');
        app(Lock::class)->close('2027-05-31');
        $statement = $this->finish($this->statementForm('2027-05-31'));
        $this->assertNotNull($this->undoStatement($statement)->id);
        $this->assertTheCheckPasses();
    }

    public function test_what_a_finished_statement_holds_and_what_is_free_once_it_is_undone(): void
    {
        $lines = $this->bankLines([['2027-05-03', -2500], ['2027-05-05', 9000]]);
        [$one] = $lines;
        $money = $this->moneyLine('2027-05-02', -2500);
        $match = $this->makeMatch($this->matchForm([$one], [$money]));
        $statement = $this->finishStatement('1010', '2027-05-05');
        $says = 'reconciled through May 5, 2027';

        $matches = app(BankMatches::class);
        $reverse = fn () => app(Reversal::class)->reverse($money->entry_id, '2027-05-10', 'Wrong');
        $type = fn () => app(BankImports::class)->type($this->accountId('1010'), [['date' => '2027-05-04', 'description' => 'LATE', 'amount_minor' => -100]], new ImportTicks, md5('late'));
        $this->assertChangesNothing(['match_reconciled'], fn () => $matches->takeOff($match), $says);
        $this->assertChangesNothing(['entry_reconciled'], $reverse, $says);
        $this->assertChangesNothing(['import_reconciled'], fn () => app(BankImports::class)->takeOff($one->bank_import_id, 'Wrong'), $says);
        $this->assertChangesNothing(['bank_start_has_match', 'bank_start_reconciled'], fn () => app(BankStarts::class)->takeOff($this->startOf('1010')));
        $this->assertChangesNothing(['date_in_reconciled_statement'], $type, $says);

        // Its matches stay when it is undone, and are only unlocked.
        $undo = $this->undoStatement($statement, ' A wrong check ');
        $this->assertSame(['A wrong check', auth()->id()], [$undo->reason, $undo->undone_by]);
        $line = HistoryEntry::query()->orderByDesc('id')->firstOrFail();
        $this->assertSame(['reconciliation.undone', 'reconciliation', $statement->id], [$line->action, $line->subject_type, $line->subject_id]);
        $this->assertEquals(['account_id' => $statement->account_id, 'end_date' => '2027-05-05', 'reason' => 'A wrong check'], $line->new_values);
        $this->assertSame(0, DB::table('bank_match_removals')->count());
        $this->assertChangesNothing(['entry_matched'], $reverse);
        $this->assertTheCheckPasses();

        $matches->takeOff($match);
        $this->assertNotNull($reverse()->id);
        $this->assertNotNull($type()->import);

        // Put right, it is finished again, as a new statement of the same days.
        $again = $this->finishStatement('1010', '2027-05-05');
        $this->assertSame([$statement->id + 1, 3], [$again->id, $again->bank_line_count]);
        $this->assertTheCheckPasses();
    }

    /** The refusal names the statement the match is on, not the account's last, so the owner knows how far back to undo. */
    public function test_the_statement_named_is_the_one_it_is_on(): void
    {
        [$one, $two] = $this->bankLines([['2027-05-03', -2500], ['2027-05-06', 9000]]);
        $first = $this->moneyLine('2027-05-02', -2500);
        $match = $this->makeMatch($this->matchForm([$one], [$first]));
        $group = $this->makeMatch(['reason' => 'Twice'] + $this->matchForm([], [$this->moneyLine('2027-05-02', -10), $this->moneyLine('2027-05-02', 10)]));
        $this->finishStatement('1010', '2027-05-04');
        $this->finishStatement('1010', '2027-05-08');

        foreach ([$match, $group] as $held) {
            $this->assertChangesNothing(['match_reconciled'], fn () => app(BankMatches::class)->takeOff($held), 'on the statement reconciled through May 4, 2027.');
        }

        $this->assertChangesNothing(['entry_reconciled'], fn () => app(Reversal::class)->reverse($first->entry_id, '2027-05-10', 'Wrong'), 'through May 4, 2027.');
        $this->assertChangesNothing(['import_reconciled'], fn () => app(BankImports::class)->takeOff($one->bank_import_id, 'Wrong'), 'through May 4, 2027.');
        $this->assertChangesNothing(['match_reconciled'], fn () => app(BankMatches::class)->takeOff((int) DB::table('bank_match_lines')->where('bank_line_id', $two->id)->value('bank_match_id')), 'through May 8, 2027.');
    }

    public function test_only_the_latest_is_undone_and_with_a_reason(): void
    {
        $first = $this->finishStatement('1010', '2027-05-03');
        $second = $this->finishStatement('1010', '2027-05-06');

        $this->assertChangesNothing(['not_the_latest_statement'], fn () => $this->undoStatement($first), 'A later statement of this account is finished, to May 6, 2027. Undo that one first');
        $this->assertChangesNothing(['not_the_latest_statement', 'reason_required'], fn () => $this->undoStatement($first, null));
        $this->assertChangesNothing(['reason_required'], fn () => $this->undoStatement($second, " \n "));
        $this->assertChangesNothing(['too_long'], fn () => $this->undoStatement($second, str_repeat('x', 201)));

        // The page asks the same without recording anything; with no reason given yet, only what stands in the way is said.
        $service = app(Reconciliations::class);
        $this->assertSame(['not_the_latest_statement'], array_column($service->undoRefusalsOn($first), 'reason'));
        $this->assertSame(['not_the_latest_statement', 'reason_required'], array_column($service->undoRefusalsOn($first, ''), 'reason'));
        $this->assertSame([], $service->undoRefusalsOn($second));
        $this->assertSame(['too_long'], array_column($service->undoRefusalsOn($second, str_repeat('x', 201)), 'reason'));

        $undo = $this->undoStatement($second, str_repeat('é', 200));
        $this->assertSame([], $service->undoRefusalsOn($second, ''), 'undone already: the undo is the answer');
        $before = $this->digestOfTheBank();
        $this->assertSame($undo->id, $this->undoStatement($second, null)->id, 'undone once: the first undo is the answer (R11)');
        $this->assertSame($before, $this->digestOfTheBank());

        // Another account's later one is nothing to it.
        $this->giveStart($this->startForm([], '1020'), 'savings');
        $this->finishStatement('1020', '2027-05-09');
        $this->assertNotNull($this->undoStatement($first)->id);
        $this->assertSame(2, ReconciliationUndo::query()->count());
        $this->assertTheCheckPasses();
    }

    public function test_lines_of_an_import_taken_off_do_not_count(): void
    {
        [$wrong] = $this->bankLines([['2027-05-03', -2500]]);
        app(BankImports::class)->takeOff($wrong->bank_import_id, 'Another account');
        $this->assertSame(0, $this->finish($this->statementForm('2027-05-05'))->bank_line_count);
        $this->assertSame(1, BankLine::query()->count());
        $this->assertTheCheckPasses();
    }

    private function startOf(string $code): int
    {
        return (int) DB::table('bank_starts')->where('account_id', $this->accountId($code))->max('id');
    }
}
