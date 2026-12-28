<?php

namespace Tests\Feature\Recurring;

use App\Bills\Bills;
use App\Expenses\Expenses;
use App\History\Action;
use App\Invoicing\DocumentVoids;
use App\Invoicing\InvoiceDrafts;
use App\Invoicing\Invoices;
use App\Invoicing\InvoicingSettings;
use App\Invoicing\RequestKeys;
use App\Journal\JournalDrafts;
use App\Ledger\Lock;
use App\Ledger\Reasons;
use App\Ledger\Reversal;
use App\Ledger\YearClose;
use App\Models\Expense;
use App\Models\HistoryEntry;
use App\Models\Invoice;
use App\Models\InvoiceDraft;
use App\Models\JournalDraft;
use App\Models\LedgerAccount;
use App\Models\LedgerEntry;
use App\Models\Schedule;
use App\Models\ScheduleOccurrence;
use App\Models\VendorBill;
use App\Recurring\Answers;
use App\Recurring\DueDates;
use App\Recurring\DueList;
use App\Recurring\MadeFromSchedule;
use App\Recurring\PastAnswer;
use App\Recurring\ScheduleHistory;
use App\Recurring\Schedules;
use Closure;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\MakesSchedules;
use Tests\Support\ShowsLocksInQueries;
use Tests\TestCase;

/**
 * A schedule's date answered (App\Recurring\DueDates), on small books: what is
 * made of each kind and what its answer names, the same form sent twice, every
 * refusal with nothing written, linking, skipping, doing it again, the locks,
 * and what a page reads afterwards (ScheduleHistory, Answers::naming()). Two
 * processes at once are DueDatesTwoProcessTest's.
 */
class DueDatesTest extends TestCase
{
    use MakesSchedules;
    use RunsOnEngines;
    use ShowsLocksInQueries;

    private const DUE = '2027-05-05';

    protected function setUp(): void
    {
        parent::setUp();
        $this->startScheduleBooks();
        app(InvoicingSettings::class)->change(['terms_days' => 30, 'note' => 'Thank you', 'start_date' => '2027-02-01']);
    }

    private function dates(): DueDates
    {
        return app(DueDates::class);
    }

    /** @param  array<string, mixed>  $typed */
    private function make(Schedule $schedule, int $attempt = 1, array $typed = [], string $due = self::DUE): MadeFromSchedule
    {
        return $this->dates()->make($schedule, $due, $attempt, $typed);
    }

    /** @return list<array{int, string, int, string, string|null, int|null}> every answer: schedule, date, attempt, answer, what it names */
    private function answers(): array
    {
        return ScheduleOccurrence::query()->orderBy('id')->get()->map(static fn (ScheduleOccurrence $row): array => [$row->schedule_id, substr((string) $row->due_date, 0, 10), $row->attempt, $row->answer, $row->document_type, $row->document_id])->all();
    }

    /** @return list<string> the states of a schedule's answers with what each names, a date a line */
    private function past(Schedule $schedule): array
    {
        return array_map(static fn ($date): string => $date->dueDate.': '.implode(', ', array_map(static fn (PastAnswer $answer): string => implode(' ', array_filter([$answer->occurrence->answer, $answer->label, $answer->state])), $date->answers)), app(ScheduleHistory::class)->of($schedule));
    }

