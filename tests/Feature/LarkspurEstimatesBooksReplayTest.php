<?php

namespace Tests\Feature;

use App\Contacts\Contacts;
use App\Invoicing\InvoiceArithmetic;
use App\Invoicing\InvoiceDrafts;
use App\Invoicing\Invoices;
use App\Invoicing\Receivables;
use App\Invoicing\SalesTaxSummary;
use App\Journal\JournalDrafts;
use App\Ledger\Balances;
use App\Ledger\Dates;
use App\Ledger\Lock;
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
use Tests\Support\ReplaysLarkspurRecurring;
use Tests\TestCase;

/**
 * The books' side of the estimates fixture (tests/Support/LarkspurEstimates)
 * replayed through the services on top of every earlier one: each entry,
 * invoice and report of February and March 2028.
 *
 * The estimates themselves are not replayed: they have no services yet. An
 * estimate event does nothing here, a copy to an invoice is an invoice draft
 * typed with the estimate's lines, a new contact is a vendor until it is made a
 * customer by hand before its first invoice. What this shows is that the fixture's books are
 * what the app records, and that the estimates' figures are InvoiceArithmetic's.
 */
class LarkspurEstimatesBooksReplayTest extends TestCase
{
    use ComparesLarkspurBillsReadings;
    use ReplaysLarkspurRecurring;
    use RunsOnEngines;

    /** @var array<string, int> the event that made an invoice or journal draft => its id */
    private array $draftIds = [];

    private static function fixture(string $file): array
    {
        return json_decode((string) file_get_contents(base_path("tests/Support/LarkspurEstimates/{$file}.json")), true, 512, JSON_THROW_ON_ERROR);
    }

    public function test_the_books_of_the_two_months_are_what_the_services_record(): void
    {
        $fixture = self::fixture('estimates');
        $said = self::fixture('expected');
        $this->replayLarkspurRecurring();
        $this->travelTo("{$fixture['setup']['date']} 12:00:00");

        foreach ($fixture['setup']['new_contacts'] as $contact) {
            // The services refuse a contact who is neither a customer nor a vendor, which the fixture's are: a vendor stands in.
            $this->customerIds[$contact['key']] = app(Contacts::class)->create(['is_vendor' => true] + array_diff_key($contact, ['key' => 0]))->id;
        }

        $estimates = array_column($said['estimates'], null, 'key');

        foreach ($fixture['events'] as $event) {
            $this->travelTo("{$event['done_on']} 12:00:00");
            $this->replayTheBooksPart($event, $estimates);

            foreach ($fixture['lock_changes'] as $change) {
                if ($change['after_event'] === $event['key']) {
                    $this->travelTo("{$change['changed_on']} 12:00:00");
                    app(Lock::class)->close($change['closed_through']);
                }
            }
        }

        $this->assertTheFiguresOfTheEstimates($estimates);
        $this->assertTheEntries($said);
        $this->assertTheInvoices($said);
        $this->assertTheReadings($said);

        foreach (['anvil:ledger:check', 'anvil:documents:check'] as $check) {
            $this->artisan($check)->assertExitCode(0);
        }
    }

    /**
     * @param  array<string, mixed>  $event
     * @param  array<string, array<string, mixed>>  $estimates
     */
    private function replayTheBooksPart(array $event, array $estimates): void
    {
        $key = $event['key'];
        $drafts = [];
        $service = app(InvoiceDrafts::class);

        switch ($event['type']) {
            case 'estimate_draft':
            case 'change_estimate_draft':
            case 'issue_estimate':
            case 'answer':
                return;
            case 'copy_to_invoice':
                $from = $estimates[$event['estimate']];
                $this->draftIds[$key] = $service->create([
                    'contact_id' => Contact::query()->where('name', $from['contact'])->sole()->id, 'issue_date' => $event['done_on'],
                    'lines' => array_map(fn (int $line): array => $this->draftLine($from['lines'][$line - 1]), $event['lines']),
                ])->id;

                return;
            case 'change_invoice_draft':
                $draft = InvoiceDraft::query()->findOrFail($this->draftIds[$event['draft_of']]);
                $fields = ['contact_id' => $draft->contact_id, 'lines' => array_map($this->draftLine(...), $event['changes']['lines'])];
                // Dated in the closed month it is refused, and a contact who is not a customer is refused by the services as they are.
                $draft = $service->update($draft, $draft->version, $fields + ['issue_date' => '2028-02-29']);
                $this->assertRefused([Reasons::DATE_IN_CLOSED_BOOKS, Reasons::NOT_A_CUSTOMER], $draft->id);
                $service->update($draft, $draft->version, $fields + ['issue_date' => $event['done_on']]);
                $this->assertRefused([Reasons::NOT_A_CUSTOMER], $draft->id);
                app(Contacts::class)->change($draft->contact_id, ['is_customer' => true]);

                return;
            case 'discard_draft':
                $service->discard($this->draftIds[$event['draft_of']]);

                return;
            case 'issue_invoice':
                $this->replayedInvoices[$key] = app(Invoices::class)->issue($this->draftIds[$event['draft_of']])->id;

                return;
            case 'post_draft':
                app(JournalDrafts::class)->post($this->draftIds[$event['draft_of']]);

                return;
            case 'make':
                $made = $this->makeFromTheFixture($event);
                isset($event['draft']) ? $this->draftIds[$key] = $made->document->id : $this->replayedBills[$key] = $made->document->id;

                return;
            case 'bill_payment':
                $this->billPaymentFromTheFixture($event, $key);

                return;
            case 'transfer':
                $this->transferFromTheFixture($event, $key);

                return;
            default:
                $this->replayEvent($event, $drafts);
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

    /** @param array<string, array<string, mixed>> $estimates */
    private function assertTheFiguresOfTheEstimates(array $estimates): void
    {
        foreach ($estimates as $estimate) {
            $lines = array_map(static fn (array $line): array => ['quantity' => $line['quantity'], 'unit_price_minor' => $line['unit_price'], 'taxable' => $line['taxable'], 'account_id' => 1], $estimate['lines']);
            $figures = InvoiceArithmetic::figures($lines, $estimate['tax_exempt'], $estimate['rate_millionths']);
            $this->assertSame(
                [$estimate['subtotal'], $estimate['taxable'], $estimate['exempt'], $estimate['tax'], $estimate['total'], array_column($estimate['lines'], 'amount')],
                [$figures->subtotalMinor, $figures->taxableMinor, $figures->exemptMinor, $figures->taxMinor, $figures->totalMinor, $figures->lineAmounts],
                $estimate['number'],
            );
        }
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
