<?php

namespace Tests\Feature\Recurring;

use App\Banking\BankCheck;
use App\Bills\BillPaymentReading;
use App\Bills\Payables;
use App\Expenses\ExpenseFilter;
use App\Expenses\ExpenseList;
use App\Expenses\PaidToVendors;
use App\History\Action;
use App\Invoicing\Receivables;
use App\Invoicing\RequestKeys;
use App\Invoicing\Settlements;
use App\Journal\JournalDrafts;
use App\Ledger\Balances;
use App\Ledger\Dates;
use App\Ledger\Reasons;
use App\Ledger\Refused;
use App\Ledger\Reports\BalanceSheet;
use App\Ledger\Reports\ByContact;
use App\Ledger\Reversal;
use App\Ledger\YearClose;
use App\Models\BankImport;
use App\Models\BankLine;
use App\Models\BankMatch;
use App\Models\BillApplication;
use App\Models\BillPayment;
use App\Models\Contact;
use App\Models\CustomerPayment;
use App\Models\DocumentVoid;
use App\Models\Expense;
use App\Models\HistoryEntry;
use App\Models\Invoice;
use App\Models\InvoiceDraft;
use App\Models\JournalDraft;
use App\Models\LedgerAccount;
use App\Models\LedgerEntry;
use App\Models\LedgerLine;
use App\Models\LockChange;
use App\Models\Schedule;
use App\Models\ScheduleOccurrence;
use App\Models\Transfer;
use App\Models\VendorBill;
use App\Recurring\Answers;
use App\Recurring\DueLine;
use App\Recurring\DueList;
use App\Recurring\MadeFromSchedule;
use App\Recurring\PastAnswer;
use App\Recurring\Repair;
use App\Recurring\ScheduleDates;
use App\Recurring\ScheduleForms;
use App\Recurring\ScheduleHistory;
use App\Recurring\SchedulesCheck;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\ComparesLarkspurBillsReadings;
use Tests\Support\ReplaysLarkspurRecurring;
use Tests\TestCase;

/**
 * The recurring documents fixture (tests/Support/LarkspurRecurring) replayed
 * through the services on top of every earlier one: its events and its year
 * close on their days, each attempt with its outcome and reasons, and every
 * figure of expected.json that the app can be asked for.
 *
 * Not compared, since they are no figures of the app's: about, plan_figures (the
 * plan's own, worked from sections that are), earlier_figures and checks (the
 * fixture's word about itself), and the counts of its events and attempts.
 */
class LarkspurRecurringReplayTest extends TestCase
{
    use ComparesLarkspurBillsReadings;
    use ReplaysLarkspurRecurring;
    use RunsOnEngines;

    /** What the fixture calls each refusal => what the app does. */
    private const REASONS = [
        'date_answered' => [Reasons::DATE_ANSWERED],
        'date_not_due_yet' => [Reasons::DATE_NOT_DUE_YET],
        'attempt_is_over' => [Reasons::ATTEMPT_IS_OVER],
        'not_a_schedule_date' => [Reasons::NOT_A_SCHEDULE_DATE],
        // The form's one line has no amount either, and the expense's own rules say so beside it.
        'amount_not_above_zero' => [Reasons::AMOUNT_NOT_ABOVE_ZERO, Reasons::AMOUNT_INVALID],
        'already_reversed' => [Reasons::ALREADY_REVERSED],
        'checklist_failed' => [Reasons::CHECKLIST_FAILED],
        'date_in_closed_books' => [Reasons::DATE_IN_CLOSED_BOOKS],
        'schedule_changed_elsewhere' => [Reasons::SCHEDULE_CHANGED_ELSEWHERE],
        'retired_account' => [Reasons::RETIRED_ACCOUNT],
        'reverse_on_not_after_entry' => [Reasons::REVERSE_ON_NOT_AFTER_ENTRY],
    ];

    /** @var array<string, mixed> expected.json */
    private array $said;

    /** @var list<string> */
    private array $attempted = [];

    /** @var array<string, true> the days whose first list was compared */
    private array $dueOnDays = [];