    public function test_a_bill_is_recorded_as_the_schedule_says_and_answers_its_date(): void
    {
        $schedule = $this->makeSchedule('bill', ['memo' => 'The workshop']);
        $made = $this->make($schedule, typed: ['number' => 'MAY-27']);
        $bill = $made->document;

        $this->assertInstanceOf(VendorBill::class, $bill);
        $this->assertSame(['MAY-27', self::DUE, 85000, 'The workshop', $schedule->contact_id], [$bill->number, substr((string) $bill->bill_date, 0, 10), $bill->total_minor, $bill->memo, $bill->contact_id]);
        $this->assertSame([['2100', -85000, $schedule->contact_id, null], ['6010', 85000, $schedule->contact_id, 'Workshop rent']], $this->postedLines($bill->entry_id));
        $this->assertSame(substr(hash('sha256', "schedule|{$schedule->id}|2027-05-05|1"), 0, 32), VendorBill::query()->whereKey($bill->id)->value('request_key'));
        $this->assertSame([[$schedule->id, self::DUE, 1, 'made', 'vendor_bill', $bill->id]], $this->answers());
        $this->assertSame([], $this->due());

        $line = HistoryEntry::query()->where('action', Action::SCHEDULE_DATE_ANSWERED)->sole();
        $this->assertSame([Action::SUBJECT_SCHEDULE, $schedule->id, null, ['due_date' => self::DUE, 'attempt' => 1, 'answer' => 'made', 'document_type' => 'vendor_bill', 'document_id' => $bill->id, 'reason' => null]], [$line->subject_type, $line->subject_id, $line->old_values, $line->new_values]);
        $this->assertSame(1, HistoryEntry::query()->where('action', Action::VENDOR_BILL_RECORDED)->count());
        $this->assertTheBooksCheck();
    }

    public function test_an_amount_typed_is_the_one_lines_and_typed_lines_say_the_amount(): void
    {
        $empty = $this->makeSchedule('expense', ['name' => 'Fuel'], [['6060', null]]);
        $refused = $this->assertRefusedFor([Reasons::AMOUNT_NOT_ABOVE_ZERO, Reasons::AMOUNT_INVALID], fn () => $this->make($empty), 'nothing typed');
        $this->assertSame($refused->reasons(), array_map(static fn ($refusal): string => $refusal->reason, $this->dates()->preview($empty, self::DUE, 1)['refusals']));

        $expense = $this->make($empty, typed: ['amount_minor' => 7310, 'reference' => 'R-1', 'copied_from_expense_id' => 999])->document;
        $this->assertInstanceOf(Expense::class, $expense);
        $this->assertSame([7310, 'R-1', 'card', self::DUE, null], [$expense->amount_minor, $expense->reference, $expense->method, substr((string) $expense->expense_date, 0, 10), $expense->copied_from_expense_id]);
        $this->assertSame([['2010', -7310], ['6060', 7310]], array_map(static fn (array $line): array => array_slice($line, 0, 2), $this->postedLines($expense->entry_id)));

        $two = $this->makeSchedule('bill', ['name' => 'Two lines'], [['6010', 1000], ['6060', null]]);
        $this->assertRefusedFor([Reasons::AMOUNT_INVALID], fn () => $this->make($two, typed: ['total_minor' => 3000]), 'which line is asked');
        $lines = [['account_id' => $this->accountId('6010'), 'amount_minor' => 1000], ['account_id' => $this->accountId('6060'), 'amount_minor' => 2000]];
        $this->assertSame(3000, $this->make($two, typed: ['lines' => $lines])->document->total_minor);
        $this->assertSame([1000, null], $two->lines()->pluck('amount_minor')->all(), 'the schedule is as it was');
    }

    public function test_an_invoice_and_an_entry_are_made_as_drafts_with_their_answer(): void
    {
        $invoice = $this->makeSchedule('invoice', ['memo' => 'Every month']);
        $entry = $this->makeSchedule('journal', ['memo' => 'Insurance used up']);
        $before = $this->rowsWritten();
        [$one, $two] = [$this->make($invoice)->document, $this->make($entry)->document];

        $this->assertInstanceOf(InvoiceDraft::class, $one);
        $this->assertSame([$invoice->contact_id, self::DUE, 'Every month', 'Thank you', 1, null], [$one->contact_id, substr((string) $one->issue_date, 0, 10), $one->memo, $one->note, $one->version, $one->issued_invoice_id]);
        $this->assertSame([[$this->tuning->id, 'Piano tuning', 16500]], $one->lines()->get()->map(static fn ($line): array => [$line->item_id, $line->description, $line->unit_price_minor])->all());
        $this->assertInstanceOf(JournalDraft::class, $two);
        $this->assertSame([self::DUE, 'Insurance used up', null, null], [substr((string) $two->entry_date, 0, 10), $two->memo, $two->posted_entry_id, $two->reverse_on]);
        $this->assertSame([5350, -5350], $two->lines()->pluck('amount_minor')->all());
        $this->assertSame([RequestKeys::asFormKey(DueDates::requestKey($invoice->id, self::DUE, 1)), RequestKeys::asFormKey(DueDates::requestKey($entry->id, self::DUE, 1))], [$one->form_key, $two->form_key]);

        $this->assertSame([[$invoice->id, self::DUE, 1, 'made', 'invoice_draft', $one->id], [$entry->id, self::DUE, 1, 'made', 'journal_draft', $two->id]], $this->answers());
        $this->assertSame([$before['ledger_entries'], $before['next number']], [$this->rowsWritten()['ledger_entries'], $this->rowsWritten()['next number']], 'a draft posts nothing');
        $this->assertSame([], $this->due());

        $this->expectException(InvalidArgumentException::class);
        $this->make($this->makeSchedule('journal', ['name' => 'Another']), typed: ['memo' => 'Typed']);
    }

