<?php

namespace Tests\Support;

use Anvil\Core\Clock;
use Anvil\Platform\Support\ProductIcons;
use App\Banking\RecordAs;
use App\Ledger\Dates;
use App\Models\Expense;
use App\Models\Schedule;
use App\Models\ScheduleOccurrence;
use App\Recurring\DueLine;
use App\Recurring\DueList;
use Illuminate\Routing\Route as TheRoute;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

/**
 * Every GET address of the application, from its own list of routes, over the
 * books of the bills fixture or the recurring one after it: each parameter of
 * a route is filled in from the rows of the books. A route with a parameter
 * nobody named here fails, so a page added later is not left out in silence.
 */
trait OpensEveryAddress
{
    /** @var array<string, list<string|int>> a route's parameter => what is put there; "route name parameter" where one name means two things */
    private array $values = [];

    /** What goes into each route's parameters, from the rows of the books. */
    protected function fillTheAddresses(): void
    {
        $ends = static fn (string $table, ?string $where = null): array => array_values(array_unique(array_map(intval(...), [DB::table($table)->when($where !== null, static fn ($query) => $query->whereRaw($where))->min('id'), DB::table($table)->when($where !== null, static fn ($query) => $query->whereRaw($where))->max('id')])));
        $all = static fn (string $table): array => array_map(intval(...), DB::table($table)->orderBy('id')->pluck('id')->all());

        $this->values = [
            'account' => array_map($this->accountId(...), ['1010', '1020', '2010', '6010']),
            'contact' => array_map(fn (string $name): int => $this->customerIds[$name], ['cedar', 'pellbrook', 'pinecrest']),
            'deposit' => $ends('deposits'), 'import' => $ends('bank_imports'), 'line' => $all('bank_lines'), 'match' => $ends('bank_matches'), 'rule' => $ends('bank_rules'), 'start' => $ends('bank_starts'), 'statement' => $ends('reconciliations'),
            'bank.record kind' => array_column(RecordAs::cases(), 'value'),
            'recurring.schedules.create kind' => Schedule::KINDS,
            'year' => [2026, 2027, 2028],
            'refund' => $ends('customer_refunds'), 'expenses.bills.refunds.show refund' => $ends('vendor_credit_refunds'), 'expenses.bills.refunds.void refund' => $ends('vendor_credit_refunds'),
            'credit' => $ends('vendor_credits'), 'run' => [md5('run-oct')], 'payment' => $ends('customer_payments'),
            'expenses.bills.payments.show payment' => $ends('bill_payments'), 'expenses.bills.payments.void payment' => $ends('bill_payments'),
            'application' => $ends('bill_applications'), 'bill' => $ends('vendor_bills'), 'transfer' => $ends('transfers'), 'expense' => $ends('expenses'),
            'draft' => $all('invoice_drafts'), 'journal.edit draft' => $all('journal_drafts'), 'journal.confirm draft' => $all('journal_drafts'),
            'entry' => [...$ends('ledger_entries'), ...$ends('ledger_entries', "kind = 'journal' and reverses_entry_id is null and id not in (select reverses_entry_id from ledger_entries where reverses_entry_id is not null)")], 'creditNote' => $ends('credit_notes'), 'invoice' => $ends('invoices'), 'item' => $ends('items'), 'writeOff' => $ends('write_offs'),
            'schedule' => $all('schedules'),
            'estimate' => $all('estimates'), 'estimateDraft' => $all('estimate_drafts'),
            // One record of each kind the books have.
            'record' => array_map(intval(...), DB::table('activity_history')->groupBy('action')->orderBy('action')->selectRaw('min(id) as id')->pluck('id')->all()),
            'icons.show file' => ProductIcons::files(), 'path' => ['nothing'], 'fallbackPlaceholder' => ['no-such-page'],
        ];
    }

    /** @param list<string> $without the routes these books have nothing for @return array<string, string> every GET address of the application => its route's name */
    protected function addresses(array $without = []): array
    {
        $addresses = [];

        foreach (Route::getRoutes()->getRoutes() as $route) {
            if (! in_array('GET', $route->methods(), true)) {
                continue;
            }

            $name = $route->getName() ?? $route->uri();
            $filled = $this->filled($route, $name);
            $this->assertSame(in_array($name, $without, true), $filled === [], "{$name}: something of the books to open it with");

            foreach ($filled as $with) {
                $addresses[url(strtr($route->uri(), $with))] = $name;
            }
        }

        return $addresses;
    }

    /** @return list<array<string, string>> each way to fill a route's parameters: "{name}" => value */
    private function filled(TheRoute $route, string $name): array
    {
        $names = $route->parameterNames();

        if (in_array('receipt', $names, true)) {
            $type = match (true) {
                str_contains($name, 'credits') => 'vendor_credit', str_contains($name, 'bills') => 'vendor_bill', str_contains($name, 'transfers') => 'transfer', default => 'expense',
            };

            return DB::table('receipts')->where('document_type', $type)->orderBy('id')->get()->map(static fn (object $receipt): array => ['{document}' => (string) $receipt->document_id, '{receipt}' => (string) $receipt->id])->all();
        }

        if (in_array('attempt', $names, true)) {
            return $this->datesToAnswer(in_array('expense', $names, true));
        }

        $filled = [[]];

        foreach ($names as $parameter) {
            $values = $this->values["{$name} {$parameter}"] ?? $this->values[$parameter] ?? $this->fail("Say in fillTheAddresses() what \"{$parameter}\" of {$name} is, so that its page is opened here too.");
            $filled = array_merge(...array_map(static fn (array $with): array => array_map(static fn (string|int $value): array => $with + ['{'.$parameter.'}' => (string) $value], $values), $filled));
        }

        return $filled;
    }

    /** Every date due, every date answered, and one not due yet; for a link, with every expense that may be the one, or the last. @return list<array<string, string>> */
    private function datesToAnswer(bool $withExpense): array
    {
        $dates = array_map(static fn (DueLine $line): array => [$line->schedule->id, $line->dueDate, $line->attempt, $line->mayBe], app(DueList::class)->on(Clock::date()));
        $answered = ScheduleOccurrence::query()->orderBy('id')->get()->map(static fn (ScheduleOccurrence $row): array => [$row->schedule_id, Dates::plain((string) $row->due_date), $row->attempt, []])->all();
        $later = array_map(static fn (int $id): array => [$id, '2028-12-01', 1, []], array_slice($this->values['schedule'], 0, 1));
        $filled = [];

        foreach ([...$dates, ...$answered, ...$later] as [$schedule, $date, $attempt, $mayBe]) {
            $with = ['{schedule}' => (string) $schedule, '{date}' => $date, '{attempt}' => (string) $attempt];

            foreach ($withExpense ? ($mayBe === [] ? [Expense::query()->max('id')] : array_column($mayBe, 'id')) : [null] as $expense) {
                $filled[] = $with + ($expense === null ? [] : ['{expense}' => (string) $expense]);
            }
        }

        return $filled;
    }
}
