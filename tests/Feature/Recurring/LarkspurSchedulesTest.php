<?php

namespace Tests\Feature\Recurring;

use App\Contacts\Contacts;
use App\Invoicing\InvoiceDrafts;
use App\Invoicing\Invoices;
use App\Invoicing\InvoicingSettings;
use App\Journal\JournalDrafts;
use App\Ledger\ChartOfAccounts;
use App\Ledger\Dates;
use App\Ledger\YearClose;
use App\Models\Contact;
use App\Models\Item;
use App\Models\Schedule;
use App\Models\ScheduleOccurrence;
use App\Models\VendorBill;
use App\Recurring\DueLine;
use App\Recurring\DueList;
use App\Recurring\ScheduleDates;
use App\Recurring\ScheduleForms;
use App\Recurring\Schedules;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\MakesSchedules;
use Tests\TestCase;

/**
 * The recurring fixture (tests/Support/LarkspurRecurring) as far as schedules
 * and what is due go: its five schedules made on their day through the service,
 * the change and the retirement of its story, and what was due as each of its
 * days began and ended.
 *
 * Compared with expected.json: the schedules, each with its version, its dates
 * and its amount; the change; and every line of every list of due_lists (the
 * schedule, the date, the attempt, the date a document would take and whether it
 * moved, the amount and what to repair), with due_counts.
 *
 * Nothing makes, links or skips a date yet. So the test writes the fixture's
 * answers into schedule_occurrences itself, each on its day, with a document of
 * the right kind behind it that is then voided, discarded, issued or posted on the day
 * the story says. These are small books and not the whole story replayed, so
 * the documents have ids of their own. What waits for the service that answers:
 * the documents and their ids and figures, the request keys, may_be (empty in
 * every one of these lists, and asserted so), and the attempts that must fail.
 */
class LarkspurSchedulesTest extends TestCase
{
    use MakesSchedules;
    use RunsOnEngines;

    /** @var array<string, int> an answer's key => the id of the document made for it here */
    private array $documents = [];

    /** @var array<string, Schedule> */
    private array $made = [];

    /** @return array<string, mixed> recurring.json, or expected.json */
    private static function fixture(string $file): array
    {
        return json_decode((string) file_get_contents(base_path("tests/Support/LarkspurRecurring/{$file}.json")), true, 512, JSON_THROW_ON_ERROR);
    }

    public function test_the_schedules_and_what_is_due_on_every_day_of_the_story(): void
    {
        $this->startScheduleBooks();
        app(InvoicingSettings::class)->change(['terms_days' => 30, 'note' => null, 'start_date' => '2027-02-01']);
        app(ChartOfAccounts::class)->create(['code' => '6120', 'name' => 'Website and software', 'type' => 'expense', 'subtype' => 'expense', 'contra' => false, 'role' => null]);
        app(Contacts::class)->create(['name' => 'Pellbrook Hosting', 'is_customer' => false, 'is_vendor' => true]);
        [$story, $expected] = [self::fixture('recurring'), self::fixture('expected')];
        $answers = array_column($expected['schedule_occurrences'], null, 'key');
        $days = [];

        foreach ($story['events'] as $event) {
            $days[$event['done_on']][] = $event;
        }

        $this->assertSame(array_keys($expected['due_lists']), array_keys($days), 'every day of the story has its two lists');
        $lines = 0;

        foreach ($days as $day => $events) {
            $this->travelTo("{$day} 12:00:00");
            $lines += $this->assertDue($expected['due_lists'][$day]['on_opening'], $expected['due_counts'][$day]['on_opening'], $day, 'as the day began');

            foreach ($events as $event) {
                $this->replay($event, $answers);

                foreach ($story['lock_changes'] as $change) {
                    if ($change['after_event'] === $event['key']) {
                        app(YearClose::class)->close($change['fiscal_year']);
                    }
                }
            }

            $lines += $this->assertDue($expected['due_lists'][$day]['at_the_end'], $expected['due_counts'][$day]['at_the_end'], $day, 'as it ended');
        }

        $this->assertGreaterThan(20, $lines, 'the lists were not all empty');
        $this->assertCount(count($expected['schedule_occurrences']), ScheduleOccurrence::query()->get());
        $this->assertTheSchedules($expected['schedules']);
    }

    /**
     * What an event does to a schedule, an answer, or what an answer names. An
     * event that does none of these (a payment, a transfer) is left out.
     *
     * @param  array<string, mixed>  $event
     * @param  array<string, array<string, mixed>>  $answers
     */
    private function replay(array $event, array $answers): void
    {
        $key = $event['key'];

        match ($event['type']) {
            'schedule' => $this->made[$key] = app(Schedules::class)->create($event['kind'], $this->formOf($event)),
            'change_schedule' => $this->change($event),
            'retire_schedule' => app(Schedules::class)->retire($this->made[$event['schedule']], 1),
            'retire_account' => app(ChartOfAccounts::class)->retire($this->accountId($event['account'])),
            'make', 'link', 'skip' => $this->answerFromTheFixture($answers[$key]),
            'discard_draft' => app(InvoiceDrafts::class)->discard($this->documents[$event['draft_of']]),
            'void' => $this->voidBill(VendorBill::query()->findOrFail($this->documents[$event['document']]), $event['date'], $event['reason']),
            'issue_invoice' => app(Invoices::class)->issue($this->documents[$event['draft_of']]),
            'post_draft' => app(JournalDrafts::class)->post($this->documents[$event['draft_of']]),
            default => $this->assertContains($event['type'], ['bill', 'bill_payment', 'expense', 'payment', 'reversing_entry', 'transfer', 'typed_lines']),
        };
    }