    /** @return array<string, array{string}> */
    public static function kinds(): array
    {
        return ['a bill' => ['bill'], 'an expense' => ['expense'], 'an invoice' => ['invoice'], 'a journal entry' => ['journal']];
    }

    #[DataProvider('kinds')]
    public function test_two_windows_make_one_document(string $kind): void
    {
        $schedule = $this->makeSchedule($kind);
        $first = $this->make($schedule);
        $before = $this->rowsWritten();

        $second = $this->make($schedule);
        $this->assertSame([$first->document->id, $first->occurrence->id, false], [$second->document->id, $second->occurrence->id, $second->document->wasRecentlyCreated]);

        app(Schedules::class)->retire($schedule, 1);
        $this->assertSame($first->document->id, $this->make($schedule)->document->id, 'retired since');
        $this->assertSame($before['vendor_bills'] + $before['expenses'], $this->rowsWritten()['vendor_bills'] + $this->rowsWritten()['expenses']);
        $this->assertCount(1, $this->answers());
    }

    public function test_what_is_not_open_is_refused_and_writes_nothing(): void
    {
        $schedule = $this->makeSchedule();
        $expense = $this->recordExpense($this->expenseForm(['contact_id' => $schedule->contact_id, 'amount_minor' => 85000]), 'paid');
        $all = fn (string $reason, string $due, int $attempt, string $what) => array_map(fn ($write) => $this->assertRefusedFor([$reason], $write, $what), [
            fn () => $this->make($schedule, $attempt, due: $due),
            fn () => $this->dates()->skip($schedule, $due, $attempt),
            fn () => $this->dates()->link($schedule, $due, $attempt, $expense),
        ]);

        $all(Reasons::NOT_A_SCHEDULE_DATE, '2027-05-06', 1, 'another day');
        $all(Reasons::NOT_A_SCHEDULE_DATE, '2027-04-05', 1, 'before the first');
        $all(Reasons::NOT_A_SCHEDULE_DATE, 'soon', 1, 'no date');
        $all(Reasons::DATE_NOT_DUE_YET, '2027-06-05', 1, 'not yet');
        $all(Reasons::ATTEMPT_IS_OVER, self::DUE, 2, 'a later attempt');

        $bill = $this->make($schedule)->document;
        $refused = $this->assertRefusedFor([Reasons::DATE_ANSWERED], fn () => $this->dates()->skip($schedule, self::DUE, 1));
        $this->assertSame("May 5, 2027 of Rent is answered already: Bill {$bill->id} was made for it. If that is wrong, void Bill {$bill->id}, and the date is due again.", $refused->getMessage());
        $this->assertRefusedFor([Reasons::DATE_ANSWERED], fn () => $this->make($schedule, 2));
        $this->assertSame([[Reasons::DATE_ANSWERED], null], [array_map(static fn ($refusal): string => $refusal->reason, $this->dates()->preview($schedule, self::DUE, 2)['refusals']), $this->dates()->preview($schedule, self::DUE, 2)['document']]);

        app(Schedules::class)->retire($schedule, 1);
        $all(Reasons::SCHEDULE_RETIRED, '2027-05-05', 2, 'retired');
    }