    public function test_the_recurring_fixture_replays_through_the_services(): void
    {
        $this->said = self::recurringFixture('expected');
        $states = array_column($this->said['after_each_event'], null, 'event');
        $attempts = self::recurringFixture()['not_posted'];
        $events = self::recurringFixture()['events'];
        $this->assertSame([37, 21, 20, 14], [count($events), count($attempts), count($this->said['entries']), count($this->said['schedule_occurrences'])]);
        $this->assertSame(array_column($events, 'key'), array_keys($states));
        $lastOfDay = array_column($events, 'key', 'done_on');
        $lastEntry = 0;

        $this->replayLarkspurRecurring(
            function (array $event) use (&$lastEntry): void {
                $lastEntry = (int) LedgerEntry::query()->max('id');

                if (! isset($this->dueOnDays[$event['done_on']])) {
                    $this->dueOnDays[$event['done_on']] = true;
                    $this->assertDue($event['done_on'], 'on_opening');
                }

                if (in_array($event['type'], ['make', 'link', 'skip'], true)) {
                    $this->assertTheLineItWasOpenedFrom($event);
                }
            },
            function (array $event) use ($states, $attempts, $lastOfDay, &$lastEntry): void {
                $key = $event['key'];

                if ($event['type'] === null) {
                    $this->assertTheClose($this->said['year_closes'][$key]);
                } else {
                    $this->assertWhatStandsAfter($event, $states[$key], $lastEntry);
                }

                $this->assertSame([[], []], [app(SchedulesCheck::class)->run(), app(BankCheck::class)->run()], "the checks after {$key}");

                foreach ($attempts as $attempt) {
                    if ($attempt['after'] === $key) {
                        $this->attempt($attempt);
                    }
                }

                // The close comes after the last event of its day, and moves the date offered.
                if (($lastOfDay[$event['done_on'] ?? ''] ?? null) === $key && $key !== 'post-insurance-dec' || $event['type'] === null) {
                    $day = $event['done_on'] ?? $event['changed_on'];
                    $this->travelTo("{$day} 12:00:00");
                    $this->assertDue($day, 'at_the_end');
                }
            },
        );

        $this->assertEqualsCanonicalizing(array_column($attempts, 'key'), $this->attempted);
        $this->assertSame(array_keys($this->said['due_lists']), array_keys($this->dueOnDays));
        $this->assertTheSchedulesAndTheirAnswers();
        $this->assertTheDrafts();
        $this->assertTheBillsAndWhatPaidThem();
        $this->assertTheExpensesAndTheRest();
        $this->assertTheBanksPart();
        $this->assertTheEntries();
        $this->assertTheBooks();

        foreach (['anvil:ledger:check', 'anvil:documents:check'] as $check) {
            [$exit, $output] = $this->artisanRun($check);
            $this->assertSame(0, $exit, $output);
        }

        $this->assertStringContainsString('PASS: 5 schedules and 14 answered dates checked', $output);
        $this->assertStringNotContainsString('NOTE', $output);
    }

    private static function day(mixed $date): ?string
    {
        return $date === null ? null : Dates::plain((string) $date);
    }

    /** @return array<string, mixed> a due line as the fixture writes it */
    private static function line(DueLine $line): array
    {
        return [
            'schedule' => $line->schedule->name, 'schedule_id' => $line->schedule->id, 'due_date' => $line->dueDate, 'attempt' => $line->attempt, 'offered_date' => $line->offeredDate, 'date_moved' => $line->dateMoved(),
            'amount' => $line->amount?->minor(), 'may_be' => array_map(static fn (Expense $expense): string => $expense->label(), $line->mayBe), 'to_repair' => array_map(static fn (Repair $repair): string => $repair->name, $line->toRepair),
        ];
    }

    private function assertDue(string $day, string $when): void
    {
        $due = array_map(self::line(...), app(DueList::class)->on($day));
        $this->assertSame($this->said['due_lists'][$day][$when], $due, "what is due on {$day}, {$when}");
        $this->assertCount($this->said['due_counts'][$day][$when], $due);
    }

    /** @param array<string, mixed> $event */
    private function assertTheLineItWasOpenedFrom(array $event): void
    {
        $answer = array_column($this->said['schedule_occurrences'], null, 'key')[$event['key']];
        $lines = array_filter(array_map(self::line(...), app(DueList::class)->on($event['done_on'])), static fn (array $line): bool => [$line['schedule'], $line['due_date']] === [$answer['schedule'], $answer['due_date']]);
        $this->assertSame([$answer['due_line']], array_values($lines), "the due line of {$event['key']}");
    }

    /** @param array<string, mixed> $event @param array<string, mixed> $want */
    private function assertWhatStandsAfter(array $event, array $want, int $lastEntry): void
    {
        $on = $event['done_on'];
        $balance = fn (string $code): int => (int) DB::table('ledger_lines')->where('account_id', $this->accountId($code))->where('entry_date', '<=', $on)->sum('amount_minor');
        $numbers = LedgerEntry::query()->where('id', '>', $lastEntry)->orderBy('id')->pluck('number')->all();
        $this->assertSame($want, [
            'event' => $event['key'], 'on' => $on, 'made' => $this->whatWasMade($event, $numbers), 'entries' => $numbers,
            'dates_due' => count(app(DueList::class)->on($on)), 'receivables' => $balance('1200'), 'payables' => -$balance('2100'),
        ], "after {$event['key']}");
    }

