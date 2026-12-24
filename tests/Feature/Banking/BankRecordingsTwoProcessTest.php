<?php

namespace Tests\Feature\Banking;

use App\Banking\RecordAs;
use App\Banking\ReturnedPayments;
use App\Invoicing\CreditApplications;
use App\Models\BankLine;
use App\Models\BankMatch;
use App\Models\Deposit;
use App\Models\DocumentVoid;
use App\Models\Expense;
use App\Models\Transfer;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\RecordsFromBankLines;
use Tests\Support\StartsASecondWriter;
use Tests\TestCase;

/**
 * Two people at once around a bank line and the entry it is matched to. No key
 * of the database keeps a line out of a second match made in another way, nor
 * a matched entry from being reversed, so the locks are all that do.
 *
 * On MySQL and MariaDB (skipped on SQLite, which lets one writer in at a time)
 * the second is a process of its own (Tests\Support\StartsASecondWriter). The
 * other order of each, one after the other, is in the tests of each service.
 */
class BankRecordingsTwoProcessTest extends TestCase
{
    use RecordsFromBankLines;
    use RunsOnEngines;
    use StartsASecondWriter;

    protected function setUp(): void
    {
        parent::setUp();
        $this->requireMysqlFamily();
        $this->startDepositBooks();
        $this->giveStart($this->startForm());
    }

    protected function tearDown(): void
    {
        while (DB::transactionLevel() > 0) {
            DB::rollBack();
        }

        parent::tearDown();
    }

    /**
     * @param  array<string, mixed>  $fields
     * @return array<string, mixed>
     */
    private function recordOrder(BankLine $line, RecordAs $kind, array $fields): array
    {
        return ['do' => 'record_from_line', 'line' => $line->id, 'kind' => $kind->value, 'fields' => $fields, 'attempt' => 0];
    }

    /** @return array<string, mixed> */
    private function returnOrder(BankLine $line, int $payment): array
    {
        return ['do' => 'return_payment', 'line' => $line->id, 'document' => $payment, 'attempt' => 0];
    }

    /** @return array<string, mixed> */
    private function voidOrder(string $do, string $names, int $document): array
    {
        return ['do' => $do, $names => $document, 'date' => '2027-05-10', 'reason' => 'Entered twice', 'key' => md5('second')];
    }

    public function test_two_people_recording_from_one_line(): void
    {
        [$line] = $this->bankLines([['2027-05-06', -4200]]);
        $expense = $this->fieldsOf(RecordAs::Expense, -4200);
        $transfer = $this->fieldsOf(RecordAs::Transfer, -4200);

        DB::beginTransaction();
        $this->recordFrom($line, RecordAs::Expense, $expense);
        $this->assertTheSecondWriterWasRefused(['bank_line_matched'], $this->answerAfterCommitting($this->recordOrder($line, RecordAs::Transfer, $transfer)), 'one line recorded as two things');
        $this->assertSame([1, 0, 1], [Expense::query()->count(), Transfer::query()->count(), BankMatch::query()->count()]);
        $this->assertTheBooksHold();
    }

    public function test_the_same_form_from_two_people_records_once(): void
    {
        [$line] = $this->bankLines([['2027-05-06', -4200]]);
        $fields = $this->fieldsOf(RecordAs::Expense, -4200);
        DB::beginTransaction();
        $match = $this->recordFrom($line, RecordAs::Expense, $fields);
        $answer = $this->assertTheSecondWriterWentThrough($this->answerAfterCommitting($this->recordOrder($line, RecordAs::Expense, $fields)), 'the same form');
        $this->assertSame([$match->id, false, 1], [$answer['id'], $answer['created'], Expense::query()->count()]);
        $this->assertTheBooksHold();
    }

    public function test_a_line_matched_while_it_is_being_recorded(): void
    {
        [$line] = $this->bankLines([['2027-05-06', -4200]]);
        $form = $this->matchForm([$line], [$this->moneyLine('2027-05-06', -4200)]);
        $order = $this->recordOrder($line, RecordAs::Expense, $this->fieldsOf(RecordAs::Expense, -4200));
        [, $answer] = $this->answerAtTheLedger($order, fn () => $this->makeMatch($form), 'a match and a recording of the same line');
        $this->assertTheSecondWriterWasRefused(['bank_line_matched'], $answer, 'a line matched meanwhile');
        $this->assertSame([0, 1], [Expense::query()->count(), BankMatch::query()->count()]);
        $this->assertTheBooksHold();
    }

    /** The void takes the document's row and waits for the ledger; the match, made meanwhile, is seen and holds it. */
    public function test_an_expense_voided_while_it_is_being_matched(): void
    {
        [$line] = $this->bankLines([['2027-05-06', -4200]]);
        $expense = $this->recordExpense($this->expenseForm(['expense_date' => '2027-05-05', 'account_id' => $this->accountId('1010'), 'amount_minor' => 4200, 'method' => 'other']), 'expense');
        $form = $this->matchForm([$line], [$this->lineOn($expense->entry_id)]);
        [, $answer] = $this->answerAtTheLedger($this->voidOrder('void_expense', 'expense', $expense->id), fn () => $this->makeMatch($form), 'a match and the void of its expense');
        $this->assertTheSecondWriterWasRefused(['entry_matched'], $answer, 'the void of an expense just matched');
        $this->assertSame(0, DocumentVoid::query()->count());
        $this->assertTheBooksHold();
    }

