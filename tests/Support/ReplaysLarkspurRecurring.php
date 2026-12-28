<?php

namespace Tests\Support;

use App\Banking\BankRecordings;
use App\Banking\RecordAs;
use App\Invoicing\InvoiceDrafts;
use App\Invoicing\Invoices;
use App\Invoicing\RequestKeys;
use App\Journal\JournalDrafts;
use App\Ledger\ChartOfAccounts;
use App\Ledger\Reversal;
use App\Ledger\YearClose;
use App\Models\BankLine;
use App\Models\JournalDraft;
use App\Models\LedgerEntry;
use App\Models\Schedule;
use App\Models\ScheduleOccurrence;
use App\Recurring\DueDates;
use App\Recurring\MadeFromSchedule;
use App\Recurring\Schedules;
use Closure;

/**
 * The recurring documents fixture's events (tests/Support/LarkspurRecurring),
 * replayed through the services after the whole of the earlier fixtures, in the
 * fixture's order and on its days, with its year close. Its dates are answered by
 * App\Recurring\DueDates, so what each makes has the key the fixture works out.
 *
 * STAND-IN for step 5 of the plan. The one event of type "reversing_entry", an
 * entry with "Reverse on", has no service yet: accrual() posts the entry and its
 * reversal by the services there are, one after the other, so their numbers and
 * dates are the fixture's. It does not write reverse_on, it is not one
 * transaction, and it refuses nothing of its own.
 */
trait ReplaysLarkspurRecurring
{
    use ReplaysLarkspurBills;

    /** @var array<string, Schedule> schedule event key => the schedule */
    protected array $replayedSchedules = [];

    /** @var array<string, MadeFromSchedule> make event key => what it gave the first time */
    protected array $replayedMakes = [];

    /** @var array<string, ScheduleOccurrence> link or skip event key => its answer */
    protected array $replayedAnswers = [];

    /** @var array<string, int> bank expense event key => bank_matches id */
    protected array $replayedMatches = [];