    /** What an event made, in the fixture's words, read from the rows. @param array<string, mixed> $event @param list<string> $numbers */
    private function whatWasMade(array $event, array $numbers): string
    {
        $key = $event['key'];
        $entries = implode(' and ', $numbers);

        return match ($event['type']) {
            'schedule' => "schedule {$this->replayedSchedules[$key]->id}",
            'change_schedule' => sprintf('schedule %d, version %d', $this->replayedSchedules[$event['schedule']]->id, Schedule::query()->findOrFail($this->replayedSchedules[$event['schedule']]->id)->version),
            'retire_schedule' => "schedule {$this->replayedSchedules[$event['schedule']]->id} retired",
            'retire_account' => LedgerAccount::query()->whereNotNull('retired_at')->where('code', $event['account'])->value('code').' retired',
            'make' => self::saidOf($this->replayedMakes[$key]),
            'link', 'skip' => "occurrence {$this->replayedAnswers[$key]->id}",
            'discard_draft' => sprintf('invoice draft %d discarded', $this->replayedMakes[$event['draft_of']]->document->id),
            'issue_invoice' => Invoice::query()->findOrFail($this->replayedInvoices[$key])->number." ({$entries})",
            'post_draft' => sprintf('journal draft %d (%s)', $this->replayedMakes[$event['draft_of']]->document->id, $entries),
            'reversing_entry' => sprintf('journal draft %d (%s)', LedgerEntry::query()->where('number', $numbers[0])->sole()->source_id, $entries),
            'bill' => "Bill {$this->replayedBills[$key]} ({$entries})",
            'bill_payment' => "Bill payment {$this->replayedBillPayments[$key]} ({$entries})",
            'void' => "void {$this->replayedVoids[$key]} ({$entries})",
            'transfer' => "Transfer {$this->replayedTransfers[$key]} ({$entries})",
            'typed_lines' => 'import '.BankLine::query()->findOrFail($this->typedBillLines[$key])->bank_import_id,
            'expense' => "Expense {$this->replayedExpenses[$key]} ({$entries}) and match {$this->replayedMatches[$key]}",
            'payment' => "customer payment {$this->replayedPayments[$key]} ({$entries})",
        };
    }

    private static function saidOf(MadeFromSchedule $made): string
    {
        $document = $made->document;

        return match (true) {
            $document instanceof VendorBill, $document instanceof Expense => "{$document->label()} ({$document->entry->number})",
            $document instanceof InvoiceDraft => "invoice draft {$document->id}",
            default => "journal draft {$document->id}",
        }." and occurrence {$made->occurrence->id}";
    }

    /** @param array<string, mixed> $want */
    private function assertTheClose(array $want): void
    {
        $change = LockChange::query()->orderByDesc('id')->firstOrFail();
        $history = HistoryEntry::query()->where('action', Action::YEAR_CLOSED)->orderByDesc('id')->firstOrFail()->new_values['record'];
        $this->assertSame([$want['changed_on'], $want['closed_through'], $want['fiscal_year']], [$change->changed_at->toDateString(), self::day($change->closed_through), $change->fiscal_year]);
        $this->assertEquals($want['checklist'], $change->checklist);
        $said = array_intersect_key($want, array_flip(['entries_posted', 'last_number', 'trial_balance_totals', 'net_income_of_the_year']));
        $this->assertSame($said, $history);
        $this->assertSame([$want['entries_posted'], $want['last_number'], $want['closing_entries']], [LedgerEntry::query()->count(), LedgerEntry::query()->orderByDesc('id')->value('number'), LedgerEntry::query()->count() - $want['entries_posted']]);
        // Said beside the close, and no item of its checklist.
        $this->assertSame($want['said_beside_it'], ['dates_still_due' => array_map(self::line(...), app(DueList::class)->on($want['closed_through'])), 'bills_open' => count(app(Payables::class)->owedOn($want['closed_through'])->bills)]);
    }

    /** @param array<string, mixed> $attempt */
    private function attempt(array $attempt): void
    {
        $expected = array_column($this->said['not_posted'], null, 'key')[$attempt['key']];
        $this->travelTo("{$attempt['attempted_on']} 12:00:00");
        $this->attempted[] = $attempt['key'];
        $of = array_column(self::recurringFixture()['events'], null, 'key')[$attempt['of'] ?? ''] ?? null;
        $rows = static fn (): array => array_map(static fn (string $table): int => DB::table($table)->count(), [
            'schedules', 'schedule_lines', 'schedule_occurrences', 'vendor_bills', 'vendor_bill_lines', 'expenses', 'expense_lines', 'invoice_drafts', 'journal_drafts', 'voids', 'ledger_entries', 'ledger_lines', 'activity_history', 'lock_changes',
        ]);
        $next = [];
        $draft = null;

        if ($attempt['action'] === 'reversing_entry') {
            // The attempt is to post, so its draft is here before it, and is taken out again after it: the story has no such draft.
            foreach (['journal_drafts', 'journal_draft_lines'] as $table) {
                $next[$table] = (int) DB::table($table)->max('id') + 1;
            }

            DB::beginTransaction();
            $draft = $this->draftToReverse($attempt['reversing_entry']);
        }

        $try = fn (): string => match ($attempt['action']) {
            'make' => self::saidOf($this->makeFromTheFixture($attempt['make'])),
            'skip' => 'occurrence '.$this->skipFromTheFixture($attempt['skip'])->id,
            'change_schedule' => 'version '.$this->changeFromTheFixture($attempt['change_schedule'])->version,
            'reverse' => 'entry '.app(Reversal::class)->reverse(LedgerEntry::query()->where('memo', 'December\'s bookkeeping, not yet billed')->sole(), $attempt['reverse']['date'], $attempt['reverse']['memo'])->id,
            'reversing_entry' => 'entry '.app(JournalDrafts::class)->post($draft)->id,
            'year_close' => 'close '.app(YearClose::class)->close($attempt['year_close']['fiscal_year'])->id,
            'repeat' => match ($of['type']) {
                'make' => self::saidOf($this->makeFromTheFixture($of)),
                'link' => 'occurrence '.$this->linkFromTheFixture($of)->id,
                'skip' => 'occurrence '.$this->skipFromTheFixture($of)->id,
                'reversing_entry' => vsprintf('journal draft %d (%s and %s)', array_map(static fn (JournalDraft|LedgerEntry $row): int|string => $row instanceof JournalDraft ? $row->id : $row->number, $this->accrual($of))),
            },
        };
        $before = $rows();

        if ($attempt['action'] === 'year_close') {
            $checklist = array_map(static fn ($result): mixed => $result->value, app(YearClose::class)->checklist($attempt['year_close']['fiscal_year']));
            $this->assertEquals($expected['checklist_then'], $checklist);
            $this->assertSame($expected['drafts_named'], JournalDraft::query()->whereNull('posted_entry_id')->whereYear('entry_date', 2027)->pluck('id')->map(static fn (int $id): string => "journal draft {$id}")->all());
        }

        try {
            $given = $try();
            $this->assertSame([$attempt['outcome'], $expected['returns']], ['returns_existing', $given], $attempt['key']);
        } catch (Refused $refused) {
            $this->assertSame('refused', $attempt['outcome'], "{$attempt['key']}: {$refused->getMessage()}");
            $this->assertSame(array_merge(...array_map(static fn (string $reason): array => self::REASONS[$reason], $attempt['refused_because'])), $refused->reasons(), $attempt['key']);
        }

        $this->assertSame($before, $rows(), "{$attempt['key']} wrote nothing");

        if ($draft !== null) {
            $this->assertEquals([null, 1], [$draft->fresh()->posted_entry_id, $draft->fresh()->version], "{$attempt['key']} left its draft as it was");
            $this->assertEquals($refused->refusals(), app(JournalDrafts::class)->preview($draft)['refusals'], "{$attempt['key']}, asked first");
            DB::rollBack();

            foreach ($this->onMysqlFamily() ? $next : [] as $table => $id) {
                // A server does not give back the ids of rows that were rolled back.
                DB::statement("alter table {$table} auto_increment = {$id}");
            }
        }
    }