    public function test_the_sentence_of_an_answered_date_says_what_answers_it_and_what_to_do(): void
    {
        $said = fn (Schedule $schedule): string => $this->assertRefusedFor([Reasons::DATE_ANSWERED], fn () => $this->make($schedule, 2))->getMessage();
        [$invoice, $entry, $skipped, $linked] = [$this->makeSchedule('invoice'), $this->makeSchedule('journal'), $this->makeSchedule('bill'), $this->makeSchedule('expense')];

        $draft = $this->make($invoice)->document;
        $this->assertStringContainsString("Invoice draft {$draft->id} was made for it. Change that draft, or discard it", $said($invoice));
        $number = app(Invoices::class)->issue($draft)->number;
        $this->assertStringContainsString("void {$number}, and the date is due again", $said($invoice));

        $draft = $this->make($entry)->document;
        $this->assertStringContainsString("Journal draft {$draft->id} was made for it. Change", $said($entry));
        $number = app(JournalDrafts::class)->post($draft)->number;
        $this->assertStringContainsString("{$number} was posted for it. Correct that entry instead.", $said($entry));

        $this->dates()->skip($skipped, self::DUE, 1);
        $this->assertStringContainsString('was skipped, and a skip is final', $said($skipped));
        $expense = $this->recordExpense($this->expenseForm(['amount_minor' => 12000]), 'the one');
        $this->dates()->link($linked, self::DUE, 1, $expense);
        $this->assertStringContainsString("Expense {$expense->id} is the one", $said($linked));
    }

    public function test_the_documents_own_refusals_are_passed_on_all_at_once(): void
    {
        $schedule = $this->makeSchedule();
        $this->make($this->makeSchedule('bill', ['name' => 'The same vendor']), typed: ['number' => 'A-1']);

        $refused = $this->assertRefusedFor([Reasons::BEFORE_PAYABLES_START, Reasons::DATE_IN_CLOSED_BOOKS, Reasons::DUPLICATE_BILL_NUMBER, Reasons::AMOUNT_NOT_ABOVE_ZERO, Reasons::ZERO_LINE], fn () => $this->make($schedule, typed: ['bill_date' => '2026-12-31', 'number' => 'A-1', 'total_minor' => 0]), 'all at once');
        $form = $this->dates()->preview($schedule, self::DUE, 1, ['bill_date' => '2026-12-31', 'number' => 'A-1', 'total_minor' => 0])['form'];
        $this->assertSame($refused->reasons(), array_map(static fn ($refusal): string => $refusal->reason, app(Bills::class)->preview($form)['refusals']));
    }

    public function test_a_due_date_in_closed_books_takes_the_first_open_date_and_the_answer_keeps_it(): void
    {
        $schedules = [$this->makeSchedule('expense', ['first_date' => '2027-03-20', 'times' => 1]), $this->makeSchedule('invoice', ['first_date' => '2027-03-20', 'times' => 1]), $this->makeSchedule('journal', ['first_date' => '2027-03-20', 'times' => 1])];
        app(Lock::class)->close('2027-04-30');

        foreach ($schedules as $schedule) {
            $made = $this->make($schedule, due: '2027-03-20');
            $this->assertSame('2027-05-01', substr((string) ($made->document->expense_date ?? $made->document->issue_date ?? $made->document->entry_date), 0, 10), $schedule->kind);
            $this->assertSame('2027-03-20', substr((string) $made->occurrence->due_date, 0, 10));
        }

        $typed = $this->makeSchedule('expense', ['name' => 'Typed back', 'first_date' => '2027-03-20']);
        $this->assertRefusedFor([Reasons::DATE_IN_CLOSED_BOOKS], fn () => $this->make($typed, typed: ['expense_date' => '2027-03-20'], due: '2027-03-20'));
    }

    public function test_a_schedule_to_repair_makes_nothing_and_can_be_skipped(): void
    {
        $retired = ['6010' => 'bill', '6060' => 'expense', '6020' => 'journal'];
        $schedules = array_map(fn (string $kind): Schedule => $this->makeSchedule($kind), $retired);

        foreach (array_keys($retired) as $code) {
            // As a restore or an older book may have it: the chart itself asks for a balance of $0.00 first.
            LedgerAccount::query()->whereKey($this->accountId((string) $code))->update(['retired_at' => now()]);
        }

        foreach ($schedules as $schedule) {
            $this->assertRefusedFor([Reasons::RETIRED_ACCOUNT], fn () => $this->make($schedule), $schedule->kind);
            $this->assertSame('skipped', $this->dates()->skip($schedule, self::DUE, 1)->answer);
        }

        $this->assertSame([], $this->due());
    }

