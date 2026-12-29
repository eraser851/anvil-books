<?php

namespace Tests\Feature;

use App\Invoicing\InvoiceDrafts;
use App\Invoicing\Invoices;
use App\Invoicing\Receivables;
use App\Invoicing\SalesTaxSummary;
use App\Ledger\Balances;
use App\Ledger\Dates;
use App\Ledger\Reasons;
use App\Ledger\Refused;
use App\Ledger\Reports\ByContact;
use App\Models\Contact;
use App\Models\Invoice;
use App\Models\InvoiceDraft;
use App\Models\LedgerAccount;
use App\Models\LedgerEntry;
use App\Models\LedgerLine;
use App\Models\ScheduleOccurrence;
use App\Recurring\DueLine;
use App\Recurring\DueList;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\ComparesLarkspurBillsReadings;
use Tests\Support\ReplaysLarkspurEstimates;
use Tests\TestCase;

/**
 * The books' side of the estimates fixture (tests/Support/LarkspurEstimates)
 * replayed through the services on top of every earlier one: each entry,
 * invoice and report of February and March 2028.
 *
 * The estimates are written, changed, issued, answered and copied to invoices
 * through their own services; Tests\Feature\Estimates\LarkspurEstimatesReplayTest
 * compares them. What this shows is that the fixture's books are what the app
 * records with estimates among them.
 */
class LarkspurEstimatesBooksReplayTest extends TestCase
{
    use ComparesLarkspurBillsReadings;
    use ReplaysLarkspurEstimates;
    use RunsOnEngines;

    public function test_the_books_of_the_two_months_are_what_the_services_record(): void
    {
        $said = self::estimatesFixture('expected');
        // Dated in the closed month it is refused, for that alone: that the contact is not a customer yet stops no copied draft, and a refusal makes them none.
        $this->replayLarkspurEstimates(after: function (array $event): void {
            if ($event['type'] === 'change_invoice_draft') {
                $draft = InvoiceDraft::query()->with('lines')->findOrFail($this->replayedDrafts[$event['draft_of']]);
                $fields = ['contact_id' => $draft->contact_id, 'lines' => array_map($this->draftLine(...), $event['changes']['lines'])];
                $this->assertSame([[], true], [($view = app(InvoiceDrafts::class)->view($draft))->refusals, $view->makesCustomer]);
                $draft = app(InvoiceDrafts::class)->update($draft, $draft->version, $fields + ['issue_date' => '2028-02-29']);
                $this->assertRefused([Reasons::DATE_IN_CLOSED_BOOKS], $draft->id);
                $this->assertFalse(Contact::query()->findOrFail($draft->contact_id)->is_customer);
                app(InvoiceDrafts::class)->update($draft, $draft->version, $fields + ['issue_date' => $event['done_on']]);
            }
        });

        $this->assertTheEntries($said);
        $this->assertTheInvoices($said);
        $this->assertTheReadings($said);

        foreach (['anvil:ledger:check', 'anvil:documents:check'] as $check) {
            $this->artisan($check)->assertExitCode(0);
        }
    }

    /** @param list<string> $reasons */
    private function assertRefused(array $reasons, int $draft): void
    {
        $before = LedgerEntry::query()->count();

        try {
            app(Invoices::class)->issue($draft);
            $this->fail('The invoice was issued.');
        } catch (Refused $refused) {
            $this->assertEqualsCanonicalizing($reasons, $refused->reasons());
        }

        $this->assertSame($before, LedgerEntry::query()->count());
    }

    /** @param array<string, mixed> $said */
    private function assertTheEntries(array $said): void
    {
        $contacts = Contact::query()->pluck('name', 'id')->all();
        $codes = LedgerAccount::query()->pluck('code', 'id')->all();
        $numbers = LedgerEntry::query()->pluck('number', 'id')->all();
        $got = LedgerEntry::query()->where('id', '>', $said['counts']['entries_before'])->orderBy('id')->get()->map(static function (LedgerEntry $entry) use ($contacts, $codes, $numbers): array {
            $lines = LedgerLine::query()->where('entry_id', $entry->id)->orderBy('line_no')->get()->map(static fn (LedgerLine $line): array => [
                'line_no' => $line->line_no, 'account' => $codes[$line->account_id], 'debit' => max(0, $line->amount_minor), 'credit' => max(0, -$line->amount_minor), 'contact' => $line->contact_id === null ? null : $contacts[$line->contact_id], 'memo' => $line->memo,
            ])->all();

            return [
                'id' => $entry->id, 'number' => $entry->number, 'kind' => $entry->kind, 'date' => Dates::plain((string) $entry->entry_date), 'posted_on' => $entry->posted_at->toDateString(), 'source' => ['type' => $entry->source_type, 'id' => $entry->source_id, 'event' => $entry->source_event], 'memo' => $entry->memo,
                'reverses' => $entry->reverses_entry_id === null ? null : $numbers[$entry->reverses_entry_id], 'reversed_by' => $entry->reversedBy()->value('number'), 'debits' => array_sum(array_column($lines, 'debit')), 'lines' => $lines,
            ];
        })->all();

        $this->assertSame(array_map(static fn (array $row): array => array_diff_key($row, ['key' => 0, 'document' => 0]), $said['entries']), $got);
    }