    private function assertTheSchedulesAndTheirAnswers(): void
    {
        $through = array_column($this->said['schedules'], 'dates_shown_through', 'id');
        $this->assertSame($this->said['schedules'], Schedule::query()->with('contact')->orderBy('id')->get()->map(fn (Schedule $schedule): array => [
            'id' => $schedule->id, 'key' => array_search($schedule->id, array_map(static fn (Schedule $made): int => $made->id, $this->replayedSchedules), true), 'kind' => $schedule->kind, 'name' => $schedule->name, 'contact' => $schedule->contact?->name,
            'every' => $schedule->every, 'unit' => $schedule->unit, 'first_date' => self::day($schedule->first_date), 'last_date' => self::day($schedule->last_date), 'times' => $schedule->times, 'amount' => app(ScheduleForms::class)->amount($schedule), 'version' => $schedule->version,
            'made_on' => $schedule->created_at->toDateString(), 'retired_on' => $schedule->retired_at?->toDateString(), 'dates' => ScheduleDates::of($schedule)->through($through[$schedule->id]), 'dates_shown_through' => $through[$schedule->id],
        ])->all());

        $change = HistoryEntry::query()->where('action', Action::SCHEDULE_CHANGED)->sole();
        $this->assertSame($this->said['schedule_changes'], [[
            'schedule' => $change->new_values['name'], 'key' => 'change-draw', 'from_version' => $change->old_values['version'], 'amount_was' => $change->old_values['lines'][0]['amount_minor'], 'amount_is' => $change->new_values['lines'][0]['amount_minor'], 'done_on' => $change->happened_at->toDateString(),
        ]]);

        $keys = [...array_map(static fn (MadeFromSchedule $made): int => $made->occurrence->id, $this->replayedMakes), ...array_map(static fn (ScheduleOccurrence $row): int => $row->id, $this->replayedAnswers)];
        $past = [];

        foreach (Schedule::query()->get() as $schedule) {
            foreach (app(ScheduleHistory::class)->of($schedule) as $date) {
                foreach ($date->answers as $answer) {
                    $past[$answer->occurrence->id] = $answer;
                }
            }
        }

        ksort($past);
        // The due line each was opened from was compared when it was answered.
        $this->assertSame(array_map(static fn (array $row): array => array_diff_key($row, ['due_line' => 0, 'document' => 0]), $this->said['schedule_occurrences']), array_values(array_map(static fn (PastAnswer $answer): array => [
            'id' => $answer->occurrence->id, 'key' => array_search($answer->occurrence->id, $keys, true), 'schedule' => $answer->occurrence->schedule->name, 'schedule_id' => $answer->occurrence->schedule_id, 'due_date' => self::day($answer->occurrence->due_date), 'attempt' => $answer->occurrence->attempt,
            'answer' => $answer->occurrence->answer, 'document_type' => $answer->occurrence->document_type, 'document_id' => $answer->occurrence->document_id, 'reason' => $answer->occurrence->reason, 'recorded_on' => $answer->occurrence->recorded_at->toDateString(), 'stands_at_the_end' => $answer->stands(),
        ], $past)));

        // What each names now, which for an issued or posted draft is what it became.
        $this->assertSame([
            'Bill 10 stands', 'Invoice draft 17 discarded', 'INV-1060 stands', 'Expense 34 stands', 'J-0235 stands', 'Expense 35 stands', 'Bill 11 void', 'Bill 12 stands', 'Expense 36 stands', 'Expense 37 stands', 'INV-1061 stands', ' stands', ' stands', 'J-0240 stands',
        ], array_values(array_map(static fn (PastAnswer $answer): string => "{$answer->label} {$answer->state}", $past)));

        foreach ($this->said['schedule_occurrences'] as $row) {
            if ($row['document_type'] !== null && $row['document'] !== null && preg_match('/^(Bill|Expense) (\d+)$/', $row['document'], $named) === 1) {
                $document = $named[1] === 'Bill' ? VendorBill::query()->findOrFail((int) $named[2]) : Expense::query()->findOrFail((int) $named[2]);
                $this->assertSame([$row['document'], $row['id']], [$document->label(), app(Answers::class)->naming($document)?->id]);
            }
        }

        $this->assertSame([3, 5], [app(Answers::class)->naming(Invoice::query()->where('number', 'INV-1060')->sole())?->id, app(Answers::class)->naming(LedgerEntry::query()->where('number', 'J-0235')->sole())?->id]);
        $insurance = Schedule::query()->where('kind', 'journal')->sole();
        $prepaid = 64200;
        $this->assertSame($this->said['insurance_dates'], array_map(static function (string $date) use ($insurance, &$prepaid): array {
            $amount = (int) app(ScheduleForms::class)->amount($insurance);

            return ['date' => $date, 'amount' => $amount, 'prepaid_after' => $prepaid -= $amount];
        }, ScheduleDates::of($insurance)->through('2099-12-31')));
    }