    public function test_a_bill_is_made_again_only_after_its_void_and_an_old_window_gets_the_first(): void
    {
        $schedule = $this->makeSchedule();
        $first = $this->make($schedule)->document;
        $this->voidBill($first);
        $this->assertSame([['Rent', self::DUE, 2]], $this->due());
        $this->assertSame($first->id, $this->make($schedule)->document->id, 'the old window, once it is void');
        $this->assertRefusedFor([Reasons::ATTEMPT_IS_OVER], fn () => $this->dates()->skip($schedule, self::DUE, 1), 'an old window that skips');

        $second = $this->make($schedule, 2)->document;
        $this->assertNotSame($first->id, $second->id);
        $this->assertSame([[$schedule->id, self::DUE, 1, 'made', 'vendor_bill', $first->id], [$schedule->id, self::DUE, 2, 'made', 'vendor_bill', $second->id]], $this->answers());
        $this->assertSame([self::DUE.": made Bill {$first->id} void, made Bill {$second->id} stands"], $this->past($schedule));
        $this->assertStringContainsString('1 schedule and 2 answered dates checked', $this->assertTheBooksCheck());
    }

    public function test_an_invoice_is_made_again_after_its_draft_is_discarded_or_its_invoice_is_void(): void
    {
        $schedule = $this->makeSchedule('invoice');
        $first = $this->make($schedule)->document;
        app(InvoiceDrafts::class)->discard($first);
        $this->assertRefusedFor([Reasons::ATTEMPT_IS_OVER], fn () => $this->make($schedule), 'a window still open on the first');
        $this->assertSame(0, InvoiceDraft::query()->count());

        $second = $this->make($schedule, 2)->document;
        $invoice = app(Invoices::class)->issue($second);
        $this->assertSame($schedule->id, app(Answers::class)->naming($invoice)?->schedule_id, 'the invoice says so');
        app(DocumentVoids::class)->voidInvoice($invoice, '2027-05-10', 'Not wanted', md5('void'));
        $this->assertSame($second->id, $this->make($schedule, 2)->document->id, 'the second window, once it is void');
        $third = $this->make($schedule, 3)->document;

        $this->assertSame([self::DUE.": made Invoice draft {$first->id} discarded, made {$invoice->number} void, made Invoice draft {$third->id} stands"], $this->past($schedule));
        $this->assertTheBooksCheck();
    }

    public function test_an_entry_is_made_again_after_its_draft_is_discarded_and_not_after_a_reversal(): void
    {
        $schedule = $this->makeSchedule('journal');
        $drafts = app(JournalDrafts::class);
        $drafts->discard($this->make($schedule)->document);
        $entry = $drafts->post($this->make($schedule, 2)->document);
        $this->assertSame(2, app(Answers::class)->naming($entry)?->attempt);
        $reversal = app(Reversal::class)->reverse($entry, '2027-05-10');
        $drafts->copyFromEntry($entry);

        $this->assertNull(app(Answers::class)->naming($reversal));
        $this->assertSame([], $this->due());
        $this->assertRefusedFor([Reasons::DATE_ANSWERED], fn () => $this->make($schedule, 3));
        $this->assertTheBooksCheck();
    }

    public function test_an_entrys_draft_may_be_given_a_date_to_reverse_on_and_its_date_stays_answered(): void
    {
        $schedule = $this->makeSchedule('journal');
        $drafts = app(JournalDrafts::class);
        $draft = $this->make($schedule)->document;
        $this->assertNull($draft->reverse_on, 'a schedule has none to give');
        $lines = $draft->lines()->get()->map(static fn ($line): array => $line->only(['account_id', 'amount_minor', 'contact_id', 'memo']))->all();
        $drafts->update($draft->id, 1, self::DUE, $draft->memo, $lines, '2027-06-01');
        $entry = $drafts->post($draft->id);

        $this->assertSame('2027-06-01', $entry->reversedBy->entry_date);
        $this->assertSame([$draft->id, []], [$this->make($schedule)->document->id, $this->due()]);
        $this->assertRefusedFor([Reasons::DATE_ANSWERED], fn () => $this->make($schedule, 2));
        $this->assertTheBooksCheck();
    }

