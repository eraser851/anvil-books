<?php

namespace Tests\Feature\Banking;

use App\Banking\RecordAs;
use App\Models\BankLine;
use App\Models\BankMatch;
use App\Models\BillPayment;
use App\Models\DocumentVoid;
use App\Models\Expense;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\RecordsBillsFromBankLines;
use Tests\Support\StartsASecondWriter;
use Tests\TestCase;

/**
 * Two people at once around a bank line and a payment of bills, on MySQL and
 * MariaDB (skipped on SQLite, which lets one writer in at a time), as
 * BankRecordingsTwoProcessTest has it for the older kinds: the second is a
 * process of its own (Tests\Support\StartsASecondWriter), which waits for the
 * first and goes on when it commits.
 *
 * Covered: the same form from two people; one line recorded as a payment and as
 * an expense; a bill paid by hand while it is paid from the bank; a payment
 * voided while it is matched; and a return behind itself, behind the payment's
 * void, and before it.
 */
class BillsAtTheBankTwoProcessTest extends TestCase
{
    use RecordsBillsFromBankLines;
    use RunsOnEngines;
    use StartsASecondWriter;

    protected function setUp(): void
    {
        parent::setUp();
        $this->requireMysqlFamily();
        $this->startBillsAtTheBank();
    }

    protected function tearDown(): void
    {
        while (DB::transactionLevel() > 0) {
            DB::rollBack();
        }

        parent::tearDown();
    }

    /** @param array<string, mixed> $fields @return array<string, mixed> */
    private function recordOrder(BankLine $line, RecordAs $kind, array $fields): array
    {
        return ['do' => 'record_from_line', 'line' => $line->id, 'kind' => $kind->value, 'fields' => $fields, 'attempt' => 0];
    }

    /** @return array<string, mixed> */
    private function returnOrder(BankLine $line, BillPayment $payment): array
    {
        return ['do' => 'return_bill_payment', 'line' => $line->id, 'document' => $payment->id, 'attempt' => 0];
    }

    /** @return array<string, mixed> */
    private function voidOrder(BillPayment $payment): array
    {
        return ['do' => 'void_bill_payment', 'document' => $payment->id, 'date' => '2027-05-10', 'reason' => 'Entered twice', 'key' => md5('second')];
    }

    public function test_the_same_form_from_two_people_records_once(): void
    {
        foreach (self::kindsOfBills() as $what => [$kind, $amount]) {
            [$line] = $this->bankLines([['2027-05-06', $amount]]);
            $fields = $this->fieldsOfBills($kind, $amount);
            DB::beginTransaction();
            $match = $this->recordFrom($line, $kind, $fields);
            $answer = $this->assertTheSecondWriterWentThrough($this->answerAfterCommitting($this->recordOrder($line, $kind, $fields)), $what);
            $this->assertSame([$match->id, false], [$answer['id'], $answer['created']], $what);
        }

        $this->assertSame([1, 2], [BillPayment::query()->count(), BankMatch::query()->count()]);
        $this->assertTheBooksCheck();
    }

    /** The harm the notice warns of, by two people at once: one line is not both the payment and an expense. */
    public function test_one_line_is_not_recorded_as_a_payment_and_as_an_expense(): void
    {
        [$line] = $this->bankLines([['2027-05-06', -5000]]);
        $fields = $this->fieldsOfBills(RecordAs::BillPayment, -5000);
        DB::beginTransaction();
        $this->recordFrom($line, RecordAs::BillPayment, $fields);
        $answer = $this->answerAfterCommitting($this->recordOrder($line, RecordAs::Expense, $this->fieldsOf(RecordAs::Expense, -5000)));
        $this->assertTheSecondWriterWasRefused(['bank_line_matched'], $answer, 'one line recorded as two things');
        $this->assertSame([1, 0, 1], [BillPayment::query()->count(), Expense::query()->count(), BankMatch::query()->count()]);
        $this->assertTheBooksCheck();
    }

    public function test_a_bill_paid_by_hand_is_not_paid_again_from_the_bank(): void
    {
        [$line] = $this->bankLines([['2027-05-06', -5000]]);
        $fields = $this->fieldsOfBills(RecordAs::BillPayment, -5000);
        DB::beginTransaction();
        $this->payBills(['applications' => $fields['applications'], 'payment_date' => '2027-05-06', 'method' => 'other'] + $this->billPaymentForm(), 'by hand');
        $this->assertTheSecondWriterWasRefused(['application_over_open_balance'], $this->answerAfterCommitting($this->recordOrder($line, RecordAs::BillPayment, $fields)), 'a bill just paid');
        $this->assertSame([1, 0], [BillPayment::query()->count(), BankMatch::query()->count()]);
        $this->assertTheBooksCheck();
    }

    /** The void holds the vendor and the payment and waits for the ledger; the match, made meanwhile, is seen and holds it. */
    public function test_a_payment_voided_while_it_is_being_matched(): void
    {
        $payment = $this->paidBills();
        [$line] = $this->bankLines([['2027-05-06', -5000]]);
        $form = $this->matchForm([$line], [$this->lineOn($payment->entry_id)]);
        [, $answer] = $this->answerAtTheLedger($this->voidOrder($payment), fn () => $this->makeMatch($form), 'a match and the void of its payment');
        $this->assertTheSecondWriterWasRefused(['entry_matched'], $answer, 'the void of a payment just matched');
        $this->assertSame(0, DocumentVoid::query()->count());
        $this->assertTheBooksCheck();
    }

    public function test_a_return_behind_itself_and_beside_the_payments_void(): void
    {
        [$first, $second, $third] = [$this->paidBills(), $this->paidBills(4000), $this->paidBills(3000)];
        [$one, $two, $three] = $this->bankLines([['2027-05-07', 5000], ['2027-05-07', 4000], ['2027-05-07', 3000]]);

        DB::beginTransaction();
        $match = $this->bankReturns($one, $first);
        $answer = $this->assertTheSecondWriterWentThrough($this->answerAfterCommitting($this->returnOrder($one, $first)), 'the same return');
        $this->assertSame([$match->id, false], [$answer['id'], $answer['created']]);

        DB::beginTransaction();
        $this->voidIt($second);
        $this->assertTheSecondWriterWasRefused(['already_void'], $this->answerAfterCommitting($this->returnOrder($two, $second)), 'the return of a payment just voided');

        DB::beginTransaction();
        $this->bankReturns($three, $third);
        $this->assertTheSecondWriterWasRefused(['already_void'], $this->answerAfterCommitting($this->voidOrder($third)), 'the void of a payment just returned');

        $this->assertSame([3, 2], [DocumentVoid::query()->count(), BankMatch::query()->count()]);
        $this->assertTheBooksCheck();
    }
}
