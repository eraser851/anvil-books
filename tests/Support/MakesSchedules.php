<?php

namespace Tests\Support;

use App\Invoicing\Items;
use App\Models\Contact;
use App\Models\Item;
use App\Models\Schedule;
use App\Models\ScheduleOccurrence;
use App\Recurring\DueLine;
use App\Recurring\DueList;
use App\Recurring\Repair;
use App\Recurring\Schedules;
use Illuminate\Support\Facades\DB;

/**
 * Small books for the schedules' tests: those of the bills tests (RecordsBills:
 * bills from May 1, 2027, the day May 10, 2027, closed through December 31,
 * 2026) with the item Tuning; the form of a schedule of each kind; and an answer
 * written straight into its table, since nothing writes one yet.
 */
trait MakesSchedules
{
    use RecordsBills {
        rowsWritten as private rowsOfBills;
    }

    protected Item $tuning;

    protected function startScheduleBooks(): void
    {
        $this->startBillBooks();
        $this->tuning = app(Items::class)->create(['name' => 'Tuning', 'description' => 'Piano tuning', 'unit_price_minor' => 16500, 'account_id' => $this->accountId('4010'), 'taxable' => false]);
    }

    /**
     * A schedule's form, monthly from May 5, 2027 unless said otherwise: a bill
     * of $850.00 rent, an expense of $120.00 on the card, a journal entry of
     * $53.50, or an invoice for one tuning.
     *
     * @param  array<string, mixed>  $fields
     * @param  list<array{0: string|null, 1: int|null, 2?: string|null}>|null  $lines  account code, amount, memo
     * @return array<string, mixed>
     */
    protected function scheduleForm(string $kind = Schedule::KIND_BILL, array $fields = [], ?array $lines = null): array
    {
        $of = fn (array $lines): array => array_map(fn (array $line): array => [
            'account_id' => $line[0] === null ? null : $this->accountId($line[0]), 'amount_minor' => $line[1], 'memo' => $line[2] ?? null,
        ], $lines);

        return $fields + match ($kind) {
            Schedule::KIND_BILL => ['name' => 'Rent', 'contact_id' => $this->vendor('Cedar Lane Properties')->id, 'lines' => $of($lines ?? [['6010', 85000, 'Workshop rent']])],
            Schedule::KIND_EXPENSE => ['name' => 'Hosting', 'contact_id' => $this->vendor()->id, 'account_id' => $this->accountId('2010'), 'method' => 'card', 'lines' => $of($lines ?? [['6060', 12000]])],
            Schedule::KIND_JOURNAL => ['name' => 'Insurance used', 'lines' => $of($lines ?? [['6020', 5350], ['1300', -5350]])],
            Schedule::KIND_INVOICE => ['name' => 'Monthly tuning', 'contact_id' => $this->customer()->id, 'lines' => [['item_id' => $this->tuning->id, 'quantity' => '1']]],
        } + ['every' => 1, 'unit' => 'month', 'first_date' => '2027-05-05', 'last_date' => null, 'times' => null, 'memo' => null];
    }

    /**
     * @param  array<string, mixed>  $fields
     * @param  list<array{0: string|null, 1: int|null, 2?: string|null}>|null  $lines
     */
    protected function makeSchedule(string $kind = Schedule::KIND_BILL, array $fields = [], ?array $lines = null): Schedule
    {
        return app(Schedules::class)->create($kind, $this->scheduleForm($kind, $fields, $lines));
    }

    protected function customer(string $name = 'Pinecrest Senior Living'): Contact
    {
        return Contact::query()->where('name', $name)->firstOrFail();
    }

    protected function answer(Schedule $schedule, string $due, string $answer, ?string $type = null, ?int $document = null, int $attempt = 1): ScheduleOccurrence
    {
        return ScheduleOccurrence::query()->create([
            'schedule_id' => $schedule->id, 'due_date' => $due, 'attempt' => $attempt, 'answer' => $answer, 'document_type' => $type, 'document_id' => $document,
            'reason' => null, 'recorded_at' => now(), 'recorded_by' => 1,
        ]);
    }

    /** @return list<array{0: string, 1: string, 2: int}> what is due: the schedule's name, the date, the attempt */
    protected function due(string $day = '2027-05-10'): array
    {
        return array_map(static fn (DueLine $line): array => [$line->schedule->name, $line->dueDate, $line->attempt], app(DueList::class)->on($day));
    }

    /** @return list<string> */
    protected static function names(DueLine $line): array
    {
        return array_map(static fn (Repair $repair): string => $repair->name, $line->toRepair);
    }

    /** @return array<string, int|string> as RecordsBills', with the schedules as they are */
    protected function rowsWritten(): array
    {
        return $this->rowsOfBills() + [
            'schedules' => DB::table('schedules')->get()->toJson(), 'schedule_lines' => DB::table('schedule_lines')->get()->toJson(), 'schedule_occurrences' => DB::table('schedule_occurrences')->count(),
        ];
    }
}
