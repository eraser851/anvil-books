<?php

namespace Tests\Feature\Bills;

use App\Bills\Bills;
use App\Bills\BillVoids;
use App\Bills\CarriedIn;
use App\Bills\CarriedInCheck;
use App\Bills\Payables;
use App\Bills\PayablesSettings;
use App\Bills\WhatYouOweReport;
use App\Contacts\Contacts;
use App\History\Action;
use App\Ledger\Lock;
use App\Ledger\Reasons;
use App\Ledger\Reversal;
use App\Models\Contact;
use App\Models\HistoryEntry;
use App\Models\VendorBill;
use App\Models\VendorCredit;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\RecordsBills;
use Tests\TestCase;

/**
 * What was owed before the payables start date (App\Bills\CarriedIn): a
 * carried-in bill and a carried-in vendor credit, what each writes, their
 * refusals, the same form twice, that neither is voided or copied; and the
 * check of them against payables, vendor by vendor (App\Bills\CarriedInCheck).
 */
class CarriedInBillsTest extends TestCase
{
    use RecordsBills;
    use RunsOnEngines;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startBillBooks();
    }

    public function test_a_carried_in_bill_is_a_row_and_a_history_line_and_posts_nothing(): void
    {
        $before = $this->rowsWritten();
        $bill = $this->carryInABill(['number' => ' K-1 ', 'memo' => 'Felts'])->fresh();

        $this->assertSame(
            [1, 'carried_in', $this->vendor()->id, 'K-1', '2027-04-20', '2027-05-20', 8000, 'Felts', null, null, md5('carried in'), auth()->id()],
            [$bill->id, $bill->kind, $bill->contact_id, $bill->number, substr($bill->bill_date, 0, 10), substr($bill->due_date, 0, 10), $bill->total_minor, $bill->memo, $bill->copied_from_vendor_bill_id, $bill->entry_id, $bill->request_key, $bill->recorded_by],
        );
        $this->assertSame(['activity_history' => $before['activity_history'] + 1, 'vendor_bills' => 1], array_diff_assoc($this->rowsWritten(), $before));
        $history = HistoryEntry::query()->where('action', Action::CARRIED_IN_BILL_ADDED)->sole();
        $this->assertSame(['vendor_bill', 1, 8000, '2027-05-20'], [$history->subject_type, $history->subject_id, $history->new_values['total_minor'], $history->new_values['due_date']]);
        $this->assertSame('2027-04-25', substr((string) $this->carryInABill(['number' => null, 'due_date' => '2027-04-25'], 'typed')->fresh()?->due_date, 0, 10), 'a due date typed over the terms');
        $this->assertTheBooksCheck();

        // The next bill recorded takes the next id of the same table.
        $this->assertSame('Bill 3', $this->recordBill($this->billForm(), 'form')->label());
    }

    public function test_a_carried_in_credit_is_a_row_and_a_history_line_and_is_for_no_bill(): void
    {
        $before = $this->rowsWritten();
        $credit = $this->carryInACredit(['memo' => 'Rebate', 'vendor_bill_id' => 1])->fresh();
        $this->assertSame(
            [1, 'carried_in', $this->vendor()->id, 'KC-1', '2027-04-22', null, 2000, 'Rebate', null, md5('carried in credit')],
            [$credit->id, $credit->kind, $credit->contact_id, $credit->number, substr($credit->credit_date, 0, 10), $credit->vendor_bill_id, $credit->total_minor, $credit->memo, $credit->entry_id, $credit->request_key],
        );
        $this->assertSame(['activity_history' => $before['activity_history'] + 1, 'vendor_credits' => 1], array_diff_assoc($this->rowsWritten(), $before));
        $history = HistoryEntry::query()->where('action', Action::CARRIED_IN_VENDOR_CREDIT_ADDED)->sole();
        $this->assertSame(['vendor_credit', 1, 2000], [$history->subject_type, $history->subject_id, $history->new_values['total_minor']]);
        $this->assertTheBooksCheck();
    }

    public function test_every_refusal_writes_nothing(): void
    {
        $both = [
            'no vendor' => [['contact_id' => null], ['vendor_required']],
            'no such vendor' => [['contact_id' => 9999], ['unknown_contact']],
            'on the start date' => [['date' => '2027-05-01'], ['carried_in_not_before_start']],
            'no date' => [['date' => ''], ['date_required']],
            'not a date' => [['date' => 'April'], ['date_invalid']],
            'a long number' => [['number' => str_repeat('9', 101)], ['too_long']],
            'a long memo' => [['memo' => str_repeat('m', 501)], ['too_long']],
            'nothing left' => [['total_minor' => 0], ['amount_not_above_zero']],
            'far too much' => [['total_minor' => 100_000_000_000_000], ['amount_too_large']],
            'several' => [['contact_id' => null, 'date' => '2027-06-01', 'total_minor' => -1], ['vendor_required', 'carried_in_not_before_start', 'amount_not_above_zero']],
        ];

        foreach ($both as $what => [$fields, $reasons]) {
            foreach (['bill_date' => $this->carryInABill(...), 'credit_date' => $this->carryInACredit(...)] as $column => $carryIn) {
                $form = array_diff_key($fields, ['date' => 0]) + (isset($fields['date']) ? [$column => $fields['date']] : []);
                $this->assertRefusedFor($reasons, static fn () => $carryIn($form, $what), "{$what}, {$column}");
            }
        }

        $refused = $this->assertRefusedFor(['carried_in_not_before_start'], fn () => $this->carryInABill(['bill_date' => '2027-05-01']));
        $this->assertSame('Bills start on May 1, 2027: a carried-in bill is from before it, so date it April 30, 2027 or earlier.', $refused->refusals()[0]->sentence);
        $this->assertRefusedFor(['due_before_issue'], fn () => $this->carryInABill(['due_date' => '2027-04-19']));
        $this->assertRefusedFor(['date_invalid'], fn () => $this->carryInABill(['due_date' => 'soon']));
        $this->carryInABill();
        $this->assertRefusedFor(['duplicate_bill_number'], fn () => $this->carryInABill(['number' => 'k-1'], 'again'));
        $this->assertTrue($this->carryInABill(['number' => 'k-1', 'another_bill' => true], 'ticked')->wasRecentlyCreated);
    }

    public function test_nothing_is_carried_in_before_the_start_date_is_set_and_then_it_is_fixed(): void
    {
        app(PayablesSettings::class)->setStartDate(null);
        $this->assertRefusedFor([Reasons::NO_PAYABLES_START_DATE], fn () => $this->carryInABill());
        $this->assertRefusedFor([Reasons::NO_PAYABLES_START_DATE], fn () => $this->carryInACredit());
        app(PayablesSettings::class)->setStartDate('2027-05-01');
        $this->carryInACredit();
        $this->assertRefusedFor([Reasons::START_DATE_FIXED], fn () => app(PayablesSettings::class)->setStartDate(null));
    }

    public function test_closed_books_and_a_retired_vendor_do_not_stand_in_the_way(): void
    {
        $retired = app(Contacts::class)->create(['name' => 'Oldfield Supply', 'is_vendor' => true]);
        app(Contacts::class)->retire($retired);
        $this->travelTo('2027-06-08 12:00:00');
        app(Lock::class)->close('2027-05-31');
        $this->assertTrue($this->carryInABill(['contact_id' => $retired->id, 'bill_date' => '2026-11-30'])->wasRecentlyCreated);
        $this->assertTrue($this->carryInACredit(['contact_id' => $retired->id])->wasRecentlyCreated);

        // A contact that is not a vendor yet becomes one.
        $contact = $this->customerOnly();
        $this->carryInACredit(['contact_id' => $contact->id], 'of a customer');
        $this->assertTrue($contact->fresh()?->is_vendor);
    }

    public function test_the_same_form_twice_gives_one_and_a_key_is_of_one_kind(): void
    {
        [$bill, $credit] = [$this->carryInABill(), $this->carryInACredit()];
        $before = $this->rowsWritten();

        foreach ([$this->carryInABill(), $this->carryInABill(['total_minor' => 1]), $this->carryInACredit(), $this->carryInACredit(['credit_date' => ''])] as $index => $again) {
            $this->assertSame([$index < 2 ? $bill->id : $credit->id, false], [$again->id, $again->wasRecentlyCreated]);
        }

        $this->assertSame($before, $this->rowsWritten());
        $this->recordBill($this->billForm(), 'a bill');
        $this->assertThrows(fn () => $this->carryInABill(key: 'a bill'), LogicException::class);
        VendorCredit::query()->create(['kind' => VendorCredit::KIND_VENDOR_CREDIT, 'contact_id' => $this->vendor()->id, 'credit_date' => '2027-05-10', 'total_minor' => 1, 'entry_id' => 1, 'request_key' => md5('a credit'), 'recorded_at' => '2027-05-10 12:00:00']);
        $this->assertThrows(fn () => $this->carryInACredit(key: 'a credit'), LogicException::class);
        $this->assertThrows(static fn () => app(CarriedIn::class)->credit([], 'short'), InvalidArgumentException::class);
    }

    public function test_a_carried_in_bill_is_not_voided_or_copied(): void
    {
        $bill = $this->carryInABill();
        $refused = $this->assertRefusedFor([Reasons::CARRIED_IN_ITEM], fn () => $this->voidBill($bill));
        $this->assertSame('Bill 1 was carried in: it has no entry in Anvil Books, so there is nothing to void.', $refused->refusals()[0]->sentence);
        $this->assertRefusedFor([Reasons::CARRIED_IN_ITEM], fn () => app(BillVoids::class)->voidAndCopy($bill, null, 'Wrong', md5('void')));
        $this->assertThrows(fn () => app(BillVoids::class)->copyForm($bill), InvalidArgumentException::class);
        $this->assertRefusedFor([Reasons::COPY_LINK_NOT_ALLOWED], fn () => app(Bills::class)->record($this->billForm(['copied_from_vendor_bill_id' => $bill->id]), md5('copy')));
    }

    public function test_the_check_says_what_each_vendors_payables_held_and_what_was_carried_in(): void
    {
        // The small books' own bill of December 2026, kept by journal entry, is still owed to Cedar Lane on April 30.
        $check = app(CarriedInCheck::class);
        $held = -(int) DB::table('ledger_lines')->where('account_id', $this->accountId('2100'))->where('contact_id', $this->vendor('Cedar Lane Properties')->id)->where('entry_date', '<=', '2027-04-30')->sum('amount_minor');
        $this->assertGreaterThan(2000, $held);
        $cedar = $this->vendor('Cedar Lane Properties')->id;
        $row = fn (): array => array_slice($check->byVendor()[$cedar], 2);

        $this->assertSame(['2027-04-30', false], [$check->on(), $check->matches()]);
        $this->assertSame(['carried_in_bills' => 0, 'carried_in_credits' => 0, 'net' => 0, 'payables' => $held, 'difference' => $held], $row());
        $this->assertSame(Contact::query()->where('is_vendor', true)->orderBy('id')->pluck('id')->all(), array_keys($check->byVendor()), 'every vendor, in id order');

        // Too much carried in, then a credit that makes it right.
        $this->carryInABill(['contact_id' => $cedar, 'total_minor' => $held + 2000]);
        $this->assertSame(-2000, $row()['difference']);
        $this->assertStringContainsString('NOTE (carried_in_differs): Cedar Lane Properties', $this->assertTheBooksCheck('a difference is a note, not a fault'));
        $this->carryInACredit(['contact_id' => $cedar]);
        $this->assertSame(['carried_in_bills' => $held + 2000, 'carried_in_credits' => 2000, 'net' => $held, 'payables' => $held, 'difference' => 0], $row());
        $rest = array_filter(array_column($check->byVendor(), 'difference', 'contact_id'));

        foreach ($rest as $contact => $difference) {
            $this->carryInABill(['contact_id' => $contact, 'number' => null, 'total_minor' => $difference], "rest {$contact}");
        }

        $this->assertTrue($check->matches());
        $this->assertStringNotContainsString('carried_in_differs', $this->assertTheBooksCheck());

        // A bill from the start date on is no part of it.
        $this->recordBill($this->billForm(['contact_id' => $cedar]), 'form');
        $this->assertTrue($check->matches());
    }

    public function test_an_old_entry_reversed_after_the_start_date_counts_no_longer_and_a_credit_puts_its_carried_in_bill_right(): void
    {
        $check = app(CarriedInCheck::class);
        $cedar = $this->vendor('Cedar Lane Properties')->id;

        foreach (array_column($check->byVendor(), 'difference', 'contact_id') as $contact => $difference) {
            $difference === 0 ?: $this->carryInABill(['contact_id' => $contact, 'number' => null, 'total_minor' => $difference], "all {$contact}");
        }

        $this->assertTrue($check->matches());
        $before = $check->byVendor()[$cedar]['payables'];
        $entry = DB::table('ledger_lines')->join('ledger_entries', 'ledger_entries.id', '=', 'ledger_lines.entry_id')->where('account_id', $this->accountId('2100'))->where('contact_id', $cedar)
            ->where('kind', 'journal')->whereNotIn('ledger_entries.id', DB::table('ledger_entries')->whereNotNull('reverses_entry_id')->select('reverses_entry_id'))->orderByDesc('ledger_entries.id')->value('ledger_entries.id');
        app(Reversal::class)->reverse((int) $entry, '2027-05-10');
        $gone = $before - $check->byVendor()[$cedar]['payables'];
        $this->assertGreaterThan(0, $gone);
        $this->assertSame(-$gone, $check->byVendor()[$cedar]['difference'], 'the bill is carried in, and what it was for is owed no longer');

        // The check, its note and what you owe say the same: what is carried in is more than payables hold.
        $this->assertStringContainsString('NOTE (carried_in_differs): Cedar Lane Properties', $this->assertTheBooksCheck());
        $owed = app(Payables::class)->owedOn('2027-05-10');
        $this->assertSame([$gone, WhatYouOweReport::CARRIED_IN, [$cedar]], [$owed->differenceMinor, $owed->from, array_column($owed->apart(), 'contact_id')]);
        $this->assertTrue(app(Payables::class)->owedOn('2027-05-09')->matchesTheLedger(), 'the day before the reversal nothing differs');

        $this->carryInACredit(['contact_id' => $cedar, 'number' => null, 'total_minor' => $gone]);
        $this->assertTrue($check->matches());
        $this->assertStringNotContainsString('carried_in_differs', $this->assertTheBooksCheck());
        $this->assertTrue(app(Payables::class)->owedOn('2027-05-10')->matchesTheLedger());
    }

    public function test_with_no_start_date_there_is_nothing_to_check(): void
    {
        app(PayablesSettings::class)->setStartDate(null);
        $check = app(CarriedInCheck::class);
        $this->assertSame([null, [], false], [$check->on(), $check->byVendor(), $check->matches()]);
        $this->assertSame(0, VendorBill::query()->count());
    }

    /** What docs/bills.md tells an owner to do, since neither can be voided: the opposite, of the same amount, used on it. */
    public function test_a_carried_in_bill_entered_by_mistake_is_cancelled_by_a_carried_in_credit_used_on_it(): void
    {
        $bill = $this->carryInABill();
        $credit = $this->carryInACredit(['total_minor' => 8000]);
        $before = $this->rowsWritten();
        $this->useOn($credit, $bill, 8000, 'cancel');

        $this->assertSame([0, 0], [$this->owed($bill), $this->left($credit)]);
        $this->assertSame(['bill_applications' => 1], array_diff_key(array_diff_assoc($this->rowsWritten(), $before), ['activity_history' => true]), 'nothing posts');
        $this->assertTheBooksCheck();
    }
}
