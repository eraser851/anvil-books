<?php

namespace Tests\Feature\Bills;

use App\Bills\Bills;
use App\Bills\BillsCheck;
use App\Bills\BillVoids;
use App\History\Action;
use App\Ledger\Balances;
use App\Ledger\EntrySources;
use App\Ledger\Lock;
use App\Ledger\Reasons;
use App\Ledger\Refusal;
use App\Ledger\Reversal;
use App\Ledger\VoidCheck;
use App\Ledger\VoidChecks;
use App\Models\BillApplication;
use App\Models\DocumentVoid;
use App\Models\HistoryEntry;
use App\Models\LedgerEntry;
use App\Models\VendorBill;
use App\Models\VendorCredit;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\RecordsBills;
use Tests\TestCase;

/**
 * Voids of bills (App\Bills\BillVoids), in the style of ExpenseVoidsTest: what
 * one writes and posts, its refusals, what is applied to the bill standing in
 * the way (rows written straight into the table, since nothing applies one
 * yet), once only, that no other way reverses the entry, and "Void and copy".
 */
class BillVoidsTest extends TestCase
{
    use RecordsBills;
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

    public function test_a_void_turns_the_entry_around_and_puts_every_balance_back(): void
    {
        $before = $this->balances('2027-05-31');
        $bill = $this->recordBill($this->billForm(['number' => 'K-1'], [['5010', 7000, 'Felts'], ['6050', -2000]]), 'form');
        $lines = $this->postedLines((int) $bill->entry_id);
        $row = $bill->fresh()?->getAttributes();
        $rows = $this->rowsWritten();
        $void = $this->voidBill($bill, '2027-05-12', '  Entered twice ');

        $this->assertSame(
            ['vendor_bill', 1, '2027-05-12', 'Entered twice', md5('void Bill 1'), auth()->id()],
            [$void->document_type, $void->document_id, substr((string) $void->void_date, 0, 10), $void->reason, $void->request_key, $void->voided_by],
        );
        $reversal = LedgerEntry::query()->findOrFail($void->reversal_entry_id);
        $this->assertSame(['reversal', 'ledger_entry', $bill->entry_id, 'reversed', $bill->entry_id, 'Void of Bill 1: Entered twice'], [$reversal->kind, $reversal->source_type, $reversal->source_id, $reversal->source_event, $reversal->reverses_entry_id, $reversal->memo]);
        $this->assertSame(array_map(static fn (array $line): array => [$line[0], -$line[1], $line[2], $line[3]], $lines), $this->postedLines($reversal->id));
        $this->assertSame($row, $bill->fresh()?->getAttributes(), 'the bill\'s own row is as it was');
        $this->assertSame(['next number', 'voids', 'ledger_entries', 'ledger_lines', 'activity_history'], array_keys(array_diff_assoc($this->rowsWritten(), $rows)));
        $history = HistoryEntry::query()->where('action', Action::VENDOR_BILL_VOIDED)->sole();
        $this->assertSame(['vendor_bill', 1, $void->id, 'Entered twice', $reversal->number], [$history->subject_type, $history->subject_id, $history->new_values['void_id'], $history->new_values['reason'], $history->new_values['reversal']]);
        $this->assertSame(['Void of', 'Bill 1', true], array_values(array_intersect_key(app(EntrySources::class)->describe([$reversal])[$reversal->id], array_flip(['before', 'name', 'reversal']))));
        $this->assertSame($before, $this->balances('2027-05-31'));
        $this->assertTheBooksCheck();
    }