    private function assertTheDrafts(): void
    {
        $events = array_column(self::recurringFixture()['events'], null, 'key');

        foreach (['invoice_drafts' => InvoiceDraft::class, 'journal_drafts' => JournalDraft::class] as $section => $model) {
            foreach ($this->said[$section] as $want) {
                $draft = $model::query()->find($want['id']);

                if ($want['ends_as'] === 'discarded') {
                    $made = $this->replayedMakes[$want['key']]->document;
                    $this->assertNull($draft);
                    $this->assertSame([$want['id'], RequestKeys::asFormKey($want['form_key']), $want['made_on'], $want['date']], [$made->id, $made->form_key, $made->created_at->toDateString(), self::day($made->issue_date)]);

                    continue;
                }

                $this->assertNotNull($draft, $want['key']);
                $isInvoice = $draft instanceof InvoiceDraft;
                $entry = $isInvoice ? $draft->issuedInvoice?->entry : $draft->postedEntry;
                $key = $events[$want['key']]['type'] === 'make' ? $want['form_key'] : md5($want['form_key']);
                $this->assertSame([$want['date'], $want['contact'], $want['memo'], RequestKeys::asFormKey($key), $want['made_on'], $want['ends_as'], $want['entry']], [
                    self::day($isInvoice ? $draft->issue_date : $draft->entry_date), $isInvoice ? $draft->contact?->name : null, $draft->memo, $draft->form_key, $draft->created_at->toDateString(), $isInvoice ? 'issued' : 'posted', $entry?->number,
                ], $want['key']);

                if (! $isInvoice) {
                    $this->assertSame($want['reverse_on'], self::day($draft->reverse_on), "{$want['key']}, reverse on");
                }
            }
        }
    }

    private static function requestKey(string $key): string
    {
        // The fixture writes the key of a schedule's or a bank line's document as it is, and another form's by its event.
        return preg_match('/\A[0-9a-f]{32}\z/', $key) === 1 ? $key : md5($key);
    }