    /** A payment's void reads something plainly before it waits, so only locking reads show it the match. */
    public function test_a_payment_voided_while_it_is_being_matched(): void
    {
        [$line] = $this->bankLines([['2027-05-06', 4200]]);
        $payment = $this->payment(4200, code: '1010');
        $form = $this->matchForm([$line], [$this->lineOn($payment->entry_id)]);
        [, $answer] = $this->answerAtTheLedger($this->voidOrder('void_payment', 'document', $payment->id), fn () => $this->makeMatch($form), 'a match and the void of its payment');
        $this->assertTheSecondWriterWasRefused(['entry_matched'], $answer, 'the void of a payment just matched');
        $this->assertSame(0, DocumentVoid::query()->count());
        $this->assertTheBooksHold();
    }

    /** A plain journal entry has no document's service, so the posting's own check is all there is. */
    public function test_a_journal_entry_reversed_while_it_is_being_matched(): void
    {
        [$line] = $this->bankLines([['2027-05-06', -300]]);
        $money = $this->moneyLine('2027-05-06', -300);
        DB::beginTransaction();
        $this->makeMatch($this->matchForm([$line], [$money]));
        $order = ['do' => 'reverse', 'entry' => $money->entry_id, 'date' => '2027-05-10'];
        $this->assertTheSecondWriterWasRefused(['entry_matched'], $this->answerAfterCommitting($order), 'the reversal of a journal entry just matched');
        $this->assertTheBooksHold();
    }

    public function test_a_payment_returned_while_it_is_being_voided(): void
    {
        $payment = $this->payment(4200, code: '1010');
        [$line] = $this->bankLines([['2027-05-06', -4200]]);
        DB::beginTransaction();
        $this->voidPayment($payment);
        $this->assertTheSecondWriterWasRefused(['already_void'], $this->answerAfterCommitting($this->returnOrder($line, $payment->id)), 'the return of a payment just voided');
        $this->assertSame([1, 0], [DocumentVoid::query()->count(), BankMatch::query()->count()]);
        $this->assertTheBooksHold();
    }

    public function test_a_payment_voided_while_it_is_being_returned(): void
    {
        $payment = $this->payment();
        $this->deposit($this->depositForm([$payment]));
        [$line] = $this->bankLines([['2027-05-06', -10000]]);
        DB::beginTransaction();
        app(ReturnedPayments::class)->record($line, $payment, 0);
        $this->assertTheSecondWriterWasRefused(['already_void'], $this->answerAfterCommitting($this->voidOrder('void_payment', 'document', $payment->id)), 'the void of a payment just returned');
        $this->assertSame([1, 1], [DocumentVoid::query()->count(), BankMatch::query()->count()]);
        $this->assertTheBooksHold();
    }

    /** What the payment pays while its return waits for the customer's row is released with the rest. */
    public function test_a_payment_applied_while_it_is_being_returned(): void
    {
        $payment = $this->payment(4200, code: '1010');
        $invoice = $this->owed(4200);
        [$line] = $this->bankLines([['2027-05-06', -4200]]);
        DB::beginTransaction();
        app(CreditApplications::class)->apply($payment->contact_id, ['applied_date' => '2027-05-05', 'applications' => [['invoice_id' => $invoice->id, 'amount_minor' => 4200]]], md5('apply'));
        $this->assertTheSecondWriterWentThrough($this->answerAfterCommitting($this->returnOrder($line, $payment->id)), 'the return of a payment just applied');
        $this->assertSame([4200, -4200], DB::table('applications')->where('invoice_id', $invoice->id)->orderBy('id')->pluck('amount_minor')->map(static fn (mixed $cents): int => (int) $cents)->all());
        $this->assertTheBooksHold();
    }

    /** The deposit's void holds the deposit's row and waits for the ledger; the return, which has it, must not ask for that row, and then holds the deposit. */
    public function test_a_deposit_voided_while_its_payment_is_being_returned(): void
    {
        $payment = $this->payment();
        $deposit = $this->deposit($this->depositForm([$payment]));
        [$line] = $this->bankLines([['2027-05-06', -10000]]);
        [$match, $answer] = $this->answerAtTheLedger($this->voidOrder('void_deposit', 'document', $deposit->id), static fn () => app(ReturnedPayments::class)->record($line, $payment, 0), 'a return and the void of its deposit');
        $this->assertTheSecondWriterWasRefused(['deposit_has_return'], $answer, 'the void of a deposit whose payment was just returned');
        $this->assertSame($deposit->id + 1, $this->returnOf($match)->id);
        $this->assertTheBooksHold();
    }

    /** The return waits behind another deposit, whose id its own must not take. */
    public function test_a_return_after_a_deposit_made_meanwhile_takes_the_next_id(): void
    {
        [$payment, $other] = [$this->payment(), $this->payment(2500)];
        $this->deposit($this->depositForm([$payment]));
        [$line] = $this->bankLines([['2027-05-06', -10000]]);
        [$new, $answer] = $this->answerAtTheLedger($this->returnOrder($line, $payment->id), fn () => $this->deposit($this->depositForm([$other])), 'a deposit and a return');
        $this->assertTheSecondWriterWentThrough($answer, 'the return');
        $this->assertSame([$new->id, $new->id + 1], [Deposit::query()->where('kind', 'deposit')->max('id'), Deposit::query()->where('kind', 'return')->sole()->id]);
        $this->assertTheBooksHold();
    }
}