    public function test_its_entry_is_reversed_by_nothing_but_its_own_void(): void
    {
        $bill = $this->recordBill($this->billForm(), 'form');
        $void = $this->voidBill($bill);
        $this->assertFalse(BillVoids::isVoiding((int) $bill->entry_id), 'the permit ends with the void');
        $this->assertRefusedFor([Reasons::ENTRY_FROM_DOCUMENT], fn () => app(Reversal::class)->reverse($void->reversal_entry_id, '2027-05-10'), 'the void itself');

        // A void that fails half way leaves no permit behind.
        $other = $this->recordBill($this->billForm(), 'half way');
        DB::table('ledger_entries')->insert([
            'number' => 'J-9901', 'entry_date' => '2027-05-10', 'kind' => 'reversal', 'source_type' => 'for_the_tests', 'source_id' => 9, 'source_event' => 'reversed', 'memo' => 'Not by a void',
            'reverses_entry_id' => $other->entry_id, 'posted_at' => '2027-05-10 12:00:00', 'posted_by' => 1, 'fingerprint' => str_repeat('d', 64),
        ]);
        $this->assertRefusedFor([Reasons::ALREADY_REVERSED], fn () => $this->voidBill($other));
        $this->assertFalse(BillVoids::isVoiding((int) $other->entry_id));
    }

    public function test_every_refusal_writes_nothing_and_they_are_all_named_at_once(): void
    {
        $bill = $this->recordBill($this->billForm(), 'form');
        $this->assertRefusedFor(['reason_required'], fn () => $this->voidBill($bill, reason: '  '));
        $this->assertRefusedFor(['too_long'], fn () => $this->voidBill($bill, reason: str_repeat('x', 501)));
        $this->assertRefusedFor(['date_invalid'], fn () => $this->voidBill($bill, 'soon'));
        $refused = $this->assertRefusedFor(['void_before_document_date'], fn () => $this->voidBill($bill, '2027-05-09'));
        $this->assertSame('Bill 1 is dated May 10, 2027. Date the void on or after it.', $refused->refusals()[0]->sentence);
        $this->applied($bill, BillApplication::FROM_PAYMENT, 3, 100, '2027-05-10');
        $this->assertRefusedFor(['reason_required', 'date_in_closed_books', 'void_before_document_date', 'bill_has_applications'], fn () => $this->voidBill($bill, '2026-12-31', ''));
    }

    public function test_a_bill_is_voided_only_once_nothing_is_applied_to_it(): void
    {
        $bill = $this->recordBill($this->billForm(), 'form');
        $this->travelTo('2027-05-20 12:00:00');
        $credit = $this->carryInACredit();
        $first = $this->applied($bill, BillApplication::FROM_CREDIT, $credit->id, 2000, '2027-05-11');
        $second = $this->applied($bill, BillApplication::FROM_PAYMENT, 7, 1500, '2027-05-12');
        $third = $this->applied($bill, BillApplication::FROM_PAYMENT, 7, 1000, '2027-05-13');

        $refused = $this->assertRefusedFor(['bill_has_applications'], fn () => $this->voidBill($bill, '2027-05-20'));
        $this->assertSame('Vendor credit 1 ($20.00) and Bill payment 7 ($25.00) are applied to Bill 1. Take them off or void them first, then void the bill.', $refused->refusals()[0]->sentence);

        // One of the payment's two is taken off: what is left of it still stands.
        $this->applied($bill, BillApplication::FROM_CREDIT, $credit->id, -2000, '2027-05-14', $first);
        $this->applied($bill, BillApplication::FROM_PAYMENT, 7, -1500, '2027-05-14', $second);
        $refused = $this->assertRefusedFor(['bill_has_applications'], fn () => $this->voidBill($bill, '2027-05-20'));
        $this->assertSame('Bill payment 7 ($10.00) is applied to Bill 1. Take it off or void it first, then void the bill.', $refused->refusals()[0]->sentence);

        // Nothing stands, but it did until May 15, so the void is not dated before that.
        $this->applied($bill, BillApplication::FROM_PAYMENT, 7, -1000, '2027-05-15', $third);
        $refused = $this->assertRefusedFor(['void_before_application'], fn () => $this->voidBill($bill, '2027-05-14'));
        $this->assertSame('Something was applied to Bill 1 until May 15, 2027. Date the void on or after that.', $refused->refusals()[0]->sentence);
        $this->assertTrue($this->voidBill($bill, '2027-05-15')->wasRecentlyCreated);

        // The payment is no row here, so the check names its four rows and nothing of the bill itself.
        $this->assertSame([BillsCheck::APPLICATION_DIFFERS], array_values(array_unique(array_column(app(BillsCheck::class)->run(), 'code'))));
    }