    private function assertTheBillsAndWhatPaidThem(): void
    {
        $code = static fn (?int $id): ?string => $id === null ? null : LedgerAccount::query()->findOrFail($id)->code;
        $entry = static fn (?int $id): ?string => LedgerEntry::query()->find($id)?->number;

        $this->assertSame(array_map(static fn (array $row): array => self::sorted(['request_key' => self::requestKey($row['request_key'])] + $row), $this->said['vendor_bills']), VendorBill::query()->with(['contact', 'lines'])->where('id', '>=', 10)->orderBy('id')->get()->map(function (VendorBill $bill) use ($code, $entry): array {
            $void = DocumentVoid::query()->where('document_type', 'vendor_bill')->where('document_id', $bill->id)->first();

            return self::sorted([
                'id' => $bill->id, 'key' => array_search($bill->id, $this->replayedBills, true), 'label' => $bill->label(), 'kind' => $bill->kind, 'vendor' => $bill->contact->name, 'number' => $bill->number, 'bill_date' => self::day($bill->bill_date), 'due_date' => self::day($bill->due_date),
                'total' => $bill->total_minor, 'memo' => $bill->memo, 'copied_from' => $bill->copied_from_vendor_bill_id, 'entry' => $entry($bill->entry_id), 'request_key' => $bill->request_key, 'recorded_on' => $bill->recorded_at->toDateString(),
                'lines' => $bill->lines->map(static fn ($line): array => ['id' => $line->id, 'line_no' => $line->line_no, 'account' => $code($line->account_id), 'amount' => $line->amount_minor, 'memo' => $line->memo])->all(),
                'void' => $void === null ? null : ['id' => $void->id, 'date' => self::day($void->void_date), 'entry' => $entry($void->reversal_entry_id)],
                'owed_at_the_end' => array_column(app(Payables::class)->owedOn('2028-01-31')->bills, 'owed_minor', 'label')[$bill->label()] ?? 0,
            ]);
        })->all());

        $this->assertSame(array_map(static fn (array $row): array => ['request_key' => self::requestKey($row['request_key'])] + array_diff_key($row, ['left_at_the_end' => 0]), $this->said['bill_payments']), BillPayment::query()->with('contact')->where('id', '>=', 9)->orderBy('id')->get()->map(fn (BillPayment $payment): array => [
            'request_key' => $payment->request_key, 'id' => $payment->id, 'key' => array_search($payment->id, $this->replayedBillPayments, true), 'label' => $payment->label(), 'vendor' => $payment->contact->name, 'payment_date' => self::day($payment->payment_date), 'account' => $code($payment->account_id),
            'amount' => $payment->amount_minor, 'method' => $payment->method, 'reference' => $payment->reference, 'memo' => $payment->memo, 'copied_from' => $payment->copied_from_bill_payment_id, 'entry' => $entry($payment->entry_id), 'recorded_on' => $payment->recorded_at->toDateString(),
        ])->all());
        $this->assertSame(array_column($this->said['bill_payments'], 'left_at_the_end'), array_map(static fn (array $of): int => app(BillPaymentReading::class)->on($of['id'], '2028-01-31')['figures']['left_minor'], $this->said['bill_payments']));
        $this->assertSame(array_map(static fn (array $row): array => ['request_key' => self::requestKey($row['request_key'])] + $row, $this->said['bill_applications']), BillApplication::query()->where('id', '>=', 13)->orderBy('id')->get()->map(static fn (BillApplication $row): array => [
            'request_key' => $row->request_key, 'id' => $row->id, 'bill' => "Bill {$row->vendor_bill_id}", 'from' => $row->from_type, 'from_document' => "Bill payment {$row->from_id}", 'amount' => $row->amount_minor, 'date' => self::day($row->applied_date),
        ])->all());

        $checks = [];

        foreach ($this->said['check_numbers'] as $key => $want) {
            $payment = BillPayment::query()->findOrFail($this->replayedBillPayments[$key]);
            $checks[$key] = ['account' => $code($payment->account_id), 'suggested' => $this->suggestedChecks[$key], 'used' => $payment->reference];
        }

        $this->assertSame($this->said['check_numbers'], $checks);
        $this->assertSame($this->said['voids'], DocumentVoid::query()->where('id', '>=', 10)->orderBy('id')->get()->map(fn (DocumentVoid $void): array => [
            'id' => $void->id, 'key' => array_search($void->id, $this->replayedVoids, true), 'document_type' => $void->document_type, 'document' => "Bill {$void->document_id}", 'date' => self::day($void->void_date), 'reason' => $void->reason,
            'reversal_entry' => $entry($void->reversal_entry_id), 'reverses' => $entry(LedgerEntry::query()->findOrFail($void->reversal_entry_id)->reverses_entry_id),
        ])->all());
    }

    /** @param array<string, mixed> $row @return array<string, mixed> */
    private static function sorted(array $row): array
    {
        ksort($row);

        return $row;
    }

    private function assertTheExpensesAndTheRest(): void
    {
        $this->assertSame(array_map(static fn (array $row): array => ['request_key' => self::requestKey($row['request_key'])] + $row, $this->said['expenses']), Expense::query()->with(['contact', 'account', 'entry', 'lines'])->where('id', '>=', 34)->orderBy('id')->get()->map(fn (Expense $expense): array => [
            'request_key' => $expense->request_key, 'id' => $expense->id, 'key' => array_search($expense->id, $this->replayedExpenses, true), 'label' => $expense->label(), 'date' => self::day($expense->expense_date), 'vendor' => $expense->contact?->name, 'account' => $expense->account->code, 'method' => $expense->method,
            'reference' => $expense->reference, 'memo' => $expense->memo, 'amount' => $expense->amount_minor, 'entry' => $expense->entry->number, 'recorded_on' => $expense->recorded_at->toDateString(),
            'lines' => $expense->lines->map(fn ($line): array => ['line_no' => $line->line_no, 'account' => LedgerAccount::query()->findOrFail($line->account_id)->code, 'amount' => $line->amount_minor, 'memo' => $line->memo])->all(),
        ])->all());
        $this->assertSame($this->said['transfers'], Transfer::query()->with(['fromAccount', 'toAccount', 'entry'])->where('id', '>=', 6)->get()->map(fn (Transfer $transfer): array => [
            'id' => $transfer->id, 'key' => array_search($transfer->id, $this->replayedTransfers, true), 'date' => self::day($transfer->transfer_date), 'from' => $transfer->fromAccount->code, 'to' => $transfer->toAccount->code, 'amount' => $transfer->amount_minor, 'memo' => $transfer->memo, 'entry' => $transfer->entry->number,
        ])->all());
        $this->assertSame($this->said['invoices'], Invoice::query()->with(['contact', 'entry'])->where('id', '>=', 21)->orderBy('id')->get()->map(fn (Invoice $invoice): array => [
            'id' => $invoice->id, 'key' => array_search($invoice->id, $this->replayedInvoices, true), 'number' => $invoice->number, 'customer' => $invoice->contact->name, 'draft' => InvoiceDraft::query()->where('issued_invoice_id', $invoice->id)->sole()->id, 'issue_date' => self::day($invoice->issue_date), 'due_date' => self::day($invoice->due_date),
            'subtotal' => $invoice->subtotal_minor, 'tax' => $invoice->tax_minor, 'total' => $invoice->total_minor, 'entry' => $invoice->entry->number, 'open_at_the_end' => app(Settlements::class)->openBalance($invoice, '2028-01-31'),
        ])->all());
        $this->assertSame($this->said['customer_payments'], CustomerPayment::query()->where('id', '>=', 20)->get()->map(fn (CustomerPayment $payment): array => [
            'id' => $payment->id, 'key' => array_search($payment->id, $this->replayedPayments, true), 'customer' => Contact::query()->findOrFail($payment->contact_id)->name, 'date' => self::day($payment->payment_date), 'amount' => $payment->amount_minor, 'method' => $payment->method, 'reference' => $payment->reference,
            'account' => LedgerAccount::query()->findOrFail($payment->account_id)->code, 'entry' => LedgerEntry::query()->findOrFail($payment->entry_id)->number,
        ])->all());

        foreach ($this->said['last_ids'] as $table => $id) {
            $this->assertSame($id, (int) DB::table($table)->max('id'), "the last id of {$table}");
        }
    }

