<?php

namespace Tests\Feature\Bills;

use App\Banking\BankMatches;
use App\Bills\BillPayments;
use App\Bills\BillVoids;
use App\Bills\VendorCredits;
use App\History\Action;
use App\Ledger\Balances;
use App\Ledger\EntrySources;
use App\Ledger\Lock;
use App\Ledger\Reasons;
use App\Ledger\Reversal;
use App\Models\BillApplication;
use App\Models\BillPayment;
use App\Models\Contact;
use App\Models\HistoryEntry;
use App\Models\LedgerEntry;
use App\Models\LedgerLine;
use App\Models\VendorBill;
use App\Models\VendorCredit;
use App\Models\VendorCreditRefund;
use InvalidArgumentException;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\MatchesBankLines;
use Tests\Support\RecordsBills;
use Tests\TestCase;

/**
 * Voids of what settles bills (App\Bills\BillVoids): a payment, a vendor's
 * credit and a refund of one, in the style of BillVoidsTest, whose bill is
 * here held back by real ones. What a void writes, posts and takes off bills;
 * its refusals, the bank's among them; once only; that no other way reverses
 * the entry; and "Void and copy" of a payment and of a credit.
 */
class SettlementVoidsTest extends TestCase
{
    use MatchesBankLines, RecordsBills {
        RecordsBills::rowsWritten insteadof MatchesBankLines;
    }
    use RunsOnEngines;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startBillBooks();
    }

    /** @return array<int, int> */
    private function balances(string $date): array
    {
        return array_filter(array_map(static fn ($balance): int => $balance->minor(), app(Balances::class)->asOf($date)));
    }

    public function test_a_payments_void_owes_its_bills_again_from_its_date(): void
    {
        [$one, $two] = [$this->recordBill($this->billForm(['bill_date' => '2027-05-04']), 'one'), $this->recordBill($this->billForm(['bill_date' => '2027-05-04']), 'two')];
        $before = $this->balances('2027-05-31');
        $payment = $this->payBills($this->billPaymentForm(['payment_date' => '2027-05-06', 'amount_minor' => 9000, 'keep_credit' => true], [[$one, 5000], [$two, 2000]]), 'pay');
        $this->useOn($payment, $two, 1500, 'use', '2027-05-08');
        $void = $this->voidIt($payment, '2027-05-12', ' Paid from savings ');

        $this->assertSame(['bill_payment', $payment->id, 'Paid from savings', md5('void Bill payment 1')], [$void->document_type, $void->document_id, $void->reason, $void->request_key]);
        $reversal = LedgerEntry::query()->findOrFail($void->reversal_entry_id);
        $this->assertSame(['reversal', $payment->entry_id, 'Void of Bill payment 1: Paid from savings'], [$reversal->kind, $reversal->reverses_entry_id, $reversal->memo]);
        $this->assertSame($before, $this->balances('2027-05-31'), 'the books are as if it had not been paid');

        // Each application, its own form's and the later use, is taken off by a row of the void's.
        $rows = BillApplication::query()->whereNotNull('releases_application_id')->orderBy('id')->get();
        $this->assertSame([[1, -5000, 1], [2, -2000, 2], [3, -1500, 3]], $rows->map(static fn (BillApplication $row): array => [$row->releases_application_id, $row->amount_minor, $row->line_no])->all());
        $this->assertSame([['Paid from savings'], ['2027-05-12'], [$void->request_key]], [$rows->pluck('reason')->unique()->all(), $rows->map(static fn (BillApplication $row): string => substr((string) $row->applied_date, 0, 10))->unique()->all(), $rows->pluck('request_key')->unique()->all()]);
        $this->assertSame([0, 1500, 500], [$this->owed($one, '2027-05-11'), $this->owed($two, '2027-05-11'), $this->left($payment, '2027-05-11')]);
        $this->assertSame([5000, 5000, 0], [$this->owed($one, '2027-05-12'), $this->owed($two, '2027-05-12'), $this->left($payment, '2027-05-12')]);
        $history = HistoryEntry::query()->where('action', Action::BILL_PAYMENT_VOIDED)->where('subject_type', 'bill_payment')->where('subject_id', $payment->id)->sole();
        $this->assertCount(3, $history->new_values['taken_off']);
        $this->assertTheBooksCheck();
    }

    public function test_a_long_reason_is_cut_only_on_the_rows_that_take_off(): void
    {
        $bill = $this->recordBill($this->billForm(), 'bill');
        $payment = $this->payBills($this->billPaymentForm([], [[$bill, 5000]]), 'pay');
        $void = $this->voidIt($payment, reason: str_repeat('é', 500));
        $this->assertSame([500, 200], [mb_strlen($void->reason), mb_strlen((string) BillApplication::query()->whereNotNull('releases_application_id')->sole()->reason)]);
    }

    public function test_what_was_taken_off_before_is_not_taken_off_again(): void
    {
        $bill = $this->recordBill($this->billForm(), 'bill');
        $payment = $this->payBills($this->billPaymentForm([], [[$bill, 5000]]), 'pay');
        $this->takeOff(BillApplication::query()->sole());
        $this->voidIt($payment);
        $this->assertSame([2, 5000], [BillApplication::query()->count(), $this->owed($bill)]);
        $this->assertTheBooksCheck();
    }

    public function test_a_credits_void_takes_it_off_the_bill_it_was_for_and_others(): void
    {
        [$one, $two] = [$this->recordBill($this->billForm(['total_minor' => 1500]), 'one'), $this->recordBill($this->billForm(), 'two')];
        $this->payBills($this->billPaymentForm(['amount_minor' => 1000], [[$one, 1000]]), 'pay');
        $credit = $this->recordCredit($this->creditForm(['vendor_bill_id' => $one->id, 'total_minor' => 1500]), 'credit');
        $this->useOn($credit, $two, 700, 'use');
        $this->assertSame([0, 4300, 300], [$this->owed($one), $this->owed($two), $this->left($credit)]);
        $this->voidIt($credit);
        $this->assertSame([500, 5000, 0], [$this->owed($one), $this->owed($two), $this->left($credit)]);
        $this->assertSame(1, HistoryEntry::query()->where('action', Action::VENDOR_CREDIT_VOIDED)->where('subject_type', 'vendor_credit')->where('subject_id', $credit->id)->count());
        $this->assertTheBooksCheck();
    }

    public function test_what_was_refunded_is_voided_after_the_refund_and_not_before_it(): void
    {
        $credit = $this->recordCredit($this->creditForm(['credit_date' => '2027-05-04']), 'credit');
        $payment = $this->payBills($this->billPaymentForm(['payment_date' => '2027-05-04', 'keep_credit' => true]), 'in advance');
        $refund = $this->refundCredit($this->creditRefundForm([[$credit, 1000], [$payment, 500]], ['refund_date' => '2027-05-06']), 'refund');

        foreach ([$credit, $payment] as $source) {
            $refused = $this->assertRefusedFor([Reasons::CREDIT_WAS_REFUNDED], fn () => $this->voidIt($source));
            $this->assertStringContainsString("The vendor paid back some of {$source->label()}: Credit refund 1 (", $refused->getMessage());
        }

        $void = $this->voidIt($refund, '2027-05-08');
        $this->assertSame('vendor_credit_refund', $void->document_type);
        $this->assertSame([1000, 2000], [$this->left($credit, '2027-05-07'), $this->left($credit, '2027-05-08')], 'given back from the void\'s date');
        $this->assertSame(1, HistoryEntry::query()->where('action', Action::VENDOR_CREDIT_REFUND_VOIDED)->where('subject_type', 'vendor_credit_refund')->count());

        foreach ([$credit, $payment] as $source) {
            $this->assertRefusedFor([Reasons::VOID_BEFORE_REFUND_VOID], fn () => $this->voidIt($source, '2027-05-07'));
            $this->voidIt($source, '2027-05-08');
        }

        $this->assertTheBooksCheck();
    }

    public function test_a_refunds_void_is_not_dated_by_what_its_credit_did_since(): void
    {
        $credit = $this->recordCredit($this->creditForm(), 'credit');
        $refund = $this->refundCredit($this->creditRefundForm([[$credit, 1000]]), 'refund');
        $this->useOn($credit, $this->recordBill($this->billForm(), 'bill'), 1000, 'use', '2027-05-14');
        $this->voidIt($refund, '2027-05-12');
        $this->assertSame([1000 + 1000, 1000], [$this->left($credit, '2027-05-12'), $this->left($credit, '2027-05-14')]);
        $this->assertTheBooksCheck();
    }

    public function test_every_other_refusal_writes_nothing_and_is_said_before_it(): void
    {
        $bill = $this->recordBill($this->billForm(['bill_date' => '2027-05-04']), 'bill');
        $payment = $this->payBills($this->billPaymentForm(['payment_date' => '2027-05-06', 'keep_credit' => true]), 'pay');
        $credit = $this->recordCredit($this->creditForm(['credit_date' => '2027-05-06']), 'credit');
        $refund = $this->refundCredit($this->creditRefundForm([[$this->recordCredit($this->creditForm(['credit_date' => '2027-05-06']), 'another'), 100]], ['refund_date' => '2027-05-06']), 'refund');
        $carriedIn = $this->carryInACredit();
        $this->useOn($payment, $bill, 100, 'use one', '2027-05-08');
        $this->useOn($credit, $bill, 100, 'use two', '2027-05-08');
        $cases = [
            'no reason' => ['2027-05-10', ' ', ['reason_required'], ['reason_required']],
            'a long one' => ['2027-05-10', str_repeat('x', 501), ['too_long'], ['too_long']],
            'before the document' => ['2027-05-05', 'Wrong', ['void_before_document_date'], ['void_before_document_date']],
            'in closed books' => ['2026-12-31', 'Wrong', ['date_in_closed_books', 'void_before_document_date'], ['date_in_closed_books', 'void_before_document_date']],
            'before what was applied' => ['2027-05-07', 'Wrong', ['void_before_application'], null],
        ];

        foreach ($cases as $what => [$date, $reason, $reasons, $ofTheRefund]) {
            foreach ([[$payment, $reasons], [$credit, $reasons], [$refund, $ofTheRefund]] as [$document, $because]) {
                if ($because !== null) {
                    $this->assertRefusedFor($because, fn () => $this->voidIt($document, $date, $reason), "{$document->label()}: {$what}");
                    $this->assertSame($because, array_column(app(BillVoids::class)->refusalsOn($document, $date, $reason), 'reason'), "{$document->label()}: {$what}");
                }
            }
        }

        $this->assertSame([], app(BillVoids::class)->refusalsOn($payment, '2027-05-08'));
        $this->assertRefusedFor([Reasons::CARRIED_IN_ITEM], fn () => $this->voidIt($carriedIn));
    }

    public function test_a_bill_is_not_voided_until_what_is_on_it_is_taken_off_or_voided(): void
    {
        $bill = $this->recordBill($this->billForm(), 'bill');
        $credit = $this->recordCredit($this->creditForm(['vendor_bill_id' => $bill->id]), 'credit');
        $payment = $this->payBills($this->billPaymentForm(['amount_minor' => 3000], [[$bill, 3000]]), 'pay');
        $refused = $this->assertRefusedFor(['bill_has_applications'], fn () => $this->voidIt($bill));
        $this->assertStringContainsString('Vendor credit 1 ($20.00) and Bill payment 1 ($30.00) are applied to Bill 1. Take them off or void them first', $refused->getMessage());

        $this->voidIt($payment);
        $this->assertRefusedFor(['bill_has_applications'], fn () => $this->voidIt($bill));
        $this->takeOff(BillApplication::query()->where('from_type', 'credit')->sole());
        // The credit still names the bill, and no longer stands in the way.
        $this->voidIt($bill);
        $this->assertSame([$bill->id, 2000, 0], [$credit->vendor_bill_id, $this->left($credit), $this->owed($bill)]);
        $this->assertTheBooksCheck();
    }

    public function test_each_is_voided_once(): void
    {
        $documents = [
            $this->payBills($this->billPaymentForm(['keep_credit' => true]), 'pay'),
            $this->recordCredit($this->creditForm(), 'credit'),
            $this->refundCredit($this->creditRefundForm([[$this->recordCredit($this->creditForm(), 'another'), 100]]), 'refund'),
        ];

        foreach ($documents as $document) {
            $first = $this->voidIt($document, key: "form {$document->label()}");
            $before = $this->rowsWritten();

            foreach (["form {$document->label()}", "another form {$document->label()}"] as $key) {
                $again = $this->voidIt($document, key: $key);
                $this->assertSame([$first->id, false], [$again->id, $again->wasRecentlyCreated], $key);
            }

            $refused = $this->assertRefusedFor(['already_void'], fn () => $this->voidIt($document, reason: 'Another reason', key: 'other'));
            $this->assertSame($first->reversal_entry_id, $refused->existing()?->id);
            $this->assertSame($before, $this->rowsWritten());
        }

        // One form's key voids one document, though both have the id 1.
        $this->expectException(InvalidArgumentException::class);
        $this->voidIt($documents[1], key: "form {$documents[0]->label()}");
    }

    public function test_only_the_documents_own_void_reverses_its_entry_and_the_journal_names_it(): void
    {
        $documents = [
            'bill payment' => $this->payBills($this->billPaymentForm(['keep_credit' => true]), 'pay'),
            'vendor credit' => $credit = $this->recordCredit($this->creditForm(), 'credit'),
            'credit refund' => $this->refundCredit($this->creditRefundForm([[$credit, 100]]), 'refund'),
        ];

        foreach (array_reverse($documents) as $word => $document) {
            $refused = $this->assertRefusedFor([Reasons::ENTRY_FROM_DOCUMENT], static fn () => app(Reversal::class)->reverse((int) $document->entry_id, '2027-05-10', 'By hand'));
            $this->assertStringContainsString("was posted by {$word} 1, so it is corrected from the document: void it there.", $refused->getMessage());
            $void = $this->voidIt($document);
            $this->assertFalse(BillVoids::isVoiding((int) $document->entry_id));
            $named = app(EntrySources::class)->describe(LedgerEntry::query()->whereKey([$document->entry_id, $void->reversal_entry_id])->orderBy('id')->get());
            $this->assertSame([['', $document->label(), $word], ['Void of', $document->label(), $word]], array_values(array_map(static fn (array $of): array => [$of['before'], $of['name'], $of['kind']], $named)));
        }
    }

    public function test_what_the_bank_has_is_not_voided(): void
    {
        $this->giveStart($this->startForm(['start_date' => '2027-05-04']), 'start');
        $credit = $this->recordCredit($this->creditForm(), 'credit');
        $documents = [[$this->payBills($this->billPaymentForm(['keep_credit' => true]), 'pay'), -5000], [$this->refundCredit($this->creditRefundForm([[$credit, 2000]]), 'refund'), 2000]];

        foreach ($documents as [$document, $amount]) {
            [$line] = $this->bankLines([['2027-05-10', $amount]]);
            $money = LedgerLine::query()->where('entry_id', $document->entry_id)->where('account_id', $this->accountId('1010'))->sole();
            // Matched by hand: "Record as" a bill payment is the bills plan's order step 7.
            $match = $this->makeMatch($this->matchForm([$line], [$money]), "match {$document->label()}");
            $this->assertRefusedFor([Reasons::ENTRY_MATCHED], fn () => $this->voidIt($document));
            $this->assertSame([Reasons::ENTRY_MATCHED], array_column(app(BillVoids::class)->refusalsOn($document, '2027-05-10'), 'reason'));
            app(BankMatches::class)->takeOff($match, 'The wrong line');
            $this->voidIt($document);
        }

        $this->assertTheBooksCheck();
    }

    public function test_void_and_copy_of_a_payment_pays_the_bills_its_form_paid(): void
    {
        [$one, $two] = [$this->recordBill($this->billForm(), 'one'), $this->recordBill($this->billForm(), 'two')];
        $wrong = $this->payBills($this->billPaymentForm(['amount_minor' => 11000, 'account_id' => $this->accountId('1020'), 'reference' => '1301', 'memo' => 'May', 'keep_credit' => true], [[$one, 5000], [$two, 4000]]), 'wrong');
        // Neither what another form used of its rest, nor what was taken off before, is on the copy's.
        $this->useOn($wrong, $two, 500, 'use');
        $this->takeOff(BillApplication::query()->where('vendor_bill_id', $one->id)->sole());
        $made = app(BillVoids::class)->voidAndCopy($wrong, null, 'Paid from checking', md5('void'));

        $this->assertSame([
            'copied_from_bill_payment_id' => $wrong->id, 'contact_id' => $this->vendor()->id, 'payment_date' => '2027-05-10', 'account_id' => $this->accountId('1020'), 'amount_minor' => 11000, 'method' => 'check',
            'reference' => '1301', 'memo' => 'May', 'applications' => [['vendor_bill_id' => $two->id, 'amount_minor' => 4000]], 'keep_credit' => true,
        ], $made->form);
        $this->assertSame($made->form, app(BillVoids::class)->voidAndCopy($wrong, null, 'Paid from checking', md5('void'))->form, 'asked for again');

        $copy = app(BillPayments::class)->record(['account_id' => $this->accountId('1010')] + $made->form, md5('copy'));
        $this->assertSame([$wrong->id, 1000, 7000], [$copy->copied_from_bill_payment_id, $this->owed($two), $this->left($copy)]);
        $this->assertFalse($this->copyFormOf($this->payBills($this->billPaymentForm(['amount_minor' => 5000], [[$one, 5000]]), 'exact'))['keep_credit']);
        $this->assertTheBooksCheck();
    }

    public function test_void_and_copy_of_a_credit_is_for_the_same_bill(): void
    {
        $bill = $this->recordBill($this->billForm(), 'bill');
        $wrong = $this->recordCredit($this->creditForm(['number' => 'KC-1', 'vendor_bill_id' => $bill->id, 'memo' => 'Sent back'], [['5010', 2500, 'Strings'], ['5010', -500, null]]), 'wrong');
        $form = app(BillVoids::class)->voidAndCopy($wrong, null, 'The wrong account', md5('void'))->form;
        $this->assertSame([
            'copied_from_vendor_credit_id' => $wrong->id, 'credit_date' => '2027-05-10', 'vendor_bill_id' => $bill->id, 'contact_id' => $this->vendor()->id, 'number' => 'KC-1', 'total_minor' => 2000, 'memo' => 'Sent back',
            'lines' => [['account_id' => $this->accountId('5010'), 'amount_minor' => 2500, 'memo' => 'Strings'], ['account_id' => $this->accountId('5010'), 'amount_minor' => -500, 'memo' => null]],
        ], $form);
        $copy = app(VendorCredits::class)->record($form, md5('copy'));
        $this->assertSame([$wrong->id, 3000], [$copy->copied_from_vendor_credit_id, $this->owed($bill)]);
        $this->assertTheBooksCheck();

        $this->expectException(InvalidArgumentException::class);
        app(BillVoids::class)->copyForm($this->carryInACredit());
    }

    public function test_a_copy_of_what_stood_on_a_bill_until_a_later_void_is_dated_that_void_and_goes_on_the_bill(): void
    {
        [$one, $two] = [$this->recordBill($this->billForm(['bill_date' => '2027-05-01']), 'one'), $this->recordBill($this->billForm(['bill_date' => '2027-05-01']), 'two')];
        $payment = $this->payBills($this->billPaymentForm(['payment_date' => '2027-05-03', 'account_id' => $this->accountId('1020')], [[$one, 5000]]), 'payment');
        $credit = $this->recordCredit($this->creditForm(['credit_date' => '2027-05-03', 'vendor_bill_id' => $two->id, 'total_minor' => 5000]), 'credit');
        $rest = $this->payBills($this->billPaymentForm(['payment_date' => '2027-05-03', 'amount_minor' => 900, 'keep_credit' => true]), 'rest');
        [$paid, $credited, $kept] = array_map(fn (BillPayment|VendorCredit $of): array => app(BillVoids::class)->voidAndCopy($of, '2027-05-07', 'The wrong amount', md5("void {$of->label()}"))->form, [$payment, $credit, $rest]);

        // Until May 7 the voided ones are on the two bills. What was on no bill keeps its date.
        $this->assertSame(['2027-05-07', '2027-05-07', '2027-05-03'], [$paid['payment_date'], $credited['credit_date'], $kept['payment_date']]);
        $this->payBills($paid, 'payment again');
        $this->recordCredit($credited, 'credit again');
        $this->payBills($kept, 'rest again');
        $this->assertSame([0, 0, 0, 0], [$this->owed($one, '2027-05-06'), $this->owed($one, '2027-05-07'), $this->owed($two, '2027-05-06'), $this->owed($two, '2027-05-07')]);
        $this->assertTheBooksCheck();
    }

    public function test_a_copy_of_a_closed_months_is_of_today(): void
    {
        $payment = $this->payBills($this->billPaymentForm(['keep_credit' => true]), 'pay');
        $credit = $this->recordCredit($this->creditForm(), 'credit');
        $this->travelTo('2027-06-08 12:00:00');
        app(Lock::class)->close('2027-05-31');
        $this->assertSame(['2027-06-08', '2027-06-08'], [$this->copyFormOf($payment)['payment_date'], $this->copyFormOf($credit)['credit_date']]);
        // And each is voided in the open books.
        $this->voidIt($payment, null);
        $this->voidIt($credit, null);
        $this->assertTheBooksCheck();
    }

    /** @return array<string, mixed> */
    private function copyFormOf(VendorBill|BillPayment|VendorCredit $document): array
    {
        return app(BillVoids::class)->copyForm($document);
    }

    public function test_a_retired_vendors_are_voided_too(): void
    {
        $credit = $this->recordCredit($this->creditForm(), 'credit');
        $refund = $this->refundCredit($this->creditRefundForm([[$credit, 2000]]), 'refund');
        Contact::query()->whereKey($this->vendor()->id)->update(['retired_at' => '2027-05-10 12:00:00']);
        $this->voidIt($refund);
        $this->voidIt($credit);
        $this->assertSame([1, 0], [VendorCreditRefund::query()->count(), $this->left($credit)]);
        $this->assertTheBooksCheck();
    }
}
