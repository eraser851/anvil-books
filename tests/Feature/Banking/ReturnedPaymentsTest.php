<?php

namespace Tests\Feature\Banking;

use App\Banking\BankRecordings;
use App\Banking\BankStarts;
use App\Banking\DepositReading;
use App\Banking\RecordAs;
use App\Banking\ReturnedPayments;
use App\Banking\UndepositedFunds;
use App\History\Action;
use App\Ledger\Dates;
use App\Ledger\EntrySources;
use App\Models\BankLine;
use App\Models\BankMatch;
use App\Models\CustomerPayment;
use App\Models\Deposit;
use App\Models\DocumentVoid;
use App\Models\HistoryEntry;
use App\Models\InvoiceApplication;
use App\Models\LedgerEntry;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\RecordsFromBankLines;
use Tests\TestCase;

/**
 * The payment the bank returned (App\Banking\ReturnedPayments; the bank import
 * plan's section J, R14 to R16 and R18): one that went straight into the bank,
 * and one that waited in undeposited funds.
 */
class ReturnedPaymentsTest extends TestCase
{
    use RecordsFromBankLines;
    use RunsOnEngines;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startDepositBooks();
        $this->giveStart($this->startForm());
    }

    private function bankReturns(BankLine $line, CustomerPayment $payment, int $attempt = 0): BankMatch
    {
        return app(ReturnedPayments::class)->record($line, $payment, $attempt);
    }

    private function key(BankLine $line, int $attempt = 0): string
    {
        return substr(hash('sha256', "bank-line|{$line->id}|returned_payment|{$attempt}"), 0, 32);
    }

    public function test_a_payment_received_straight_into_the_bank(): void
    {
        [$in, $back] = $this->bankLines([['2027-05-04', 4200], ['2027-05-07', -4200, 'RETURNED CHECK']]);
        $received = $this->recordFrom($in, RecordAs::CustomerPayment);
        $payment = CustomerPayment::query()->findOrFail($received->document_id);
        $invoice = InvoiceApplication::query()->where('from_type', InvoiceApplication::FROM_PAYMENT)->where('from_id', $payment->id)->sole()->invoice_id;
        // The month it came in is finished; the return is a line of the next statement.
        $this->finishStatement('1010', '2027-05-05');
        $this->assertChangesNothing(['entry_reconciled'], fn () => $this->voidPayment($payment), 'record that from the bank\'s own line.');
        $entries = DB::table('ledger_entries')->count();

        $match = $this->bankReturns($back, $payment);
        $void = DocumentVoid::query()->sole();
        $this->assertSame(['returned', 'void', $void->id, null, $this->key($back)], [$match->made, $match->document_type, $match->document_id, $match->reason, $match->request_key]);
        $this->assertSame(['customer_payment', $payment->id, '2027-05-07', 'The bank returned this payment.', $this->key($back)], [$void->document_type, $void->document_id, Dates::plain((string) $void->void_date), $void->reason, $void->request_key]);
        $this->assertSame([$entries + 1, 0], [DB::table('ledger_entries')->count(), Deposit::query()->count()]);
        $this->assertSame([[$back->id, null], [null, $this->lineOn($void->reversal_entry_id)->id]], $match->lines()->orderBy('id')->get()->map(static fn ($line): array => [$line->bank_line_id, $line->ledger_line_id])->all());

        // The invoice is owed again; the payment's own match and the statement stay.
        $this->assertSame([4200, -4200], DB::table('applications')->where('invoice_id', $invoice)->orderBy('id')->pluck('amount_minor')->map(static fn ($cents): int => (int) $cents)->all());
        $this->assertNull($received->refresh()->removal);
        $this->assertChangesNothing(['match_reconciled'], fn () => $this->takeOff($received));
        $this->assertTheBooksHold();

        $before = $this->digestOfTheBank();
        $this->assertSame([$match->id, $before], [$this->bankReturns($back, $payment)->id, $this->digestOfTheBank()], 'the same form twice');
    }

    public function test_a_payment_that_waited_in_undeposited_funds(): void
    {
        [$payment, $other] = [$this->payment(), $this->payment(2500)];
        [$in, $back] = $this->bankLines([['2027-05-05', 12500], ['2027-05-07', -10000, 'RETURNED CHECK']]);
        $made = $this->recordFrom($in, RecordAs::Deposit, ['payments' => [$payment->id, $other->id], 'lines' => []]);
        $deposit = Deposit::query()->findOrFail($made->document_id);
        $entries = DB::table('ledger_entries')->count();

        $match = $this->bankReturns($back, $payment);
        $return = $this->returnOf($match);
        $void = DocumentVoid::query()->sole();
        $this->assertSame([$deposit->id + 1, 'return', $payment->id, 10000, '2027-05-07', null, $this->key($back)], [$return->id, $return->kind, $return->returned_payment_id, $return->amount_minor, Dates::plain((string) $return->deposit_date), $return->memo, $return->request_key]);
        $this->assertSame([[null, $this->accountId('1050'), 10000]], $return->lines->map(static fn ($line): array => [$line->customer_payment_id, $line->account_id, $line->amount_minor])->all());
        $entry = LedgerEntry::query()->findOrFail($return->entry_id);
        $this->assertSame(['deposit', 'deposit', $return->id, 'returned', "Return {$return->id}, 1010 Checking, payment {$payment->id} from Westbrook Community Choir"], [$entry->kind, $entry->source_type, $entry->source_id, $entry->source_event, $entry->memo]);
        $this->assertSame([['1010', -10000, null, null], ['1050', 10000, null, null]], $this->postedLines($entry->id));
        $this->assertSame([$entries + 2, $this->key($back), '2027-05-07'], [DB::table('ledger_entries')->count(), $void->request_key, Dates::plain((string) $void->void_date)]);
        $this->assertSame("Return {$return->id}", app(EntrySources::class)->describe([$entry])[$entry->id]['name']);

        // Undeposited funds is empty, the deposit stands and lists both, and one history line says it.
        $this->assertSame([0, []], [$this->booksOn('1050', '2027-05-10'), app(UndepositedFunds::class)->waiting()]);
        $this->assertSame([$payment->id => $return->id], array_map(static fn (Deposit $row): int => $row->id, app(DepositReading::class)->read($deposit)['returned']));
        $history = HistoryEntry::query()->where('action', Action::DEPOSIT_RETURNED)->sole();
        $this->assertEquals([$return->id, ['deposit_date' => '2027-05-07', 'account_id' => $return->account_id, 'amount_minor' => 10000, 'entry' => $entry->number, 'payment' => $payment->id, 'deposit' => $deposit->id]], [$history->subject_id, $history->new_values]);
        $this->assertTheBooksHold();

        $before = $this->digestOfTheBank();
        $this->assertSame([$match->id, $before], [$this->bankReturns($back, $payment)->id, $this->digestOfTheBank()], 'the same form twice');

        // R15: the deposit is held by the return, whatever is matched; and the return by its own rule.
        $this->takeOff($made);
        $this->assertChangesNothing(['deposit_has_return'], fn () => $this->voidDeposit($deposit));
        $this->assertChangesNothing(['return_not_voided', 'entry_matched'], fn () => $this->voidDeposit($return));

        // R18: with a reason, the return's match comes off. The void and the return stand, and the line is matched to the return by hand.
        $this->assertChangesNothing(['reason_required'], fn () => $this->takeOff($match, null));
        $this->takeOff($match, 'Looking at the wrong line');
        $this->assertTrue(DocumentVoid::query()->exists() && Deposit::query()->whereKey($return->id)->exists());
        $this->assertTheBooksHold();
        $this->assertChangesNothing(['return_not_voided'], fn () => $this->voidDeposit($return));
        $this->assertChangesNothing(['already_void'], fn () => $this->bankReturns($back, $payment, 1), "Payment {$payment->id} was voided already, on May 7, 2027. If this line of the bank's is its return, match the line to that.");
        $this->makeMatch($this->matchForm([$back], [$this->lineOn($return->entry_id)]));
        $this->assertTheBooksHold();
    }

    public function test_the_match_of_a_return_on_a_finished_statement_stays(): void
    {
        $match = $this->returned($this->payment(code: '1010'), '2027-05-06');
        $this->finishStatement('1010', '2027-05-07');
        $this->assertChangesNothing(['match_reconciled'], fn () => $this->takeOff($match));
    }

    /** A check banked before the bank start was settled by it, and bounces after: the return is recorded all the same (R16). */
    public function test_a_payment_settled_at_the_start_is_returned_after_it(): void
    {
        $straight = $this->payment(4200, '2027-04-20', '1010');
        $waited = $this->payment(3100, '2027-04-20');
        $deposit = $this->deposit($this->depositForm([$waited], [], ['deposit_date' => '2027-04-21']));
        app(BankStarts::class)->takeOff((int) DB::table('bank_starts')->max('id'), 'Again');
        $this->giveStart($this->startForm(), 'again');
        $this->assertChangesNothing(['entry_settled'], fn () => $this->voidPayment($straight));
        [$one, $two] = $this->bankLines([['2027-05-03', -4200], ['2027-05-04', -3100]]);
        $this->assertSame('void', $this->bankReturns($one, $straight)->document_type);
        $this->assertSame('deposit', $this->bankReturns($two, $waited)->document_type);
        $this->assertChangesNothing(['deposit_has_return', 'entry_settled'], fn () => $this->voidDeposit($deposit));
        $this->assertTheBooksHold();
    }

    public function test_every_refusal_changes_nothing(): void
    {
        $this->giveStart($this->startForm(code: '1020'), 'savings');
        [$payment, $waiting, $elsewhere, $straight] = [$this->payment(), $this->payment(), $this->payment(), $this->payment(code: '1020')];
        $this->deposit($this->depositForm([$payment]));
        $this->deposit($this->depositForm([$elsewhere], fields: ['account_id' => $this->accountId('1020')]));
        [$back, $in, $less, $early, $later] = $this->bankLines([['2027-05-07', -10000], ['2027-05-07', 10000], ['2027-05-07', -9999], ['2027-05-04', -10000], ['2027-05-08', -10000]]);

        $this->assertChangesNothing(['recorded_wrong_way'], fn () => $this->bankReturns($in, $payment), 'is money in. A payment is returned by a line of money out.');
        $this->assertChangesNothing(['return_amount_differs'], fn () => $this->bankReturns($less, $payment), "The bank's line of May 7, 2027 is for \$99.99, and payment {$payment->id} is of \$100.00.");
        $this->assertChangesNothing(['return_not_deposited'], fn () => $this->bankReturns($back, $waiting), 'is in no deposit that stands');
        $this->assertChangesNothing(['return_of_another_account'], fn () => $this->bankReturns($back, $elsewhere), "Payment {$elsewhere->id} went into 1020 ");
        $this->assertChangesNothing(['return_of_another_account'], fn () => $this->bankReturns($back, $straight), "Payment {$straight->id} went into 1020 ");
        $this->assertChangesNothing(['return_before_deposit'], fn () => $this->bankReturns($early, $payment), 'is in deposit 1 of May 5, 2027, after the bank\'s line of May 4, 2027.');
        $this->assertChangesNothing(['line_changed'], fn () => $this->bankReturns($back, $payment, 1));

        // The line in a match already, for another payment and for the same.
        $match = $this->makeMatch($this->matchForm([$back], [$this->moneyLine('2027-05-07', -10000)]));
        $this->assertChangesNothing(['bank_line_matched'], fn () => $this->bankReturns($back, $payment));
        $this->takeOff($match, null);
        $this->assertChangesNothing(['line_changed'], fn () => $this->bankReturns($back, $payment));

        // The line's form answers with what it made, though another payment is picked by now.
        $made = $this->bankReturns($back, $payment, 1);
        $before = $this->digestOfTheBank();
        $this->assertSame([$made->id, $before], [$this->bankReturns($back, $waiting, 1)->id, $this->digestOfTheBank()]);
        $this->assertChangesNothing(['already_void'], fn () => $this->bankReturns($later, $payment));
        $this->assertTheBooksHold();
    }

    /** The void's own refusals still hold: a date before the payment, or in closed books, and what it paid since. */
    public function test_the_refusals_of_a_payments_void_still_apply(): void
    {
        app(BankStarts::class)->takeOff((int) DB::table('bank_starts')->max('id'), 'An earlier one');
        $payment = $this->payment(4200, '2027-05-05', '1010');
        $this->giveStart($this->startForm(['start_date' => '2026-11-30']), 'earlier');
        [$closed, $before, $on] = $this->bankLines([['2026-12-20', -4200], ['2027-05-04', -4200], ['2027-05-06', -4200]]);
        $this->assertChangesNothing(['void_before_document_date'], fn () => $this->bankReturns($before, $payment));
        $this->assertChangesNothing(['date_in_closed_books', 'void_before_document_date'], fn () => $this->bankReturns($closed, $payment));

        // Its credit was refunded since: voiding it would leave the customer below zero.
        [$refunded] = $this->bankLines([['2027-05-06', -4200, 'REFUND']]);
        $refund = $this->documentOf(app(BankRecordings::class)->record($refunded, RecordAs::CustomerRefund, ['contact_id' => $payment->contact_id, 'method' => 'other'], 0));
        $this->assertChangesNothing(['credit_below_zero'], fn () => $this->bankReturns($on, $payment));
        $this->assertSame([false, false], [ReturnedPayments::isReturning($payment->id), ReturnedPayments::isTakingBack($payment->entry_id)], 'the pass ends with the void, refused or not');
        $this->takeOff(BankMatch::query()->sole());
        $this->voidAny($refund, '2027-05-06');
        $this->assertSame('returned', $this->bankReturns($on, $payment)->made);
        $this->assertTheBooksHold();
    }

    /** The pass is for the one payment, and only while its void is written: another's void at that moment is refused as ever. */
    public function test_the_pass_is_for_one_payment_and_no_longer_than_its_void(): void
    {
        [$payment, $other] = [$this->payment(code: '1010'), $this->payment(300, code: '1010')];
        [$in, $inToo, $back] = $this->bankLines([['2027-05-04', 10000], ['2027-05-04', 300], ['2027-05-07', -10000]]);
        $this->makeMatch($this->matchForm([$in], [$this->lineOn($payment->entry_id)]));
        $this->makeMatch($this->matchForm([$inToo], [$this->lineOn($other->entry_id)]));
        $seen = [];
        LedgerEntry::created(function () use ($payment, $other, &$seen): void {
            $seen[] = [ReturnedPayments::isReturning($payment->id), ReturnedPayments::isTakingBack($payment->entry_id), ReturnedPayments::isReturning($other->id), ReturnedPayments::isTakingBack($other->entry_id)];
        });
        $this->bankReturns($back, $payment);
        $this->assertSame([[true, true, false, false]], $seen);
        $this->assertFalse(ReturnedPayments::isReturning($payment->id));
        $this->assertChangesNothing(['entry_matched'], fn () => $this->voidPayment($other));
    }

    public function test_it_joins_the_callers_transaction(): void
    {
        $payment = $this->payment();
        $this->deposit($this->depositForm([$payment]));
        [$back] = $this->bankLines([['2027-05-07', -10000]]);
        $before = $this->digestOfTheBank();

        try {
            DB::transaction(function () use ($back, $payment): void {
                $this->assertTrue($this->bankReturns($back, $payment)->wasRecentlyCreated);

                throw new RuntimeException('The caller changed its mind.');
            });
        } catch (RuntimeException) {
        }

        $this->assertSame($before, $this->digestOfTheBank());
        $this->assertTrue($this->bankReturns($back, $payment)->wasRecentlyCreated);
    }
}