    /** @param array<string, mixed> $said */
    private function assertTheInvoices(array $said): void
    {
        $got = Invoice::query()->where('id', '>', 22)->orderBy('id')->get()->map(static fn (Invoice $invoice): array => [
            $invoice->number, InvoiceDraft::query()->where('issued_invoice_id', $invoice->id)->sole()->id, Dates::plain((string) $invoice->issue_date), Dates::plain((string) $invoice->due_date), $invoice->tax_rate_millionths, $invoice->subtotal_minor, $invoice->tax_minor, $invoice->total_minor,
        ])->all();
        $this->assertSame(array_map(static fn (array $q): array => [$q['number'], $q['draft'], $q['issue_date'], $q['due_date'], $q['rate_millionths'], $q['subtotal'], $q['tax'], $q['total']], $said['invoices']), $got);
        $this->assertSame(array_column(array_filter($said['schedule_occurrences'], static fn (array $o): bool => $o['id'] > 14), 'due_date'), ScheduleOccurrence::query()->where('id', '>', 14)->orderBy('id')->get()->map(static fn (ScheduleOccurrence $o): string => Dates::plain((string) $o->due_date))->all());
    }

    /** @param array<string, mixed> $said */
    private function assertTheReadings(array $said): void
    {
        $codes = LedgerAccount::query()->pluck('code', 'id')->all();
        $names = Contact::query()->pluck('name', 'id')->all();

        foreach ($said['trial_balances'] as $date => $want) {
            $got = [];

            foreach (app(Balances::class)->trialBalance($date) as $id => $balance) {
                $got[$codes[$id]] = $balance->minor();
            }

            $this->assertEquals(array_filter(array_map(static fn (array $row): int => $row['debit'] - $row['credit'], array_column($want['rows'], null, 'code'))), array_filter($got), $date);
            $payables = app(ByContact::class)->on($date)->payables;
            $this->assertSame($said['payables'][$date]['total'], $payables['total']->minor(), $date);
        }

        // Balance sheets, retained earnings, income statements, receivables and the general ledger; and what is owed.
        $this->assertTheReports($said);
        $this->assertWhatYouOwe($said['what_you_owe']);

        foreach ($said['receivables_by_age'] as $date => $want) {
            $aging = app(Receivables::class)->agingOn($date);
            $figures = static fn (array $of): array => $of['buckets'] + ['credit' => $of['credit_minor'], 'total' => $of['total_minor']];
            $this->assertSame([$want['by_customer'], $want['totals']], [array_combine(array_column($aging->customers, 'customer'), array_map($figures, $aging->customers)), $figures($aging->totals)], $date);
            $this->assertSame(array_map(static fn (array $q): array => [$q['number'], $q['customer'], $q['bucket'], $q['open']], $want['invoices']), array_map(static fn (array $q): array => [$q['number'], $names[$q['contact_id']], $q['bucket'], $q['open_minor']], $aging->invoices), $date);
        }

        foreach ($said['sales_tax'] as $label => $want) {
            $got = app(SalesTaxSummary::class)->between($want['from'], $want['to']);
            $this->assertTrue($got['agrees'], $label);
            $this->assertSame($want['net'], $got['net'], $label);
            $this->assertSame($want['by_rate'], array_map(static fn (array $row): array => array_diff_key($row, ['rate' => 0]), $got['by_rate']), $label);
            $this->assertSame([$want['account_moved_by_documents'], $want['account_moved_by_other_entries'], $want['account_moved']], [$got['account_moved_by_documents'], $got['account_moved_by_other_entries'], $got['account_moved']], $label);
        }

        // The draws nobody answered are still due at the end, and only they.
        $day = '2028-03-31';
        $this->travelTo("{$day} 12:00:00");
        $this->assertSame(array_map(static fn (array $l): array => [$l['schedule'], $l['due_date'], $l['offered_date']], $said['due_lists'][$day]), array_map(static fn (DueLine $l): array => [$l->schedule->name, $l->dueDate, $l->offeredDate], app(DueList::class)->on($day)));

        $accounts = ['checking' => ['1010', 1], 'savings' => ['1020', 1], 'card_owed' => ['2010', -1], 'receivables' => ['1200', 1], 'prepaid' => ['1300', 1], 'payables' => ['2100', -1], 'sales_tax_owed' => ['2200', -1]];
        $this->assertSame(array_keys($accounts), $said['balances_by_day']['columns']);

        foreach ($said['balances_by_day']['days'] as $day => $want) {
            $this->assertSame($want, array_map(fn (array $of): int => $of[1] * (int) DB::table('ledger_lines')->where('account_id', $this->accountId($of[0]))->where('entry_date', '<=', $day)->sum('amount_minor'), array_values($accounts)), $day);
        }
    }
}