    public function test_an_expense_within_seven_days_is_offered_and_linked(): void
    {
        $schedule = $this->makeSchedule('expense', ['first_date' => '2027-05-03']);
        $form = fn (string $date, array $fields = []): array => $this->expenseForm($fields + ['expense_date' => $date, 'amount_minor' => 12000]);
        $before = $this->recordExpense($form('2027-04-26'), 'seven before');
        $after = $this->recordExpense($form('2027-05-10'), 'seven after');
        $others = [
            $this->recordExpense($form('2027-04-25'), 'eight before'), $this->recordExpense($form('2027-05-11'), 'eight after'),
            $this->recordExpense($form('2027-05-03', ['amount_minor' => 12001]), 'a cent more'), $this->recordExpense($form('2027-05-03', ['contact_id' => $this->vendor('Corliss Fuel and Auto')->id]), 'another vendor'),
            $this->recordExpense($form('2027-05-03', ['contact_id' => null]), 'no vendor'), $this->recordRefund($form('2027-05-03'), 'a refund'),
        ];
        $void = $this->recordExpense($form('2027-05-03'), 'void');
        $this->voidOf($void);
        $offered = static fn (): array => array_map(static fn ($line): array => array_map(static fn (Expense $expense): int => $expense->id, $line->mayBe), app(DueList::class)->on('2027-05-10'));
        $this->assertSame([[$before->id, $after->id]], $offered());

        foreach ([...$others, $void] as $expense) {
            $this->assertRefusedFor([Reasons::LINK_DOES_NOT_FIT], fn () => $this->dates()->link($schedule, '2027-05-03', 1, $expense), "expense {$expense->id}");
        }

        $this->assertRefusedFor([Reasons::LINK_DOES_NOT_FIT], fn () => $this->dates()->link($schedule, '2027-05-03', 1, 9999), 'none');
        $entries = LedgerEntry::query()->count();
        $answer = $this->dates()->link($schedule, '2027-05-03', 1, $before);
        $again = $this->dates()->link($schedule, '2027-05-03', 1, $before->id);
        $this->assertSame(['linked', $answer->id, false, $entries], [$answer->answer, $again->id, $again->wasRecentlyCreated, LedgerEntry::query()->count()]);
        $this->assertRefusedFor([Reasons::DATE_ANSWERED], fn () => $this->dates()->link($schedule, '2027-05-03', 1, $after), 'another one');
        $this->assertSame([], $this->due());
        $this->assertSame($schedule->id, app(Answers::class)->naming($before)?->schedule_id);

        // The one linked is no longer offered to another schedule, nor taken by it; once void, its date is due again.
        $second = $this->makeSchedule('bill', ['name' => 'The same amount', 'contact_id' => $this->vendor()->id, 'first_date' => '2027-05-03'], [['6060', 12000]]);
        $this->assertSame([[$after->id]], $offered());
        $refused = $this->assertRefusedFor([Reasons::LINK_EXPENSE_NAMED], fn () => $this->dates()->link($second, '2027-05-03', 1, $before));
        $this->assertSame("Expense {$before->id} answers May 3, 2027 of Hosting already, and an expense answers one date.", $refused->getMessage());
        $this->assertSame('linked', $this->dates()->link($second, '2027-05-03', 1, $after)->answer, 'a bill that was paid at once');
        $this->voidOf($before);
        $this->assertSame([['Hosting', '2027-05-03', 2]], $this->due());
        $this->assertTheBooksCheck();
    }

