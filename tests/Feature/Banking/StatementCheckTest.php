<?php

namespace Tests\Feature\Banking;

use App\Banking\BankCheck;
use App\Banking\StatementCheck;
use App\Ledger\LedgerFault;
use App\Models\Reconciliation;
use Closure;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\MatchesBankLines;
use Tests\TestCase;

/**
 * The finished statements' part of anvil:ledger:check (StatementCheck): those
 * the service finished pass, and one written wrong straight into its table is
 * found and its fault named. The wrong rows are added, never changed.
 */
class StatementCheckTest extends TestCase
{
    use MatchesBankLines;
    use RunsOnEngines;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startExpenseBooks();
        $check = $this->moneyLine('2027-04-28', -85000);
        $this->giveStart($this->startForm(['outstanding' => [$check->id]]));
        $this->explained(...$this->bankLines([['2027-05-03', -2500], ['2027-05-06', 900]]));
    }

    /**
     * A statement's row no service would write: the figures it should have, some changed. An undo's row beside it, when it has one.
     *
     * @param  array<string, mixed>  $wrong
     * @param  array<string, mixed>|null  $undo
     */
    public function writeWrongStatement(string $end = '2027-05-05', array $wrong = [], ?array $undo = null): int
    {
        $closing = $this->bankOn('1010', $end);
        $id = DB::table('reconciliations')->insertGetId($wrong + [
            'account_id' => $this->accountId('1010'), 'end_date' => $end, 'closing_minor' => $closing, 'book_minor' => $closing - 85000, 'outstanding_minor' => -85000, 'straddling_minor' => 0,
            'bank_line_count' => DB::table('bank_lines')->where('line_date', '<=', $end)->count(), 'outstanding_count' => 1, 'straddling_count' => 0,
            'last_entry_id' => (int) DB::table('ledger_entries')->max('id'), 'last_match_id' => (int) DB::table('bank_matches')->max('id'),
            'request_key' => bin2hex(random_bytes(16)), 'finished_at' => '2027-05-10 12:00:00', 'finished_by' => 1,
        ]);

        if ($undo !== null) {
            DB::table('reconciliation_undos')->insert($undo + ['reconciliation_id' => $id, 'reason' => 'Wrong', 'undone_at' => '2027-05-10 13:00:00', 'undone_by' => 1]);
        }

        return $id;
    }

    public function test_what_the_service_writes_passes_and_is_counted(): void
    {
        [, $output] = $this->artisanRun('anvil:ledger:check');
        $this->assertStringNotContainsString('finished statement', $output, 'nothing is said of what is not there');

        // Written by hand with the right figures, as the wrong ones below are but for one thing.
        $this->writeWrongStatement();
        $this->assertSame([], app(BankCheck::class)->run());
        [$exit, $output] = $this->artisanRun('anvil:ledger:check');
        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('PASS: 1 finished statement checked;', $output);

        $next = $this->finishStatement('1010', '2027-05-08');
        $this->moneyLine('2027-05-04', -40);
        $this->assertSame([[], 2], [app(BankCheck::class)->run(), app(BankCheck::class)->statementCount()]);
        $this->undoStatement($next);
        $this->undoStatement(Reconciliation::query()->findOrFail(1));
        $this->assertSame([[], 0], [app(BankCheck::class)->run(), app(BankCheck::class)->statementCount()]);
    }

    /** @return array<string, array{Closure(self): mixed, list<string>, string}> what is written wrong, the faults' codes, one sentence */
    public static function wrong(): array
    {
        $name = 'The statement of 1010 Checking to 2027-05-05 (1)';

        return [
            'an account with no bank start' => [static fn (self $test) => $test->writeWrongStatement(wrong: ['account_id' => $test->accountId('1020')]), [StatementCheck::START], 'stands on an account with no bank start.'],
            'it ends on the start' => [static fn (self $test) => $test->writeWrongStatement('2027-04-30'), [StatementCheck::START], 'does not end after the bank start of 2027-04-30.'],
            'a closing balance that is not the bank\'s' => [static fn (self $test) => $test->writeWrongStatement(wrong: ['closing_minor' => $test->bankOn('1010', '2027-05-05') + 1, 'book_minor' => $test->bankOn('1010', '2027-05-05') - 84999]), [StatementCheck::UNEQUAL, StatementCheck::UNEQUAL], "{$name}: the bank start's balance and the bank's lines come to"],
            'figures that do not add up' => [static fn (self $test) => $test->writeWrongStatement(wrong: ['straddling_minor' => 1]), [StatementCheck::UNEQUAL, StatementCheck::UNEQUAL], "{$name}: the books' balance less what was outstanding, plus what straddled its end, is"],
            'an outstanding total the rows do not give' => [static fn (self $test) => $test->writeWrongStatement(wrong: ['outstanding_minor' => 0, 'straddling_minor' => 85000]), [StatementCheck::UNEQUAL, StatementCheck::UNEQUAL], "{$name}: what is outstanding adds up to \u{2212}\$850.00, but it says \$0.00."],
            'counts that are off' => [static fn (self $test) => $test->writeWrongStatement(wrong: ['bank_line_count' => 2, 'outstanding_count' => 0, 'straddling_count' => 1]), [StatementCheck::LINES, StatementCheck::UNEQUAL, StatementCheck::UNEQUAL], "{$name}: the count of each bank line is 1, but it says 2."],
            'a line of the bank\'s not matched' => [static function (self $test): void {
                $test->bankLines([['2027-05-04', -10]]);
                $test->writeWrongStatement(wrong: ['book_minor' => $test->bankOn('1010', '2027-05-05') - 84990, 'closing_minor' => $test->bankOn('1010', '2027-05-05') + 10]);
            }, [StatementCheck::LINES, StatementCheck::UNEQUAL], "{$name}: 1 of the bank's lines up to its end is not matched."],
            'two of the same days' => [static function (self $test): void {
                $test->writeWrongStatement();
                $test->writeWrongStatement();
            }, [StatementCheck::ORDER], 'The statement of 1010 Checking to 2027-05-05 (2) was finished after the statement of 1010 Checking to 2027-05-05 (1), but does not end after it.'],
            'one that goes back' => [static function (self $test): void {
                $test->writeWrongStatement('2027-05-07');
                $test->writeWrongStatement();
            }, [StatementCheck::ORDER], 'but does not end after it.'],
            'a last entry that is not there' => [static fn (self $test) => $test->writeWrongStatement(wrong: ['last_entry_id' => 999999]), [StatementCheck::MARKS], "{$name} keeps a last entry or a last match that is not there yet."],
            'a last match that is not there' => [static fn (self $test) => $test->writeWrongStatement(wrong: ['last_match_id' => 999999]), [StatementCheck::MARKS], "{$name} keeps a last entry or a last match that is not there yet."],
            'a match made after it' => [static fn (self $test) => $test->writeWrongStatement(wrong: ['last_match_id' => 0]), [StatementCheck::MARKS], "{$name} has a line in bank match 1, made after it was finished."],
            'marks that go back' => [static function (self $test): void {
                $test->writeWrongStatement();
                $test->makeMatch(['reason' => 'x'] + $test->matchForm([], [$test->moneyLine('2027-05-09', 1), $test->moneyLine('2027-05-09', -1)]));
                $test->writeWrongStatement('2027-05-06');
                $test->writeWrongStatement('2027-05-07', ['last_match_id' => 2]);
            }, [StatementCheck::MARKS], 'to 2027-05-07 (3) keeps an earlier last entry or last match than the statement before it.'],
            'undone with no reason' => [static fn (self $test) => $test->writeWrongStatement(undo: ['reason' => ' ']), [StatementCheck::UNDO], "{$name} was undone with no reason."],
            'undone under a later one' => [static function (self $test): void {
                $test->writeWrongStatement(undo: []);
                $test->writeWrongStatement('2027-05-07');
            }, [StatementCheck::UNDO], "{$name} was undone while the statement of 1010 Checking to 2027-05-07 (2) stood. Only the latest is undone."],
            'undone under one undone later' => [static function (self $test): void {
                $test->writeWrongStatement(undo: []);
                $test->writeWrongStatement('2027-05-07', undo: []);
            }, [StatementCheck::UNDO], 'Only the latest is undone.'],
        ];
    }

    /**
     * @param  Closure(self): mixed  $write
     * @param  list<string>  $codes
     */
    #[DataProvider('wrong')]
    public function test_a_statement_written_wrong_is_found(Closure $write, array $codes, string $says): void
    {
        $write($this);
        $faults = app(BankCheck::class)->run();
        $this->assertSame($codes, array_map(static fn (LedgerFault $fault): string => $fault->code, $faults), implode("\n", array_map(static fn (LedgerFault $fault): string => $fault->sentence, $faults)));
        $this->assertStringContainsString($says, implode("\n", array_map(static fn (LedgerFault $fault): string => $fault->sentence, $faults)));
        [$exit] = $this->artisanRun('anvil:ledger:check');
        $this->assertSame(1, $exit);
    }

    /** What the services refuse, written past them: a match on a finished statement taken off. */
    public function test_what_was_done_past_the_services_is_found(): void
    {
        $this->finishStatement('1010', '2027-05-05');
        DB::table('bank_match_removals')->insert(['bank_match_id' => 1, 'removed_at' => now(), 'removed_by' => 1]);
        $this->assertSame([StatementCheck::LINES, StatementCheck::UNEQUAL, StatementCheck::UNEQUAL], array_map(static fn (LedgerFault $fault): string => $fault->code, app(BankCheck::class)->run()));
    }
}
