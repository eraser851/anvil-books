<?php

namespace Tests\Feature\Banking;

use App\Banking\BankStarts;
use App\Ledger\Numbering;
use App\Ledger\Refused;
use App\Models\BankStart;
use App\Models\BankStartItem;
use App\Models\BankStartRemoval;
use App\Models\LedgerEntry;
use Closure;
use Illuminate\Support\Facades\DB;
use PDOException;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\GivesBankStarts;
use Tests\Support\StartsASecondWriter;
use Tests\TestCase;

/**
 * Two people at once on one account's bank start. The rule that an account has
 * one start that stands is no key of the database (a start taken off keeps its
 * row), so the ledger's lock is all that keeps it.
 *
 * On MySQL and MariaDB (skipped on SQLite, which lets one writer in at a
 * time) the second is a process of its own (Tests\Support\StartsASecondWriter)
 * that waits for the first's open transaction and goes on when it commits: a
 * second start of the account is refused; the same form answers with the
 * first; another account's goes through with the next id; the same start taken
 * off twice answers with the first removal; a start behind a removal goes
 * through; a start sees the entry it waited for; and a start and a void, each
 * holding what it holds, both go through.
 *
 * On every engine, the same two starts one after the other end the same way,
 * so the rule itself is seen where no second writer can be.
 */