    private function assertTheBanksPart(): void
    {
        $code = static fn (int $id): string => (string) LedgerAccount::query()->findOrFail($id)->code;
        $this->assertSame($this->said['bank'], [
            'imports' => BankImport::query()->with('lines')->where('id', '>=', 8)->get()->map(fn (BankImport $import): array => [
                'id' => $import->id, 'key' => array_search($import->lines->first()?->id, $this->typedBillLines, true), 'account' => $code($import->account_id), 'format' => $import->format, 'lines' => $import->lines->count(), 'done_on' => $import->imported_at->toDateString(),
            ])->all(),
            'bank_lines' => BankLine::query()->where('id', '>=', 23)->get()->map(fn (BankLine $line): array => [
                'id' => $line->id, 'import' => array_search($line->id, $this->typedBillLines, true), 'line' => 1, 'account' => $code($line->account_id), 'date' => self::day($line->line_date), 'description' => $line->description, 'check_number' => $line->check_number, 'amount' => $line->amount_minor,
            ])->all(),
            'matches' => BankMatch::query()->with('lines')->where('id', '>=', 22)->get()->map(fn (BankMatch $match): array => [
                'id' => $match->id, 'key' => array_search($match->id, $this->replayedMatches, true), 'account' => $code($match->account_id), 'made' => $match->made, 'bank_lines' => $match->lines->pluck('bank_line_id')->filter()->values()->all(),
                'money_lines' => LedgerLine::query()->with('entry')->whereIn('id', $match->lines->pluck('ledger_line_id')->filter())->orderBy('id')->get()->map(static fn (LedgerLine $line): string => "{$line->entry->number} line {$line->line_no}")->all(),
                'request_key' => $match->request_key, 'done_on' => $match->matched_at->toDateString(),
            ])->all(),
        ]);
    }

    private function assertTheEntries(): void
    {
        $contacts = Contact::query()->pluck('name', 'id')->all();
        $codes = LedgerAccount::query()->pluck('code', 'id')->all();
        $numbers = LedgerEntry::query()->pluck('number', 'id')->all();
        $entries = LedgerEntry::query()->where('id', '>', $this->said['counts']['entries_before'])->orderBy('id')->get();
        // "key" and "document" are the fixture's own words for the event.
        $this->assertSame(array_map(static fn (array $row): array => array_diff_key($row, ['key' => 0, 'document' => 0]), $this->said['entries']), $entries->map(static function (LedgerEntry $entry) use ($contacts, $codes, $numbers): array {
            $lines = LedgerLine::query()->where('entry_id', $entry->id)->orderBy('line_no')->get()->map(static fn (LedgerLine $line): array => [
                'line_no' => $line->line_no, 'account' => $codes[$line->account_id], 'debit' => max(0, $line->amount_minor), 'credit' => max(0, -$line->amount_minor), 'contact' => $line->contact_id === null ? null : $contacts[$line->contact_id], 'memo' => $line->memo,
            ])->all();

            return [
                'id' => $entry->id, 'number' => $entry->number, 'kind' => $entry->kind, 'date' => self::day($entry->entry_date), 'posted_on' => $entry->posted_at->toDateString(), 'source' => ['type' => $entry->source_type, 'id' => $entry->source_id, 'event' => $entry->source_event], 'memo' => $entry->memo,
                'reverses' => $entry->reverses_entry_id === null ? null : $numbers[$entry->reverses_entry_id], 'reversed_by' => $entry->reversedBy()->value('number'), 'debits' => array_sum(array_column($lines, 'debit')), 'lines' => $lines,
            ];
        })->all());

        $answers = ScheduleOccurrence::query()->get()->countBy('answer');
        $this->assertEquals(array_intersect_key($this->said['counts'], array_flip(['entries_posted', 'entries', 'first_new_entry', 'last_new_entry', 'by_kind', 'schedules', 'answers', 'answers_by_kind'])), [
            'entries_posted' => $entries->count(), 'entries' => LedgerEntry::query()->count(), 'first_new_entry' => $entries->first()?->number, 'last_new_entry' => $entries->last()?->number, 'by_kind' => $entries->countBy('kind')->all(),
            'schedules' => Schedule::query()->count(), 'answers' => $answers->sum(), 'answers_by_kind' => $answers->all(),
        ]);
    }