    /**
     * A schedule event as the form gives it.
     *
     * @param  array<string, mixed>  $event
     * @return array<string, mixed>
     */
    private function formOf(array $event): array
    {
        $names = ['cedar' => 'Cedar Lane Properties', 'pellbrook' => 'Pellbrook Hosting', 'pinecrest' => 'Pinecrest Senior Living'];
        $fill = $event['fill'];

        return [
            ...array_intersect_key($event, array_flip(['name', 'every', 'unit', 'first_date', 'last_date', 'times'])),
            'contact_id' => $event['contact'] === null ? null : Contact::query()->where('name', $names[$event['contact']])->sole()->id,
            'memo' => $fill['memo'],
            'account_id' => isset($fill['paid_from']) ? $this->accountId($fill['paid_from']) : null,
            'method' => $fill['method'] ?? null,
            ...array_key_exists('amount', $fill) ? ['amount_minor' => $fill['amount']] : [],
            'lines' => array_map(fn (array $line): array => isset($line['item'])
                ? ['item_id' => Item::query()->sole()->id, 'description' => $line['description'], 'quantity' => $line['quantity'], 'unit_price_minor' => $line['unit_price'], 'account_id' => $this->accountId($line['account']), 'taxable' => $line['taxable']]
                : ['account_id' => $this->accountId($line['account']), 'amount_minor' => $line['amount'], 'contact_id' => null, 'memo' => $line['memo']], $fill['lines']),
        ];
    }

    /** @param array<string, mixed> $event the change of an amount, "and its one line" */
    private function change(array $event): void
    {
        $made = array_column(self::fixture('recurring')['events'], null, 'key')[$event['schedule']];
        $this->assertSame(['amount'], array_keys($event['changes']));
        $made['fill']['amount'] = $made['fill']['lines'][0]['amount'] = $event['changes']['amount'];
        $this->made[$event['schedule']] = $changed = app(Schedules::class)->change($this->made[$event['schedule']], $event['from_version'], $this->formOf($made));

        $said = collect(self::fixture('expected')['schedule_changes'])->firstWhere('key', $event['key']);
        $this->assertSame([$said['schedule'], $said['from_version'] + 1, $said['amount_is']], [$changed->name, $changed->version, $changed->lines->sole()->amount_minor]);
    }

    /** @param array<string, mixed> $row */
    private function answerFromTheFixture(array $row): void
    {
        $schedule = Schedule::query()->where('name', $row['schedule'])->sole();
        $document = match ($row['document_type']) {
            'vendor_bill' => $this->recordBill($this->billForm(['bill_date' => $row['recorded_on']]), $row['key']),
            'expense' => $this->recordExpense($this->expenseForm(['expense_date' => $row['recorded_on']]), $row['key']),
            'invoice_draft' => app(InvoiceDrafts::class)->create(['contact_id' => $schedule->contact_id, 'issue_date' => $row['due_date'], 'lines' => [['item_id' => $this->tuning->id, 'quantity' => '1']]]),
            'journal_draft' => app(JournalDrafts::class)->create($row['due_date'], $schedule->memo, [
                ['account_id' => $this->accountId('6020'), 'amount_minor' => 5350], ['account_id' => $this->accountId('1300'), 'amount_minor' => -5350],
            ]),
            null => null,
        };

        if ($document !== null) {
            $this->documents[$row['key']] = $document->id;
        }

        $this->answer($schedule, $row['due_date'], $row['answer'], $row['document_type'], $document?->id, $row['attempt']);
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     * @return int how many lines were compared
     */
    private function assertDue(array $lines, int $count, string $day, string $when): int
    {
        $due = array_map(static fn (DueLine $line): array => [
            'schedule' => $line->schedule->name,
            'schedule_id' => $line->schedule->id,
            'due_date' => $line->dueDate,
            'attempt' => $line->attempt,
            'offered_date' => $line->offeredDate,
            'date_moved' => $line->dateMoved(),
            'amount' => $line->amount?->minor(),
            'may_be' => [],
            'to_repair' => self::names($line),
        ], app(DueList::class)->on($day));

        // The ids are the fixture's own: 1 to 5, in the order made.
        $first = (int) Schedule::query()->min('id') - 1;
        $lines = array_map(static fn (array $line): array => ['schedule_id' => $line['schedule_id'] + $first] + $line, $lines);
        $this->assertEquals($lines, $due, "{$day}, {$when}");
        $this->assertCount($count, $due, "{$day}, {$when}");

        return count($due);
    }

    /** @param list<array<string, mixed>> $rows */
    private function assertTheSchedules(array $rows): void
    {
        $schedules = Schedule::query()->with(['contact', 'lines'])->orderBy('id')->get();
        $this->assertCount(count($rows), $schedules);

        foreach ($rows as $index => $row) {
            $schedule = $schedules[$index];
            $amount = app(ScheduleForms::class)->amount($schedule);
            $this->assertEquals(array_intersect_key($row, array_flip(['kind', 'name', 'contact', 'every', 'unit', 'first_date', 'last_date', 'times', 'amount', 'version', 'made_on', 'retired_on', 'dates'])), [
                'kind' => $schedule->kind,
                'name' => $schedule->name,
                'contact' => $schedule->contact?->name,
                'every' => $schedule->every,
                'unit' => $schedule->unit,
                'first_date' => Dates::plain((string) $schedule->first_date),
                'last_date' => $schedule->last_date === null ? null : Dates::plain((string) $schedule->last_date),
                'times' => $schedule->times,
                'amount' => $amount,
                'version' => $schedule->version,
                'made_on' => $schedule->created_at?->format('Y-m-d'),
                'retired_on' => $schedule->retired_at?->format('Y-m-d'),
                'dates' => ScheduleDates::of($schedule)->through($row['dates_shown_through']),
            ], $row['key']);
        }
    }
}