    public function test_a_schedule_with_no_contact_or_no_amount_and_a_draft_are_not_linked(): void
    {
        $expense = $this->recordExpense($this->expenseForm(['amount_minor' => 12000]), 'an expense');

        foreach ([$this->makeSchedule('expense', ['contact_id' => null]), $this->makeSchedule('expense', [], [['6060', null]]), $this->makeSchedule('invoice'), $this->makeSchedule('journal')] as $schedule) {
            $this->assertRefusedFor([Reasons::LINK_NOT_OFFERED], fn () => $this->dates()->link($schedule, self::DUE, 1, $expense), $schedule->name);
        }

        $this->assertSame([[], [], [], []], array_column(app(DueList::class)->on('2027-05-10'), 'mayBe'));
    }

    public function test_an_expense_a_schedule_made_is_not_offered_to_another(): void
    {
        $this->make($this->makeSchedule('expense'));
        $this->makeSchedule('expense', ['name' => 'Hosting too']);
        $this->assertSame([[]], array_column(app(DueList::class)->on('2027-05-10'), 'mayBe'));
    }

    public function test_a_skip_is_final_and_keeps_its_first_reason(): void
    {
        $schedule = $this->makeSchedule();
        $this->assertRefusedFor([Reasons::TOO_LONG], fn () => $this->dates()->skip($schedule, self::DUE, 1, str_repeat('a', 501)));
        $first = $this->dates()->skip($schedule, self::DUE, 1, '  On holiday ');
        $again = $this->dates()->skip($schedule, self::DUE, 1, 'Another reason');

        $this->assertSame(['On holiday', $first->id, 'On holiday'], [$first->reason, $again->id, $again->reason]);
        $this->assertRefusedFor([Reasons::DATE_ANSWERED], fn () => $this->make($schedule, 1));
        $this->assertRefusedFor([Reasons::DATE_ANSWERED], fn () => $this->make($schedule, 2));
        $this->assertSame([self::DUE.': skipped stands'], $this->past($schedule));
    }

    public function test_what_is_made_is_what_the_schedule_says_now(): void
    {
        $schedule = $this->makeSchedule();
        app(Schedules::class)->change($schedule, 1, $this->scheduleForm('bill', [], [['6010', 90000]]));
        $this->assertSame(90000, $this->make($schedule)->document->total_minor, 'given as it was read before the change');
    }

    public function test_a_schedule_changed_between_the_asking_and_the_lock_is_refused(): void
    {
        $schedule = $this->makeSchedule();
        $this->onceItBegins(static fn () => DB::table('schedules')->where('id', $schedule->id)->update(['version' => 2]));
        $this->assertRefusedFor([Reasons::SCHEDULE_CHANGED_ELSEWHERE], fn () => $this->make($schedule));
    }

    public function test_a_date_answered_between_the_asking_and_the_lock_takes_the_document_back(): void
    {
        $schedule = $this->makeSchedule();
        $this->onceItBegins(fn () => $this->answer($schedule, self::DUE, 'skipped'));
        $this->assertRefusedFor([Reasons::DATE_ANSWERED], fn () => $this->make($schedule), 'no bill is left without its answer');
    }

    public function test_a_document_with_the_key_and_no_answer_is_a_fault_and_not_an_answer(): void
    {
        $schedule = $this->makeSchedule('expense');
        app(Expenses::class)->record($this->expenseForm(), DueDates::requestKey($schedule->id, self::DUE, 1));
        $this->expectException(LogicException::class);
        $this->make($schedule);
    }