    /** The statements, what is owed both ways, what was paid out, and each day's balances. */
    private function assertTheBooks(): void
    {
        $codes = LedgerAccount::query()->pluck('code', 'id')->all();
        $names = Contact::query()->pluck('name', 'id')->all();

        foreach ($this->said['trial_balances'] as $date => $trialBalance) {
            $got = [];

            foreach (app(Balances::class)->trialBalance($date) as $id => $balance) {
                $got[$codes[$id]] = $balance->minor();
            }

            $want = array_map(static fn (array $row): int => $row['debit'] - $row['credit'], array_column($trialBalance['rows'], null, 'code'));
            $this->assertEquals(array_filter($want), array_filter($got), "the trial balance on {$date}");
            $payables = app(ByContact::class)->on($date)->payables;
            $this->assertEquals($this->said['payables'][$date], ['by_contact' => array_combine(array_column($payables['rows'], 'contact'), array_map(static fn (array $row): int => $row['amount']->minor(), $payables['rows'])), 'total' => $payables['total']->minor()], $date);
        }

        // Balance sheets, retained earnings, income statements, receivables and the general ledger, as the bills' fixture has them compared.
        $this->assertTheReports($this->said);
        $this->assertWhatYouOwe($this->said['what_you_owe']);

        foreach ($this->said['receivables_by_age'] as $date => $want) {
            $aging = app(Receivables::class)->agingOn($date);
            $figures = static fn (array $of): array => $of['buckets'] + ['credit' => $of['credit_minor'], 'total' => $of['total_minor']];
            $this->assertSame($want, [
                'buckets' => array_column($aging->buckets, 'key'), 'by_customer' => array_combine(array_column($aging->customers, 'customer'), array_map($figures, $aging->customers)), 'totals' => $figures($aging->totals),
                'invoices' => array_map(static fn (array $invoice): array => ['number' => $invoice['number'], 'kind' => $invoice['kind'], 'customer' => $names[$invoice['contact_id']], 'due_date' => $invoice['due_date'], 'days_past_due' => $invoice['days_past_due'], 'bucket' => $invoice['bucket'], 'open' => $invoice['open_minor']], $aging->invoices),
            ], "receivables by age on {$date}");
        }

        foreach ($this->said['paid_to_vendors'] as $year => $want) {
            $read = app(PaidToVendors::class)->in($year);
            $minor = static fn (array $of): array => ['by_bank' => $of['by_bank']->minor(), 'by_card' => $of['by_card']->minor(), 'total' => $of['total']->minor()];
            $this->assertEquals([$want['from'], $want['rows'], $want['totals']], [$read['from'], array_combine(array_map(static fn (array $row): string => $row['vendor'] ?? 'No vendor', $read['rows']), array_map($minor, $read['rows'])), $minor($read)], "paid to vendors in {$year}");
        }

        $periods = array_column(self::recurringFixture()['report_dates']['periods'], null, 'label');

        foreach ($this->said['money_out'] as $label => $want) {
            $list = app(ExpenseList::class)->read(new ExpenseFilter($periods[$label]['from'], $periods[$label]['to']));
            $got = array_combine(array_map(static fn (array $row): string => $row['account']->code, $list->byAccount), array_map(static fn (array $row): int => $row['amount']->minor(), $list->byAccount))
                + array_filter(['payment of bills' => $list->ofBills['bill_payments']->minor(), 'vendor credits refunded' => $list->ofBills['credits_refunded']->minor()]);
            $this->assertEquals($want, ['total' => $list->total->minor(), 'by_account' => $got], "money out in {$label}");
        }

        $accounts = ['checking' => ['1010', 1], 'savings' => ['1020', 1], 'card_owed' => ['2010', -1], 'receivables' => ['1200', 1], 'prepaid' => ['1300', 1], 'payables' => ['2100', -1], 'accrued' => ['2300', -1]];
        $this->assertSame(array_keys($accounts), $this->said['balances_by_day']['columns']);

        foreach ($this->said['balances_by_day']['days'] as $day => $want) {
            $this->assertSame($want, array_map(fn (array $of): int => $of[1] * (int) DB::table('ledger_lines')->where('account_id', $this->accountId($of[0]))->where('entry_date', '<=', $day)->sum('amount_minor'), array_values($accounts)), "the accounts on {$day}");
        }

        foreach ($this->said['equation_by_day']['days'] as $day => $want) {
            $report = app(BalanceSheet::class)->on($day);
            $this->assertSame($want, [$report->totalAssets->minor(), $report->totalLiabilities->minor(), $report->totalEquity->minor()], "the equation on {$day}");
        }
    }
}
