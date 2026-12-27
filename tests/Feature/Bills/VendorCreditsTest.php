<?php

namespace Tests\Feature\Bills;

use App\Bills\BillVoids;
use App\Bills\PayablesSettings;
use App\Bills\VendorCredits;
use App\Expenses\Receipts;
use App\History\Action;
use App\Ledger\Reasons;
use App\Models\BillApplication;
use App\Models\Contact;
use App\Models\HistoryEntry;
use App\Models\LedgerAccount;
use App\Models\LedgerEntry;
use App\Models\VendorCredit;
use LogicException;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\MakesReceiptFiles;
use Tests\Support\RecordsBills;
use Tests\TestCase;

/**
 * A vendor's credits (App\Bills\VendorCredits), in the style of BillsTest:
 * what one writes and posts, for a bill (applied at once, up to what the bill
 * is owed) and for none; every refusal; once only; and its files. Its void and
 * its copy are SettlementVoidsTest's, its uses CreditUsesTest's.
 */
class VendorCreditsTest extends TestCase
{
    use MakesReceiptFiles;
    use RecordsBills;
    use RunsOnEngines;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startBillBooks();
    }

    public function test_a_credit_for_a_bill_posts_the_bill_turned_around_and_is_applied_at_once(): void
    {
        $bill = $this->recordBill($this->billForm(['bill_date' => '2027-05-04', 'total_minor' => 31240]), 'bill');
        $form = $this->creditForm(['number' => ' KC-0551 ', 'credit_date' => '2027-05-08', 'vendor_bill_id' => $bill->id, 'total_minor' => 4680, 'memo' => 'Strings sent back'], [['5010', 5000, 'Strings'], ['5010', -320, 'A discount taken back']]);
        $credit = $this->recordCredit($form, 'credit')->refresh();

        $vendor = $this->vendor()->id;
        $this->assertSame([VendorCredit::KIND_VENDOR_CREDIT, $vendor, 'KC-0551', '2027-05-08', $bill->id, 4680, 'Strings sent back', md5('credit')], [
            $credit->kind, $credit->contact_id, $credit->number, substr((string) $credit->credit_date, 0, 10), $credit->vendor_bill_id, $credit->total_minor, $credit->memo, $credit->request_key,
        ]);
        $entry = LedgerEntry::query()->findOrFail($credit->entry_id);
        $this->assertSame(['vendor_credit', 'vendor_credit', 1, 'recorded', 'Vendor credit 1, Keyline Parts Supply'], [$entry->kind, $entry->source_type, $entry->source_id, $entry->source_event, $entry->memo]);
        $this->assertSame([['2100', 4680, $vendor, null], ['5010', -5000, $vendor, 'Strings'], ['5010', 320, $vendor, 'A discount taken back']], $this->postedLines($entry->id));
        $row = BillApplication::query()->sole();
        $this->assertSame([$bill->id, 'credit', 1, 4680, '2027-05-08', md5('credit'), 1], [$row->vendor_bill_id, $row->from_type, $row->from_id, $row->amount_minor, substr((string) $row->applied_date, 0, 10), $row->request_key, $row->line_no]);
        $this->assertSame([26560, 0], [$this->owed($bill), $this->left($credit)]);
        $this->assertSame(1, HistoryEntry::query()->where('action', Action::VENDOR_CREDIT_RECORDED)->where('subject_type', 'vendor_credit')->where('subject_id', 1)->count());
        $this->assertTheBooksCheck();
    }

    public function test_what_its_bill_is_no_longer_owed_is_left_of_it(): void
    {
        $paid = $this->recordBill($this->billForm(), 'paid');
        $this->payBills($this->billPaymentForm([], [[$paid, 5000]]), 'pay');
        $whole = $this->recordCredit($this->creditForm(['vendor_bill_id' => $paid->id]), 'whole');
        $this->assertSame([2000, 0], [$this->left($whole), BillApplication::query()->where('from_type', 'credit')->count()], 'nothing is applied, and no row says so');

        $part = $this->recordBill($this->billForm(), 'part');
        // Paid tomorrow: today's credit takes only what tomorrow leaves.
        $this->payBills($this->billPaymentForm(['payment_date' => '2027-05-11', 'amount_minor' => 4000], [[$part, 4000]]), 'tomorrow');
        $some = $this->recordCredit($this->creditForm(['vendor_bill_id' => $part->id]), 'some');
        $this->assertSame([1000, 4000, 0], [$this->left($some), $this->owed($part), $this->owed($part, '2027-05-11')]);

        $none = $this->recordCredit($this->creditForm(), 'for none');
        $this->assertSame([2000, null], [$this->left($none), $none->vendor_bill_id]);
        $this->assertTheBooksCheck();
    }

    public function test_the_credits_for_a_bill_never_come_to_more_than_it(): void
    {
        $bill = $this->recordBill($this->billForm(), 'bill');
        $credit = fn (int $amount, string $key): VendorCredit => $this->recordCredit($this->creditForm(['vendor_bill_id' => $bill->id, 'total_minor' => $amount]), $key);
        $refused = $this->assertRefusedFor([Reasons::CREDIT_OVER_BILL], static fn () => $credit(5001, 'alone'));
        $this->assertStringContainsString('The credit is $0.01 more than Bill 1, which is of $50.00.', $refused->getMessage());
        $first = $credit(3000, 'first');
        $refused = $this->assertRefusedFor([Reasons::CREDIT_OVER_BILL], static fn () => $credit(2001, 'over'));
        $this->assertStringContainsString('With Vendor credit 1, the credits for Bill 1 would come to $50.01, $0.01 more than the bill of $50.00.', $refused->getMessage());
        $credit(2000, 'second');

        // A void one is not counted.
        $this->voidIt($first);
        $credit(3000, 'instead');
        $this->assertSame(0, $this->owed($bill));
        $this->assertTheBooksCheck();
    }

    public function test_a_credit_for_a_bill_carried_in_and_one_of_a_retired_vendor_are_recorded(): void
    {
        $old = $this->carryInABill();
        Contact::query()->whereKey($this->vendor()->id)->update(['retired_at' => '2027-05-10 12:00:00']);
        $this->recordCredit($this->creditForm(['vendor_bill_id' => $old->id]), 'credit');
        $this->assertSame(6000, $this->owed($old));

        $lodge = $this->customerOnly();
        $this->recordCredit($this->creditForm(['contact_id' => $lodge->id]), 'a rebate');
        $this->assertTrue(Contact::query()->findOrFail($lodge->id)->is_vendor);
        $this->assertTheBooksCheck();
    }

    public function test_the_same_form_sent_twice_is_one_credit_and_a_carried_in_credits_key_is_a_fault(): void
    {
        $bill = $this->recordBill($this->billForm(), 'bill');
        $form = $this->creditForm(['vendor_bill_id' => $bill->id]);
        $first = $this->recordCredit($form, 'form');
        $before = $this->rowsWritten();

        foreach ([$form, []] as $again) {
            $credit = $this->recordCredit($again, 'form');
            $this->assertSame([$first->id, false], [$credit->id, $credit->wasRecentlyCreated]);
        }

        $this->assertSame($before, $this->rowsWritten());
        $this->carryInACredit();

        foreach ([fn () => $this->recordCredit($form, 'carried in credit'), fn () => $this->carryInACredit([], 'form')] as $write) {
            try {
                $write();
                $this->fail('A key of another kind of credit is a fault.');
            } catch (LogicException $fault) {
                $this->assertStringContainsString('used by another kind of credit', $fault->getMessage());
            }
        }
    }

    public function test_every_refusal_writes_nothing(): void
    {
        $bill = $this->recordBill($this->billForm(['bill_date' => '2027-05-06']), 'bill');
        $other = $this->recordBill($this->billForm(['contact_id' => $this->vendor('Corliss Fuel and Auto')->id]), 'other');
        $void = $this->recordBill($this->billForm(), 'void');
        $this->voidIt($void);
        $carriedIn = $this->carryInACredit();
        $standing = $this->recordCredit($this->creditForm(), 'standing');
        $cases = [
            'no vendor' => [['contact_id' => null, 'vendor_bill_id' => $bill->id], null, ['vendor_required']],
            'a date that is not one' => [['credit_date' => 'soon', 'vendor_bill_id' => $bill->id], null, ['date_invalid']],
            'before the start date' => [['credit_date' => '2027-04-30'], null, ['before_payables_start']],
            'in closed books' => [['credit_date' => '2026-12-31'], null, ['before_payables_start', 'date_in_closed_books']],
            'a bill that is not there' => [['vendor_bill_id' => 99999], null, ['bill_other_vendor']],
            'another vendor\'s bill' => [['vendor_bill_id' => $other->id], null, ['bill_other_vendor']],
            'a void bill' => [['vendor_bill_id' => $void->id], null, ['bill_void']],
            'before its bill' => [['vendor_bill_id' => $bill->id, 'credit_date' => '2027-05-05'], null, ['application_before_document_date']],
            'a long number and memo' => [['number' => str_repeat('9', 101), 'memo' => str_repeat('m', 501)], null, ['too_long', 'too_long']],
            'of nothing' => [['total_minor' => 0], [['5010', 100]], ['amount_not_above_zero']],
            'a line on payables' => [[], [['2100', 2000]], ['account_not_allowed_on_bill']],
            'a line on checking' => [[], [['1010', 2000]], ['account_not_allowed_on_bill']],
            'no line' => [[], [], ['no_lines']],
            'a cent short' => [[], [['5010', 1999]], ['lines_not_equal_amount']],
            'a copy of nothing' => [['copied_from_vendor_credit_id' => 77], null, ['copy_link_not_allowed']],
            'a copy of one that stands' => [['copied_from_vendor_credit_id' => $standing->id], null, ['copy_link_not_allowed']],
            'a copy of one carried in' => [['copied_from_vendor_credit_id' => $carriedIn->id], null, ['copy_link_not_allowed']],
        ];

        foreach ($cases as $what => [$fields, $lines, $reasons]) {
            $this->assertRefusedFor($reasons, fn () => $this->recordCredit($this->creditForm($fields, $lines), $what), $what);
        }

        $refused = $this->assertRefusedFor(['account_not_allowed_on_bill'], fn () => $this->recordCredit($this->creditForm([], [['1010', 2000]]), 'words'));
        $this->assertStringContainsString('A credit\'s line says what the credit is for; money the vendor sends back is recorded as a refund of the credit.', $refused->getMessage());
        $refused = $this->assertRefusedFor(['before_payables_start'], fn () => $this->recordCredit($this->creditForm(['credit_date' => '2027-04-30']), 'words'));
        $this->assertStringEndsWith('Date the credit on or after it.', $refused->getMessage());
    }

    public function test_with_no_start_date_or_no_payables_account_there_is_no_credit(): void
    {
        app(PayablesSettings::class)->setStartDate(null);
        $this->assertRefusedFor([Reasons::NO_PAYABLES_START_DATE], fn () => $this->recordCredit($this->creditForm(), 'no start'));
        app(PayablesSettings::class)->setStartDate('2027-05-01');
        LedgerAccount::query()->where('role', 'payables')->update(['role' => null]);
        $this->assertRefusedFor([Reasons::NO_PAYABLES_ACCOUNT], fn () => $this->recordCredit($this->creditForm(), 'no account'));
    }

    public function test_its_files_are_kept_with_it_added_taken_off_and_kept_by_a_copy(): void
    {
        $files = ['receipts' => [['name' => 'a.pdf', 'bytes' => $this->receiptPdf('a')]]];
        $this->assertRefusedFor(['receipt_kind'], fn () => $this->recordCredit($this->creditForm(['receipts' => [['name' => 'b.pdf', 'bytes' => 'text']]]), 'form'));
        $credit = $this->recordCredit($this->creditForm($files), 'form');
        $receipts = app(Receipts::class);
        $added = $receipts->attach($credit, 'b.pdf', $this->receiptPdf('b'), md5('b'));
        $this->assertSame(['vendor_credit', $credit->id], [$added->document_type, $added->document_id]);
        $this->assertSame(['a.pdf', 'b.pdf'], Receipts::of($credit)->pluck('name')->all());
        $receipts->remove($added, 'Another credit\'s', md5('off'));
        $this->assertSame(['a.pdf'], Receipts::of($credit)->pluck('name')->all());
        $this->assertSame(3, HistoryEntry::query()->where('subject_type', 'vendor_credit')->where('subject_id', $credit->id)->whereIn('action', [Action::RECEIPT_ATTACHED, Action::RECEIPT_REMOVED])->count());

        // One carried in keeps files too.
        $this->assertSame(1, Receipts::of($this->carryInACredit($files))->count());

        $form = app(BillVoids::class)->voidAndCopy($credit, null, 'The wrong account', md5('void'))->form;
        $copy = app(VendorCredits::class)->record(['keep_receipts' => Receipts::of($credit)->modelKeys()] + $form, md5('copy'));
        $this->assertSame([['a.pdf'], ['a.pdf']], [Receipts::of($copy)->pluck('name')->all(), Receipts::of($credit)->pluck('name')->all()]);
        $this->assertTheBooksCheck();
    }
}
