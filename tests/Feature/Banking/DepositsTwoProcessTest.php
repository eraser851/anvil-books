<?php

namespace Tests\Feature\Banking;

use App\Ledger\Refused;
use App\Models\CustomerPayment;
use App\Models\Deposit;
use App\Models\DocumentVoid;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\MakesDeposits;
use Tests\Support\StartsASecondWriter;
use Tests\TestCase;

/**
 * Two people at once around a deposit. No key of the database keeps a payment
 * out of a second standing deposit, nor a void payment out of one, so the
 * locks are all that do.
 *
 * On MySQL and MariaDB (skipped on SQLite, which lets one writer in at a time)
 * the second is a process of its own (Tests\Support\StartsASecondWriter) that
 * waits for the first's open transaction and goes on when it commits. Where it
 * says so, the same runs on every engine, one after the other.
 */
class DepositsTwoProcessTest extends TestCase
{
    use MakesDeposits;
    use RunsOnEngines;
    use StartsASecondWriter;

    private CustomerPayment $one;

    private CustomerPayment $two;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startDepositBooks();
        [$this->one, $this->two] = [$this->payment(35000), $this->payment(19856)];
    }

    protected function tearDown(): void
    {
        while (DB::transactionLevel() > 0) {
            DB::rollBack();
        }

        parent::tearDown();
    }

    /**
     * @param  array<string, mixed>  $form
     * @return array<string, mixed>
     */
    private function depositOrder(array $form, string $key = 'second'): array
    {
        return ['do' => 'deposit', 'fields' => $form, 'key' => md5($key)];
    }

    /** @return array<string, mixed> */
    private function voidOrder(string $do, int $document, string $key = 'second'): array
    {
        return ['do' => $do, 'document' => $document, 'date' => '2027-05-10', 'reason' => 'Entered twice', 'key' => md5($key)];
    }

    public function test_two_people_putting_one_payment_in_two_deposits(): void
    {
        $second = $this->depositForm([$this->two, $this->one]);

        if ($this->onMysqlFamily()) {
            DB::beginTransaction();
            $first = $this->deposit($this->depositForm([$this->one]), 'first');
            $this->assertTheSecondWriterWasRefused(['payment_in_deposit'], $this->answerAfterCommitting($this->depositOrder($second)), 'one payment in two deposits');
        } else {
            $first = $this->deposit($this->depositForm([$this->one]), 'first');
        }

        $this->assertChangesNothing(['payment_in_deposit'], fn () => $this->deposit($second, 'second'));
        $this->assertSame($first->id, Deposit::query()->sole()->id);
        $this->assertTheBooksHold();
    }

    /** Each names both payments, in the other's order: taken in id order, neither waits for the other. */
    public function test_two_deposits_naming_the_same_payments_the_other_way_round(): void
    {
        $this->requireMysqlFamily();
        [$first, $answer] = $this->answerAtTheLedger($this->depositOrder($this->depositForm([$this->two, $this->one])), fn () => $this->deposit($this->depositForm([$this->one, $this->two]), 'first'), 'two deposits of the same payments');
        $this->assertTheSecondWriterWasRefused(['payment_in_deposit', 'payment_in_deposit'], $answer, 'the same payments');
        $this->assertSame($first->id, Deposit::query()->sole()->id);
        $this->assertTheBooksHold();
    }

    public function test_the_same_form_from_a_second_process_answers_with_the_first(): void
    {
        $this->requireMysqlFamily();
        $form = $this->depositForm([$this->one, $this->two]);

        DB::beginTransaction();
        $first = $this->deposit($form, 'form');
        $answer = $this->assertTheSecondWriterWentThrough($this->answerAfterCommitting($this->depositOrder($form, 'form')), 'the same form');
        $this->assertSame([$first->id, false, 1], [$answer['id'], $answer['created'], Deposit::query()->count()]);
        $this->assertTheBooksHold();
    }

    public function test_two_deposits_of_different_payments_both_go_through(): void
    {
        $this->requireMysqlFamily();
        DB::beginTransaction();
        $first = $this->deposit($this->depositForm([$this->one]), 'first');
        $answer = $this->assertTheSecondWriterWentThrough($this->answerAfterCommitting($this->depositOrder($this->depositForm([$this->two]))), 'another payment');
        $this->assertSame([$first->id + 1, true], [$answer['id'], $answer['created']]);
        $this->assertSame(0, $this->booksOn('1050', '2027-05-10'));
        $this->assertTheBooksHold();
    }

    /** A payment's void reads something plainly before it waits, so only a locking read shows it the deposit made meanwhile. */
    public function test_a_payment_voided_while_it_is_being_deposited(): void
    {
        $this->requireMysqlFamily();
        [$deposit, $answer] = $this->answerAtTheLedger($this->voidOrder('void_payment', $this->one->id), fn () => $this->deposit($this->depositForm([$this->one]), 'first'), 'a deposit and the void of its payment');
        $this->assertTheSecondWriterWasRefused(['payment_in_deposit'], $answer, 'the void of a payment just deposited');
        $this->assertSame([$deposit->id, 0], [Deposit::query()->sole()->id, DocumentVoid::query()->count()]);
        $this->assertTheBooksHold();
    }

    public function test_a_payment_deposited_while_it_is_being_voided(): void
    {
        $this->requireMysqlFamily();
        [, $answer] = $this->answerAtTheLedger($this->depositOrder($this->depositForm([$this->one])), fn () => $this->voidPayment($this->one), 'a payment\'s void and its deposit');
        $this->assertTheSecondWriterWasRefused(['deposit_payment_void'], $answer, 'the deposit of a payment just voided');
        $this->assertSame([0, 1], [Deposit::query()->count(), DocumentVoid::query()->count()]);
        $this->assertTheBooksHold();
    }

    /** The deposit's void holds the deposit's row and waits for the ledger; the payment's void, which has it, must not ask for that row. */
    public function test_a_deposit_and_its_payment_voided_at_once(): void
    {
        $this->requireMysqlFamily();
        $deposit = $this->deposit($this->depositForm([$this->one]), 'first');
        $refused = null;
        [, $answer] = $this->answerAtTheLedger($this->voidOrder('void_deposit', $deposit->id), function () use (&$refused): void {
            try {
                $this->voidPayment($this->one);
            } catch (Refused $error) {
                $refused = $error->reasons();
            }
        }, 'the void of a payment and of its deposit');
        $this->assertSame(['payment_in_deposit'], $refused);
        $this->assertTheSecondWriterWentThrough($answer, 'the deposit\'s void');
        $this->voidPayment($this->one);
        $this->assertTheBooksHold();
    }

    /** The other way round: the payment's void waits behind the deposit's, and then goes through. */
    public function test_a_payment_voided_right_after_its_deposit(): void
    {
        $this->requireMysqlFamily();
        $deposit = $this->deposit($this->depositForm([$this->one]), 'first');
        DB::beginTransaction();
        $this->voidDeposit($deposit);
        $this->assertTheSecondWriterWentThrough($this->answerAfterCommitting($this->voidOrder('void_payment', $this->one->id)), 'the void of a payment whose deposit was just voided');
        $this->assertSame(2, DocumentVoid::query()->count());
        $this->assertTheBooksHold();
    }

    /** A new deposit, holding the ledger, chooses its id while a void of the last one holds that row. */
    public function test_a_deposit_and_the_void_of_the_last_one_both_go_through(): void
    {
        $this->requireMysqlFamily();
        $last = $this->deposit($this->depositForm([$this->one]), 'first');
        [$new, $answer] = $this->answerAtTheLedger($this->voidOrder('void_deposit', $last->id), fn () => $this->deposit($this->depositForm([$this->two]), 'new'), 'a deposit and a void of the last');
        $this->assertTheSecondWriterWentThrough($answer, 'the void of the last deposit');
        $this->assertSame($last->id + 1, $new->id);
        $this->assertTheBooksHold();
    }

    public function test_the_same_void_from_two_processes_is_made_once(): void
    {
        $this->requireMysqlFamily();
        $deposit = $this->deposit($this->depositForm([$this->one]), 'first');
        DB::beginTransaction();
        $void = $this->voidDeposit($deposit, key: 'one');
        $answer = $this->assertTheSecondWriterWentThrough($this->answerAfterCommitting($this->voidOrder('void_deposit', $deposit->id, 'one')), 'the same void');
        $this->assertSame([$void->id, false, 1], [$answer['id'], $answer['created'], DocumentVoid::query()->count()]);
        $this->assertTheBooksHold();
    }
}