    /** @return array<string, mixed> recurring.json, or expected.json */
    protected static function recurringFixture(string $file = 'recurring'): array
    {
        return json_decode((string) file_get_contents(base_path("tests/Support/LarkspurRecurring/{$file}.json")), true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * @param  (Closure(array<string, mixed>): void)|null  $before  called with each event, on its day, before it
     * @param  (Closure(array<string, mixed>): void)|null  $after  called with each event after it, and then with the close, which has no type
     */
    protected function replayLarkspurRecurring(?Closure $before = null, ?Closure $after = null): void
    {
        $this->replayLarkspurBills();
        // Draft 11 of the invoicing fixture is an attempt's ("zero-total"), and a replay of the events leaves attempts out.
        app(InvoiceDrafts::class)->discard(app(InvoiceDrafts::class)->create());
        $fixture = self::recurringFixture();
        $drafts = [];

        foreach ($fixture['events'] as $event) {
            $this->travelTo("{$event['done_on']} 12:00:00");
            $before === null ? null : $before($event);
            $this->replayRecurring($event, $drafts);
            $after === null ? null : $after($event);

            foreach ($fixture['lock_changes'] as $change) {
                if ($change['after_event'] === $event['key']) {
                    $this->travelTo("{$change['changed_on']} 12:00:00");
                    app(YearClose::class)->close($change['fiscal_year']);
                    $after === null ? null : $after($change + ['type' => null]);
                }
            }
        }
    }

    /**
     * @param  array<string, mixed>  $event
     * @param  array<int, int>  $drafts
     */
    private function replayRecurring(array $event, array &$drafts): void
    {
        $key = $event['key'];

        match ($event['type']) {
            'schedule' => $this->replayedSchedules[$key] = app(Schedules::class)->create($event['kind'], $this->scheduleFields($event)),
            'change_schedule' => $this->changeFromTheFixture($event),
            'retire_schedule' => app(Schedules::class)->retire($this->replayedSchedules[$event['schedule']], 1),
            'retire_account' => app(ChartOfAccounts::class)->retire($this->accountId($event['account'])),
            'make' => $this->replayedMakes[$key] = $this->makeFromTheFixture($event),
            'link' => $this->replayedAnswers[$key] = $this->linkFromTheFixture($event),
            'skip' => $this->replayedAnswers[$key] = $this->skipFromTheFixture($event),
            'discard_draft' => app(InvoiceDrafts::class)->discard($this->replayedMakes[$event['draft_of']]->document->id),
            'issue_invoice' => $this->replayedInvoices[$key] = app(Invoices::class)->issue($this->replayedMakes[$event['draft_of']]->document->id)->id,
            'post_draft' => app(JournalDrafts::class)->post($this->replayedMakes[$event['draft_of']]->document->id),
            'reversing_entry' => $this->accrual($event),
            'bill' => $this->replayedBills[$key] = $this->billFromTheFixture($event, $key)->id,
            'bill_payment' => $this->replayedBillPayments[$key] = $this->billPaymentFromTheFixture($event, $key)->id,
            'void' => $this->replayedVoids[$key] = $this->billVoidFromTheFixture($event, $key)->id,
            'transfer' => $this->replayedTransfers[$key] = $this->transferFromTheFixture($event, $key)->id,
            'typed_lines' => $this->typeTheBanksLine($event),
            'expense' => $this->expenseFromItsLine($event),
            'payment' => $this->replayEvent($event, $drafts),
        };

        if (isset($this->replayedMakes[$key])) {
            $document = $this->replayedMakes[$key]->document;

            match ($this->replayedMakes[$key]->occurrence->document_type) {
                'vendor_bill' => $this->replayedBills[$key] = $document->id,
                'expense' => $this->replayedExpenses[$key] = $document->id,
                default => null,
            };
        }
    }

    /**
     * A schedule's form, from its event.
     *
     * @param  array<string, mixed>  $event
     * @return array<string, mixed>
     */
    protected function scheduleFields(array $event): array
    {
        $fill = $event['fill'];

        return array_intersect_key($event, array_flip(['name', 'every', 'unit', 'first_date', 'last_date', 'times'])) + [
            'contact_id' => $event['contact'] === null ? null : $this->customerIds[$event['contact']],
            'memo' => $fill['memo'],
            'account_id' => isset($fill['paid_from']) ? $this->accountId($fill['paid_from']) : null,
            'method' => $fill['method'] ?? null,
            'lines' => array_map(fn (array $line): array => isset($line['item'])
                ? ['item_id' => $this->itemIds[$line['item']], 'description' => $line['description'], 'quantity' => $line['quantity'], 'unit_price_minor' => $line['unit_price'], 'account_id' => $this->accountId($line['account']), 'taxable' => $line['taxable']]
                : ['account_id' => $this->accountId($line['account']), 'amount_minor' => $line['amount'], 'memo' => $line['memo']], $fill['lines']),
        ] + (array_key_exists('amount', $fill) ? ['amount_minor' => $fill['amount']] : []);
    }

    /** An event's or an attempt's change: "the amount and its one line". @param array<string, mixed> $change */
    protected function changeFromTheFixture(array $change): Schedule
    {
        $form = array_column(self::recurringFixture()['events'], null, 'key')[$change['schedule']];
        $form['fill']['amount'] = $form['fill']['lines'][0]['amount'] = $change['changes']['amount'];

        return app(Schedules::class)->change($this->replayedSchedules[$change['schedule']], $change['from_version'], $this->scheduleFields($form));
    }

    /** An event's or an attempt's: what the fixture says was typed, by the document's own names. @param array<string, mixed> $make */
    protected function makeFromTheFixture(array $make): MadeFromSchedule
    {
        $schedule = $this->replayedSchedules[$make['schedule']];
        $names = $schedule->kind === Schedule::KIND_BILL ? ['number' => 'number', 'amount' => 'total_minor', 'date' => 'bill_date'] : ['amount' => 'amount_minor', 'date' => 'expense_date'];
        $typed = [];

        foreach ($make['typed'] as $name => $value) {
            $typed[$names[$name]] = $value;
        }

        return app(DueDates::class)->make($schedule, $make['due_date'], $make['attempt'], $typed);
    }

    /** @param array<string, mixed> $link */
    protected function linkFromTheFixture(array $link): ScheduleOccurrence
    {
        return app(DueDates::class)->link($this->replayedSchedules[$link['schedule']], $link['due_date'], $link['attempt'], $this->replayedExpenses[$link['document']]);
    }

    /** @param array<string, mixed> $skip an event's or an attempt's */
    protected function skipFromTheFixture(array $skip): ScheduleOccurrence
    {
        return app(DueDates::class)->skip($this->replayedSchedules[$skip['schedule']], $skip['due_date'], $skip['attempt'], $skip['reason']);
    }

    /**
     * The stand-in of the trait's own words: the draft, its entry and the entry's reversal, or the same again.
     *
     * @param  array<string, mixed>  $event
     * @return array{JournalDraft, LedgerEntry, LedgerEntry}
     */
    protected function accrual(array $event): array
    {
        $draft = app(JournalDrafts::class)->create($event['date'], $event['memo'], array_map(fn (array $line): array => [
            'account_id' => $this->accountId($line['account']), 'amount_minor' => $line['amount'], 'contact_id' => $this->customerIds[$line['contact']], 'memo' => $line['memo'],
        ], $event['lines']), RequestKeys::asFormKey(md5($event['key'])));
        $entry = app(JournalDrafts::class)->post($draft);

        return [$draft, $entry, app(Reversal::class)->reverse($entry, $event['reverse_on'])];
    }

    /** "Record as" an expense, from the bank's typed line. @param array<string, mixed> $event */
    private function expenseFromItsLine(array $event): void
    {
        $line = BankLine::query()->findOrFail($this->typedBillLines[$event['from_line']['import']]);
        $service = app(BankRecordings::class);
        $match = $service->record($line, RecordAs::Expense, [
            'memo' => $event['memo'],
            'contact_id' => $this->customerIds[$event['vendor']],
            'lines' => array_map(fn (array $row): array => ['account_id' => $this->accountId($row['account']), 'amount_minor' => $row['amount'], 'memo' => $row['memo']], $event['lines']),
        ] + $service->startingForm($line, RecordAs::Expense), $event['attempt']);
        $this->replayedExpenses[$event['key']] = (int) $match->document_id;
        $this->replayedMatches[$event['key']] = $match->id;
    }
}
