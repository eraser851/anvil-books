<?php

namespace Tests\Feature\Bills;

use App\Bills\Bills;
use App\Bills\PayablesSettings;
use App\Contacts\Contacts;
use App\Expenses\Expenses;
use App\Expenses\Vendors;
use App\History\Action;
use App\Ledger\ChartOfAccounts;
use App\Ledger\EntrySources;
use App\Ledger\Lock;
use App\Ledger\Reasons;
use App\Ledger\Reversal;
use App\Models\HistoryEntry;
use App\Models\LedgerAccount;
use App\Models\LedgerEntry;
use App\Models\VendorBill;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\RecordsBills;
use Tests\TestCase;

/**
 * A bill (App\Bills\Bills): what one writes and posts, its due date, every
 * refusal, the same number twice, the same form twice, and that its entry is
 * corrected from nowhere but the bill.
 */
class BillsTest extends TestCase
{
    use RecordsBills;
    use RunsOnEngines;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startBillBooks();
    }

    public function test_a_bill_posts_payables_first_then_each_line_and_writes_one_history_line(): void
    {
        $vendor = $this->vendor()->id;
        $before = $this->rowsWritten();
        $form = $this->billForm(['number' => ' K-30418 ', 'total_minor' => 31240, 'memo' => 'Strings', 'due_date' => '2027-06-01'], [['5010', 20000, 'Tuning pins'], ['1500', 12500, 'A tool'], ['5010', -1260, 'Discount']]);
        $bill = $this->recordBill($form, 'form')->fresh();

        $this->assertSame(
            [1, 'bill', $vendor, 'K-30418', '2027-05-10', '2027-06-01', 31240, 'Strings', null, md5('form'), '2027-05-10 12:00:00', auth()->id()],
            [$bill->id, $bill->kind, $bill->contact_id, $bill->number, substr($bill->bill_date, 0, 10), substr($bill->due_date, 0, 10), $bill->total_minor, $bill->memo, $bill->copied_from_vendor_bill_id, $bill->request_key, $bill->recorded_at->format('Y-m-d H:i:s'), $bill->recorded_by],
        );
        $this->assertSame([[1, 20000, 'Tuning pins'], [2, 12500, 'A tool'], [3, -1260, 'Discount']], $bill->lines()->get()->map(static fn ($line): array => [$line->line_no, $line->amount_minor, $line->memo])->all());

        $entry = LedgerEntry::query()->findOrFail($bill->entry_id);
        $this->assertSame(['vendor_bill', 'vendor_bill', 1, 'recorded', '2027-05-10', 'Bill 1, Keyline Parts Supply'], [$entry->kind, $entry->source_type, $entry->source_id, $entry->source_event, substr((string) $entry->entry_date, 0, 10), $entry->memo]);
        // One line for each of the form's, never added together by account.
        $this->assertSame([['2100', -31240, $vendor, null], ['5010', 20000, $vendor, 'Tuning pins'], ['1500', 12500, $vendor, 'A tool'], ['5010', -1260, $vendor, 'Discount']], $this->postedLines($entry->id));

        $moved = [];

        foreach ($this->rowsWritten() as $table => $now) {
            $moved[$table] = $now - $before[$table];
        }

        $this->assertSame(['next number' => 1, 'ledger_entries' => 1, 'ledger_lines' => 4, 'activity_history' => 2, 'vendor_bills' => 1, 'vendor_bill_lines' => 3], array_filter($moved));
        $history = HistoryEntry::query()->where('action', Action::VENDOR_BILL_RECORDED)->sole();
        $this->assertSame(['vendor_bill', 1, $vendor, 'K-30418', '2027-06-01', 31240, $entry->number, 3], [$history->subject_type, $history->subject_id, $history->new_values['contact_id'], $history->new_values['number'], $history->new_values['due_date'], $history->new_values['total_minor'], $history->new_values['entry'], count($history->new_values['lines'])]);
        $this->assertSame(1, HistoryEntry::query()->where('batch', $history->batch)->where('subject_type', 'ledger_entry')->count(), 'its entry shares the batch');
        $this->assertTheBooksCheck();
    }

    public function test_the_due_date_comes_from_the_vendors_terms_and_can_be_typed_over(): void
    {
        $due = fn (array $fields): string => substr((string) $this->recordBill($this->billForm($fields), json_encode($fields))->fresh()?->due_date, 0, 10);
        $this->assertSame('2027-06-09', $due(['number' => '1']), '30 days after');
        $this->assertSame('2027-05-10', $due(['number' => '2', 'due_date' => '2027-05-10']), 'typed, on the day itself');
        $this->assertSame('2027-05-10', $due(['contact_id' => $this->vendor('Cedar Lane Properties')->id]), 'no terms: its own date');

        // Terms changed later leave it as it was.
        app(Vendors::class)->setTerms($this->vendor(), 10);
        $this->assertSame('2027-06-09', substr((string) VendorBill::query()->findOrFail(1)->due_date, 0, 10));
        $this->assertSame('2027-05-20', $due(['number' => '3']));
    }

    public function test_a_bill_with_no_date_is_of_today_and_makes_a_contact_a_vendor(): void
    {
        $contact = $this->customerOnly();
        $bill = $this->recordBill(array_diff_key($this->billForm(['contact_id' => $contact->id]), ['bill_date' => 0]), 'form');
        $this->assertSame('2027-05-10', $bill->bill_date);
        $this->assertTrue($contact->fresh()?->is_vendor);
        $recorded = HistoryEntry::query()->where('action', Action::VENDOR_BILL_RECORDED)->sole();
        $this->assertSame(1, HistoryEntry::query()->where('batch', $recorded->batch)->where('action', Action::CONTACT_CHANGED)->count());
    }

    public function test_every_refusal_writes_nothing_and_they_are_all_named_at_once(): void
    {
        $retired = app(Contacts::class)->create(['name' => 'Oldfield Supply', 'is_vendor' => true]);
        app(Contacts::class)->retire($retired);
        app(ChartOfAccounts::class)->retire(app(ChartOfAccounts::class)->create(['code' => '6999', 'name' => 'Old', 'type' => 'expense', 'subtype' => 'expense']));
        $cases = [
            'no vendor' => [['contact_id' => null], null, ['vendor_required'], 'Choose the vendor.'],
            'no such vendor' => [['contact_id' => 9999], null, ['unknown_contact'], 'The vendor chosen is not among the contacts.'],
            'not an id' => [['contact_id' => 'Keyline'], null, ['unknown_contact'], null],
            'a retired vendor' => [['contact_id' => $retired->id], null, ['vendor_retired'], 'Oldfield Supply is retired, so it takes no new bill. Restore it first, or choose another vendor.'],
            'not a date' => [['bill_date' => '2027-02-30'], null, ['date_invalid'], null],
            'before bills start' => [['bill_date' => '2027-04-30'], null, ['before_payables_start'], 'Bills start on May 1, 2027. Date the bill on or after it, or enter what was owed before as a carried-in bill.'],
            'closed books' => [['bill_date' => '2026-12-31'], null, ['before_payables_start', 'date_in_closed_books'], null],
            'a due date that is not one' => [['due_date' => 'soon'], null, ['date_invalid'], 'The due date is not a date.'],
            'due before it' => [['due_date' => '2027-05-09'], null, ['due_before_issue'], 'The due date, May 9, 2027, is before the bill\'s date, May 10, 2027.'],
            'a long number' => [['number' => str_repeat('9', 101)], null, ['too_long'], 'The vendor\'s number is at most 100 characters.'],
            'a long memo' => [['memo' => str_repeat('m', 501)], null, ['too_long'], 'The memo is at most 500 characters.'],
            'nothing owed' => [['total_minor' => 0], [['5010', 100]], ['amount_not_above_zero'], null],
            'below zero' => [['total_minor' => -5000], null, ['amount_not_above_zero'], null],
            'no amount' => [['total_minor' => 'a lot'], [['5010', 100]], ['amount_not_above_zero'], null],
            'far too much' => [['total_minor' => 100_000_000_000_000], [['5010', 100]], ['amount_too_large'], null],
            'no line' => [[], [], ['no_lines'], 'The bill has no line. Add at least one.'],
            'too many lines' => [[], array_fill(0, 101, ['5010', 50]), ['too_many_lines'], null],
            'a line of nothing' => [[], [['5010', 5000], ['6050', 0]], ['zero_line'], null],
            'a line with no amount' => [[], [['5010', null]], ['amount_invalid'], null],
            'a long line memo' => [[], [['5010', 5000, str_repeat('m', 256)]], ['too_long'], null],
            'a cent short' => [[], [['5010', 4999]], ['lines_not_equal_amount'], 'The lines add up to $49.99, $0.01 less than the bill of $50.00.'],
            'a line with no account' => [[], [[null, 5000]], ['unknown_account'], null],
            'a retired account' => [[], [['6999', 5000]], ['retired_account'], null],
            'payables' => [[], [['2100', 5000]], ['account_not_allowed_on_bill'], '2100 Accounts payable holds what you owe vendors, and the bill\'s total goes there by itself. A bill\'s line says what the bill is for.'],
            'checking' => [[], [['1010', 5000]], ['account_not_allowed_on_bill'], '1010 Checking is one of your own money accounts. A bill\'s line says what the bill is for; the account is chosen when you record its payment.'],
            'the card' => [[], [['2010', 5000]], ['account_not_allowed_on_bill'], null],
            'receivables' => [[], [['1200', 5000]], ['account_not_allowed_on_bill'], '1200 Accounts receivable holds what customers owe, which moves only through invoicing.'],
            'sales tax' => [[], [['2200', 5000]], ['account_not_allowed_on_bill'], null],
            'retained earnings' => [[], [['3800', 5000]], ['account_not_allowed_on_bill'], null],
            'all of it' => [['contact_id' => null, 'bill_date' => 'x', 'due_date' => 'y', 'number' => str_repeat('9', 101), 'total_minor' => 0], [['2100', 0]], ['vendor_required', 'date_invalid', 'date_invalid', 'too_long', 'amount_not_above_zero', 'account_not_allowed_on_bill', 'zero_line'], null],
        ];

        foreach ($cases as $what => [$fields, $lines, $reasons, $sentence]) {
            $form = $this->billForm($fields, $lines);
            $refused = $this->assertRefusedFor($reasons, fn () => $this->recordBill($form, $what), $what);

            if ($sentence !== null) {
                $this->assertSame($sentence, $refused->refusals()[0]->sentence, $what);
            }
        }

        $refused = $this->assertRefusedFor(['account_not_allowed_on_bill'], fn () => $this->recordBill($this->billForm([], [['5010', 4000], ['2100', 1000]]), 'which line'));
        $this->assertSame(2, $refused->refusals()[0]->line);
    }

    public function test_no_bill_is_recorded_until_the_start_date_is_set(): void
    {
        app(PayablesSettings::class)->setStartDate(null);
        $this->assertRefusedFor(['no_payables_start_date'], fn () => $this->recordBill($this->billForm(), 'form'));

        app(PayablesSettings::class)->setStartDate('2027-05-10');
        $this->assertTrue($this->recordBill($this->billForm(), 'form')->wasRecentlyCreated);
        $this->assertRefusedFor(['start_date_fixed'], fn () => app(PayablesSettings::class)->setStartDate('2027-05-09'), 'and it is fixed from then on');
    }

    public function test_without_a_payables_account_there_is_nowhere_to_post_what_is_owed(): void
    {
        DB::table('ledger_accounts')->where('role', 'payables')->update(['role' => null]);
        $this->assertRefusedFor(['no_payables_account'], fn () => $this->recordBill($this->billForm(), 'form'));
    }

    public function test_a_bill_in_a_month_closed_since_is_refused(): void
    {
        $this->travelTo('2027-06-08 12:00:00');
        app(Lock::class)->close('2027-05-31');
        $refused = $this->assertRefusedFor(['date_in_closed_books'], fn () => $this->recordBill($this->billForm(['bill_date' => '2027-05-31']), 'form'));
        $this->assertSame('The books are closed through May 31, 2027, so a bill can\'t be dated May 31, 2027. Date it after May 31, 2027.', $refused->refusals()[0]->sentence);
        $this->assertTrue($this->recordBill($this->billForm(['bill_date' => '2027-06-01']), 'form')->wasRecentlyCreated);
    }

    public function test_a_number_the_vendor_used_is_refused_and_named_unless_it_is_another_bill(): void
    {
        $first = $this->recordBill($this->billForm(['number' => 'K-30418']), 'first');

        foreach (['K-30418', ' k-30418 '] as $number) {
            $refused = $this->assertRefusedFor(['duplicate_bill_number'], fn () => $this->recordBill($this->billForm(['number' => $number, 'another_bill' => false]), "again {$number}"));
            $this->assertSame('Bill 1 from Keyline Parts Supply, dated May 10, 2027, for $50.00, already has the number K-30418. Check the number, or tick that this is another bill.', $refused->refusals()[0]->sentence);
        }

        $this->assertTrue($this->recordBill($this->billForm(['number' => 'K-30418', 'contact_id' => $this->vendor('Corliss Fuel and Auto')->id]), 'another vendor')->wasRecentlyCreated);
        $this->assertTrue($this->recordBill($this->billForm(['number' => 'K-3041']), 'another number')->wasRecentlyCreated);
        $this->assertTrue($this->recordBill($this->billForm(), 'no number')->wasRecentlyCreated);
        $this->assertTrue($this->recordBill($this->billForm(), 'no number either')->wasRecentlyCreated);

        // Ticked, it is recorded, and the history says whose number it repeats.
        $ticked = $this->recordBill($this->billForm(['number' => 'K-30418', 'another_bill' => true]), 'ticked');
        $this->assertSame($first->id, HistoryEntry::query()->where('action', Action::VENDOR_BILL_RECORDED)->where('subject_id', $ticked->id)->sole()->new_values['same_number_as']);

        // A void bill does not count, but the other one still does; a carried-in one counts too.
        $this->voidBill($first);
        $refused = $this->assertRefusedFor(['duplicate_bill_number'], fn () => $this->recordBill($this->billForm(['number' => 'K-30418']), 'after the void'));
        $this->assertStringStartsWith($ticked->label(), $refused->refusals()[0]->sentence);
        $this->voidBill($ticked);
        $this->assertTrue($this->recordBill($this->billForm(['number' => 'K-30418']), 'after both')->wasRecentlyCreated);
        $this->carryInABill(['number' => 'K-9']);
        $this->assertRefusedFor(['duplicate_bill_number'], fn () => $this->recordBill($this->billForm(['number' => 'K-9']), 'as one carried in'));
    }

    public function test_the_same_form_twice_gives_one_bill(): void
    {
        $form = $this->billForm(['number' => 'K-30418']);
        $first = $this->recordBill($form, 'form');
        $before = $this->rowsWritten();

        // Its own number is not held against it, nor is anything else: the key comes first.
        foreach (['the same' => $form, 'changed' => ['total_minor' => 1, 'bill_date' => 'soon'] + $form] as $what => $sent) {
            $again = $this->recordBill($sent, 'form');
            $this->assertSame([$first->id, false], [$again->id, $again->wasRecentlyCreated], $what);
        }

        $this->assertSame($before, $this->rowsWritten());

        // A key is of one kind of form.
        $this->carryInABill();
        $this->expectException(LogicException::class);
        $this->recordBill($form, 'carried in');
    }

    public function test_a_key_that_is_not_one_is_a_fault(): void
    {
        $this->expectException(InvalidArgumentException::class);
        app(Bills::class)->record($this->billForm(), 'short');
    }

    public function test_the_entry_is_named_after_the_bill_and_reversed_from_nowhere_else(): void
    {
        $bill = $this->recordBill($this->billForm(), 'form');
        $entry = LedgerEntry::query()->findOrFail($bill->entry_id);
        $this->assertSame(['before' => '', 'name' => 'Bill 1', 'url' => route('expenses.bills.show', $bill), 'kind' => 'bill', 'correctedBy' => 'by a void', 'reversal' => false], app(EntrySources::class)->describe([$entry])[$entry->id]);
        $refused = $this->assertRefusedFor([Reasons::ENTRY_FROM_DOCUMENT], fn () => app(Reversal::class)->reverse($entry->id, '2027-05-10'));
        $this->assertStringContainsString('was posted by bill 1, so it is corrected from the document: void it there.', $refused->refusals()[0]->sentence);
    }

    public function test_every_account_an_expense_may_name_a_bill_may_too_but_payables(): void
    {
        $allowed = [];

        foreach (LedgerAccount::query()->orderBy('code')->get() as $account) {
            $lines = [['account_id' => $account->id, 'amount_minor' => 5000, 'memo' => null]];
            $expense = app(Expenses::class)->preview(['lines' => $lines] + $this->expenseForm())['refusals'] === [];
            $bill = app(Bills::class)->preview(['lines' => $lines] + $this->billForm())['refusals'] === [];
            $this->assertSame($expense && $account->role !== 'payables', $bill, "{$account->code} {$account->name}");
            $allowed[] = $bill ? $account->code : null;
        }

        $this->assertContains('1500', $allowed, 'an asset');
        $this->assertContains('2700', $allowed, 'a loan');
    }
}