    public function test_a_credit_that_names_the_bill_and_is_not_applied_does_not_stand_in_the_way(): void
    {
        $bill = $this->recordBill($this->billForm(), 'form');
        VendorCredit::query()->create(['kind' => VendorCredit::KIND_VENDOR_CREDIT, 'contact_id' => $bill->contact_id, 'credit_date' => '2027-05-10', 'vendor_bill_id' => $bill->id, 'total_minor' => 100, 'entry_id' => 1, 'request_key' => md5('credit'), 'recorded_at' => '2027-05-10 12:00:00']);
        $this->assertTrue($this->voidBill($bill)->wasRecentlyCreated);
    }

    public function test_a_bill_of_a_closed_month_is_voided_in_an_open_one_and_its_month_stays_as_it_was(): void
    {
        $bill = $this->recordBill($this->billForm(), 'form');
        $may = $this->balances('2027-05-31');
        $this->travelTo('2027-06-08 12:00:00');
        app(Lock::class)->close('2027-05-31');
        $refused = $this->assertRefusedFor(['date_in_closed_books'], fn () => $this->voidBill($bill, '2027-05-31'));
        $this->assertSame('The books are closed through May 31, 2027, so a void can\'t be dated May 31, 2027. Date it after May 31, 2027.', $refused->refusals()[0]->sentence);
        $this->assertSame('2027-06-08', substr((string) $this->voidBill($bill, null)->fresh()?->void_date, 0, 10), 'today, when no date is given');
        $this->assertSame($may, $this->balances('2027-05-31'));
        $this->assertNotSame($may, $this->balances('2027-06-08'));
        $this->assertTheBooksCheck();
    }

    public function test_a_bill_is_voided_once(): void
    {
        $bill = $this->recordBill($this->billForm(), 'form');
        $first = $this->voidBill($bill, '2027-05-11', key: 'void');
        $before = $this->rowsWritten();

        foreach ([['2027-05-11', 'Entered twice', 'void'], ['2027-05-12', 'Another', 'void'], ['2027-05-11', 'Entered twice', 'new']] as [$date, $reason, $key]) {
            $again = $this->voidBill($bill, $date, $reason, $key);
            $this->assertSame([$first->id, false], [$again->id, $again->wasRecentlyCreated]);
        }

        $refused = $this->assertRefusedFor(['already_void'], fn () => $this->voidBill($bill, '2027-05-12', key: 'other'));
        $this->assertSame("It was voided already, on May 11, 2027 by {$first->reversal?->number}; a document is voided once.", $refused->refusals()[0]->sentence);
        $this->assertSame($first->reversal_entry_id, $refused->existing()?->id);
        $this->assertSame($before, $this->rowsWritten());

        // A void's key is of one document, and an expense with the bill's id is another.
        $expense = $this->recordExpense($this->expenseForm(), 'expense');
        $this->assertSame($bill->id, $expense->id);
        $this->voidOf($expense, key: 'expense void');
        $other = $this->recordBill($this->billForm(), 'other');

        foreach (['void', 'expense void'] as $key) {
            $this->assertThrows(fn () => $this->voidBill($other, key: $key), InvalidArgumentException::class, 'That request key was used for the void of another document.');
        }
    }