    public function test_the_schedules_row_is_held_first_then_the_documents_own_order(): void
    {
        $with = fn (string $kind, array $fields = [], ?array $lines = null): Schedule => $this->makeSchedule($kind, $fields, $lines);
        $form = $this->scheduleForm('journal');
        $form['lines'][0]['contact_id'] = $this->vendor('Corliss Fuel and Auto')->id;
        $form['lines'][1]['contact_id'] = $this->vendor()->id;
        $schedules = ['bill' => $with('bill'), 'expense' => $with('expense'), 'invoice' => $with('invoice'), 'journal' => app(Schedules::class)->create('journal', $form)];
        $expense = $this->recordExpense($this->expenseForm(['amount_minor' => 12000]), 'the one');
        $this->showLocksInQueries();
        $contacts = [$this->vendor()->id, $this->vendor('Corliss Fuel and Auto')->id];
        sort($contacts);

        foreach ($schedules as $kind => $schedule) {
            $locks = $this->locksOf(fn () => $this->make($schedule));
            $wanted = [['schedules', $schedule->id], ...array_map(static fn (int $id): array => ['contacts', $id], $kind === 'journal' ? $contacts : [$schedule->contact_id]), ['sequences', 'journal']];
            $this->assertSame($wanted, array_map(static fn (array $lock): array => array_slice($lock, 0, 2), array_slice($locks, 0, count($wanted))), $kind);
            $this->assertNotContains('schedules', array_column(array_slice($locks, 1), 0));

            // Sent again it is answered before any lock.
            $this->assertSame([], $this->locksOf(fn () => $this->make($schedule)));
        }

        $link = $this->makeSchedule('expense', ['name' => 'Linked']);
        $this->assertSame([['schedules', $link->id], ['contacts', $link->contact_id], ['expenses', $expense->id]], array_map(static fn (array $lock): array => array_slice($lock, 0, 2), $this->locksOf(fn () => $this->dates()->link($link, self::DUE, 1, $expense))));
        $skip = $this->makeSchedule();
        $this->assertSame([['schedules', $skip->id]], array_map(static fn (array $lock): array => array_slice($lock, 0, 2), $this->locksOf(fn () => $this->dates()->skip($skip, self::DUE, 1))));
    }

    /** Nothing is read plainly in the transaction before every lock is held: on MySQL such a read would fix what is seen. */
    #[DataProvider('kinds')]
    public function test_nothing_is_read_plainly_before_the_locks_are_held(string $kind): void
    {
        $schedule = $this->makeSchedule($kind);
        $this->showLocksInQueries();
        $before = [];
        $held = false;
        DB::listen(static function (QueryExecuted $query) use (&$before, &$held): void {
            if (! $held && $query->connection->transactionLevel() > 0 && str_starts_with(strtolower($query->sql), 'select')) {
                $before[] = strtolower($query->sql);
                $held = in_array('journal', $query->bindings, true);
            }
        });
        $this->make($schedule);
        $this->assertTrue($held);

        foreach ($before as $sql) {
            $this->assertStringContainsString('for update', $sql);
        }
    }

    public function test_a_draft_made_from_a_schedule_stops_the_year_close_as_any_draft(): void
    {
        $this->travelTo('2028-01-10 12:00:00');
        $schedule = $this->makeSchedule('journal', ['first_date' => '2027-12-31', 'times' => 1]);
        $other = $this->makeSchedule('expense', ['first_date' => '2027-12-31']);
        $draft = $this->make($schedule, due: '2027-12-31')->document;
        $close = app(YearClose::class);
        $this->assertFalse($close->checklist(2027)['drafts_dated_in_year']->passes ?? $this->fail('the item is asked'));

        app(JournalDrafts::class)->post($draft);
        $this->assertTrue($close->checklist(2027)['drafts_dated_in_year']->passes);
        $this->assertSame([$other->id], array_map(static fn ($line): int => $line->schedule->id, app(DueList::class)->on('2027-12-31')), 'what is still due as the year ends is a reading, and stops nothing');
        $close->close(2027);
        $this->assertSame('2028-01-01', app(DueList::class)->on('2027-12-31')[0]->offeredDate);
    }

    public function test_a_document_not_from_a_schedule_answers_nothing(): void
    {
        $answers = app(Answers::class);
        $this->assertNull($answers->naming($this->recordBill($this->billForm(), 'a bill')));
        $this->assertNull($answers->naming(app(JournalDrafts::class)->create('2027-05-05', null, [])));
        $this->assertNull($answers->naming(LedgerEntry::query()->firstOrFail()));
        $this->assertSame(0, Invoice::query()->count());
        $this->assertSame([], app(ScheduleHistory::class)->of($this->makeSchedule()));
    }

    /** Do this once, as the next transaction begins: what was asked before it is then no longer so. It is rolled back with the refusal. */
    private function onceItBegins(Closure $then): void
    {
        $done = false;
        Event::listen(TransactionBeginning::class, static function () use (&$done, $then): void {
            if (! $done) {
                $done = true;
                $then();
            }
        });
    }
}