class BankStartsTwoProcessTest extends TestCase
{
    use GivesBankStarts;
    use RunsOnEngines;
    use StartsASecondWriter;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startExpenseBooks();
    }

    protected function tearDown(): void
    {
        while (DB::transactionLevel() > 0) {
            DB::rollBack();
        }

        parent::tearDown();
    }

    /** @param array<string, mixed> $form @return array<string, mixed> */
    private function order(array $form, string $key = 'second'): array
    {
        return ['do' => 'bank_start', 'fields' => $form, 'key' => md5($key)];
    }

    private function assertTheBooksHold(): void
    {
        [$exit, $output] = $this->artisanRun('anvil:ledger:check');
        $this->assertSame(0, $exit, $output);
    }

    public function test_two_starts_of_one_account_give_one(): void
    {
        $form = $this->startForm();
        $refused = null;

        if ($this->onMysqlFamily()) {
            DB::beginTransaction();
            $first = $this->giveStart($form, 'first');
            $this->assertTheSecondWriterWasRefused(['bank_start_stands'], $this->answerAfterCommitting($this->order($form)), 'a second start of the account');
        } else {
            $first = $this->giveStart($form, 'first');
        }

        try {
            $this->giveStart($form, 'second');
        } catch (Refused $refusal) {
            $refused = $refusal->reasons();
        }

        $this->assertSame(['bank_start_stands'], $refused);
        $this->assertSame($first->id, BankStart::query()->sole()->id);
        $this->assertTheBooksHold();
    }

    public function test_the_same_form_from_a_second_process_answers_with_the_first(): void
    {
        $this->requireMysqlFamily();
        $form = $this->startForm();

        DB::beginTransaction();
        $first = $this->giveStart($form, 'form');
        $answer = $this->assertTheSecondWriterWentThrough($this->answerAfterCommitting($this->order($form, 'form')), 'the same form');

        $this->assertSame([$first->id, false], [$answer['id'], $answer['created']]);
        $this->assertSame(1, BankStart::query()->count());
    }

    public function test_starts_of_two_accounts_both_go_through(): void
    {
        $this->requireMysqlFamily();
        $old = ['old_items' => [['date' => '2025-12-22', 'number' => null, 'amount_minor' => -4000]]];
        $order = $this->order($this->startForm($old, '1020'));
        $form = $this->startForm($old);

        DB::beginTransaction();
        $first = $this->giveStart($form, 'first');
        $answer = $this->assertTheSecondWriterWentThrough($this->answerAfterCommitting($order), 'another account\'s start');

        // Both ids are chosen under the ledger's lock, so the second's follow the first's.
        $this->assertSame([$first->id + 1, true], [$answer['id'], $answer['created']]);
        $this->assertSame([1, 1], [$first->items()->count(), BankStartItem::query()->where('bank_start_id', $answer['id'])->count()]);
        $this->assertTheBooksHold();
    }

    public function test_a_start_taken_off_twice_and_one_given_behind_the_removal(): void
    {
        $this->requireMysqlFamily();
        $form = $this->startForm();
        $start = $this->giveStart($form, 'first');

        DB::beginTransaction();
        $removal = app(BankStarts::class)->takeOff($start, 'The wrong month');
        $answer = $this->assertTheSecondWriterWentThrough($this->answerAfterCommitting(['do' => 'take_off_bank_start', 'start' => $start->id, 'reason' => 'Another']), 'the same removal');
        $this->assertSame([$removal->id, false], [$answer['id'], $answer['created']]);
        $this->assertSame('The wrong month', BankStartRemoval::query()->sole()->reason);

        $again = $this->giveStart($form, 'again');
        DB::beginTransaction();
        app(BankStarts::class)->takeOff($again);
        $answer = $this->assertTheSecondWriterWentThrough($this->answerAfterCommitting($this->order($form)), 'a start behind the removal of the last');
        $this->assertSame([$again->id + 1, true], [$answer['id'], $answer['created']]);
        $this->assertTheBooksHold();
    }

    public function test_a_start_sees_the_entry_it_waited_for(): void
    {
        $this->requireMysqlFamily();
        $form = $this->startForm();

        DB::beginTransaction();
        $late = $this->moneyLine('2027-04-15', -2200);
        $answer = $this->answerAfterCommitting($this->order($form));

        // The bank's balance was given without it, so the start no longer agrees: never one that is wrong already.
        $this->assertTheSecondWriterWasRefused(['start_does_not_agree'], $answer, 'a start behind a posting');
        $this->assertSame($late->entry_id, $this->giveStart(['outstanding' => [$late->id]] + $form, 'after')->last_entry_id);
        $this->assertTheBooksHold();
    }

    public function test_a_start_and_a_void_of_what_it_ticks_both_go_through(): void
    {
        $this->requireMysqlFamily();
        $expense = $this->recordExpense($this->expenseForm(['account_id' => $this->accountId('1010'), 'expense_date' => '2027-04-28', 'method' => 'check']), 'check');
        $line = $this->entryOf($expense)->lines()->where('account_id', $this->accountId('1010'))->sole();
        $form = $this->startForm(['outstanding' => [$line->id]]);
        $entries = LedgerEntry::query()->count();

        // The void holds the vendor and the expense, and waits for the ledger; the start, which has it, asks for neither.
        DB::beginTransaction();
        app(Numbering::class)->holdLedger();
        [$start, $answer] = $this->answerAfterWriting(
            ['do' => 'void_expense', 'expense' => $expense->id, 'date' => '2027-05-10', 'reason' => 'Lost', 'key' => md5('void')],
            fn () => $this->giveStart($form),
            'a start and a void of what it ticks',
        );

        $this->assertTrue($this->assertTheSecondWriterWentThrough($answer, 'the void')['created']);
        $this->assertSame([$entries, $entries + 1], [$start->last_entry_id, LedgerEntry::query()->count()]);
        $this->assertTheBooksHold();
    }

    /** With a second connection of this process, whose wait is cut to one second: it waits, and goes on once the first is done. */
    public function test_a_second_connection_waits_for_the_first(): void
    {
        $this->requireMysqlFamily();
        $form = $this->startForm();
        $default = DB::getDefaultConnection();
        config(['database.connections.second_writer' => config("database.connections.{$default}")]);
        DB::purge('second_writer');
        DB::connection('second_writer')->statement('SET SESSION innodb_lock_wait_timeout = 1');
        $second = static function (Closure $do) use ($default): mixed {
            DB::setDefaultConnection('second_writer');

            try {
                return $do();
            } finally {
                DB::setDefaultConnection($default);
            }
        };

        DB::beginTransaction();
        $first = $this->giveStart($form, 'form');
        $waited = null;

        try {
            $second(fn () => $this->giveStart($form, 'form'));
        } catch (PDOException $error) {
            $waited = $error->getMessage();
        }

        $this->assertStringContainsStringIgnoringCase('lock wait timeout', (string) $waited);
        $this->assertSame(0, DB::connection('second_writer')->transactionLevel());
        DB::commit();

        $this->assertSame($first->id, $second(fn () => $this->giveStart($form, 'form'))->id);
        DB::purge('second_writer');
    }
}