    public function test_void_and_copy_fills_the_form_and_the_copy_names_the_void_bill(): void
    {
        $lines = [['5010', 7000, 'Felts'], ['6050', -2000, null]];
        $wrong = $this->recordBill($this->billForm(['number' => 'K-1', 'bill_date' => '2027-05-07', 'due_date' => '2027-05-30', 'memo' => 'Felts'], $lines), 'wrong');
        $rows = $this->rowsWritten();
        $made = app(BillVoids::class)->voidAndCopy($wrong, '2027-05-10', 'The wrong account', md5('void'));
        $this->assertSame($rows['vendor_bills'], $this->rowsWritten()['vendor_bills'], 'the copy is not recorded until its form is');
        $this->assertEquals($this->billForm(['copied_from_vendor_bill_id' => $wrong->id, 'number' => 'K-1', 'bill_date' => '2027-05-07', 'due_date' => '2027-05-30', 'memo' => 'Felts'], $lines), $made->form);
        $again = app(BillVoids::class)->voidAndCopy($wrong->id, '2027-05-10', 'The wrong account', md5('void'));
        $this->assertSame([$made->void->id, $made->form], [$again->void->id, $again->form]);

        // The voided bill's number is free, so the copy keeps it with no tick.
        $copy = app(Bills::class)->record(['lines' => [['account_id' => $this->accountId('1500'), 'amount_minor' => 5000]]] + $made->form, md5('copy'));
        $this->assertSame([$wrong->id, $wrong->id + 1, 'K-1'], [$copy->fresh()?->copied_from_vendor_bill_id, $copy->id, $copy->number]);
        $this->assertSame($wrong->id, HistoryEntry::query()->where('action', Action::VENDOR_BILL_RECORDED)->where('subject_id', $copy->id)->sole()->new_values['copied_from_vendor_bill_id']);
        $this->assertSame($copy->id, app(BillVoids::class)->voidAndCopy($copy, null, 'Still wrong', md5('void the copy'))->form['copied_from_vendor_bill_id'], 'the copy can be wrong too');
        $this->assertTheBooksCheck();
    }

    public function test_a_copy_of_a_closed_months_bill_is_of_today_and_due_no_earlier(): void
    {
        $late = $this->recordBill($this->billForm(['due_date' => '2027-05-20']), 'late');
        $later = $this->recordBill($this->billForm(['due_date' => '2027-07-01']), 'later');
        $this->travelTo('2027-06-08 12:00:00');
        app(Lock::class)->close('2027-05-31');
        $dates = static fn (VendorBill $bill): array => array_values(array_intersect_key(app(BillVoids::class)->copyForm($bill), ['bill_date' => 0, 'due_date' => 0]));
        $this->assertSame([['2027-06-08', '2027-06-08'], ['2027-06-08', '2027-07-01']], [$dates($late), $dates($later)]);
    }

    public function test_a_copy_names_only_a_bill_that_is_void(): void
    {
        $standing = $this->recordBill($this->billForm(), 'standing');

        foreach (['stands' => [$standing->id, 'is not void, so both would count'], 'nothing' => [999999, 'does not exist'], 'not an id' => ['the last', 'does not exist']] as $what => [$id, $words]) {
            $form = $this->billForm(['copied_from_vendor_bill_id' => $id]);
            $refused = $this->assertRefusedFor(['copy_link_not_allowed'], fn () => $this->recordBill($form, $what), $what);
            $this->assertStringContainsString($words, $refused->refusals()[0]->sentence, $what);
        }

        $this->assertRefusedFor(['reason_required'], fn () => app(BillVoids::class)->voidAndCopy($standing, null, '', md5('void')));
        $this->assertSame(0, DocumentVoid::query()->where('document_type', 'vendor_bill')->count());
    }

    public function test_a_later_versions_rule_is_asked_with_the_rest(): void
    {
        $asked = [];
        app(VoidChecks::class)->register(new class($asked) implements VoidCheck
        {
            /** @param list<array{0: string, 1: int, 2: string, 3: bool}> $asked */
            public function __construct(private array &$asked) {}

            public function check(string $documentType, int $documentId, string $date, bool $locked): array
            {
                $this->asked[] = [$documentType, $documentId, $date, $locked];

                return [Refusal::of(Reasons::DRAFT_POSTED, 'Held elsewhere.')];
            }
        });
        $bill = $this->recordBill($this->billForm(), 'form');
        $this->assertRefusedFor(['reason_required', 'draft_posted'], fn () => $this->voidBill($bill, reason: ''));
        $this->assertSame(['draft_posted'], array_column(app(BillVoids::class)->refusalsOn($bill, '2027-05-10'), 'reason'));
        $this->assertSame([['vendor_bill', 1, '2027-05-10', true], ['vendor_bill', 1, '2027-05-10', false]], $asked);
    }
}
