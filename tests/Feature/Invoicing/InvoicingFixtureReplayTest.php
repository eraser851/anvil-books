<?php

namespace Tests\Feature\Invoicing;

use App\Invoicing\InvoiceDrafts;
use App\Invoicing\Invoices;
use App\Invoicing\SalesTaxRates;
use App\Journal\JournalDrafts;
use App\Ledger\Balances;
use App\Ledger\EntryInput;
use App\Ledger\LineInput;
use App\Ledger\Lock;
use App\Ledger\Posting;
use App\Ledger\Refused;
use App\Ledger\Reversal;
use App\Ledger\Source;
use App\Models\Contact;
use App\Models\Invoice;
use App\Models\InvoiceDraft;
use App\Models\InvoiceLine;
use App\Models\LedgerAccount;
use App\Models\LedgerEntry;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\SetsUpLarkspurInvoicing;
use Tests\TestCase;

/**
 * The invoicing fixture (tests/Support/LarkspurInvoicing) replayed through
 * this step's services, in the fixture's order, and compared with
 * expected.json as far as step 7 reaches.
 *
 * Through the services: every invoice (drafted, then issued on its day, the
 * 8.25% rate entered through SalesTaxRates on March 30), the copy a void makes
 * (draft 6, corrected and issued), the sales tax journal entry (through
 * JournalDrafts, draft 109), the two closes (through Lock), and three of the
 * fixture's attempts: issuing draft 1 again, issuing draft 7 into closed
 * books, and draft 11's zero total.
 *
 * Stand-ins, because their services are later steps: the carried-in invoices
 * and the carried-in credit are written as rows; each payment, credit note, refund and write-off posts
 * the entry expected.json gives it, through Posting, so the ledger and the
 * entry numbers stay in step; each void is the framework's Reversal of the
 * document's entry, with the memo expected.json gives. Applications, the
 * credit note's and payments' own rows, and the other thirteen attempts are
 * not replayed.
 *
 * Compared: every issued invoice's row and lines (id, number, customer, dates,
 * terms, rate copy, exempt flag and note, the kept copies of the customer's
 * and the business's name and address, totals, the draft it came from and the
 * invoice that draft was copied from); the carried-in invoices' and the
 * carried-in credit's kept copies; every entry's number, id, kind, date,
 * source, memo, reversed entry and lines (those of the stand-ins are what was
 * posted, so they test the numbering and the order, not a document); the
 * receivables by customer after every event; the trial balance at each month
 * end; the counts and the numbering; anvil:ledger:check and
 * anvil:documents:check at the end.
 */
class InvoicingFixtureReplayTest extends TestCase
{
    use RunsOnEngines;
    use SetsUpLarkspurInvoicing;

    /** @var array<string, int> invoice key => invoice id */
    private array $invoiceIds = [];

    /** @var array<string, int> event key => entry id, for the stand-ins a void reverses */
    private array $entryIds = [];

    /** @var array<int, int> fixture draft number => draft id */
    private array $draftIds = [];

    /** @var array<string, array<string, mixed>> expected entries by event key */
    private array $expectedEntries = [];

    private function day(string $date): void
    {
        $this->travelTo("{$date} 12:00:00");
    }

    public function test_the_fixture_replays_through_drafts_and_issuing(): void
    {
        $this->setUpLarkspurInvoicing(withCarriedIn: true);
        $fixture = self::invoicingFixture();
        $expected = self::invoicingExpected();

        foreach ($expected['entries'] as $entry) {
            $this->expectedEntries[$entry['key']] = $entry;
        }

        $receivables = [];

        foreach ($expected['receivables_after_each_event'] as $after) {
            $receivables[$after['event']] = $after;
        }

        $compared = 0;

        foreach ($fixture['events'] as $event) {
            $this->replay($event);

            $this->assertEquals($receivables[$event['key']]['by_customer'], $this->receivablesByCustomer(), "receivables after {$event['key']}");
            $this->assertSame($receivables[$event['key']]['total'], array_sum($this->receivablesByCustomer()), "receivables total after {$event['key']}");
            $compared++;

            foreach ($fixture['lock_changes'] as $change) {
                if ($change['after_event'] === $event['key']) {
                    $this->day($change['changed_on']);
                    app(Lock::class)->close($change['closed_through']);
                    $this->attempts($fixture['not_posted'], $change['key']);
                }
            }

            $this->attempts($fixture['not_posted'], $event['key']);
        }

        $this->assertSame(count($expected['receivables_after_each_event']), $compared);

        // The issued invoices, row and lines.
        foreach ($expected['invoices'] as $want) {
            if ($want['kind'] !== 'invoice') {
                continue;
            }

            $this->assertSame($want, $this->invoiceAsExpected($want), $want['number']);
        }

        $this->assertSame(array_column(array_filter($expected['invoices'], static fn (array $invoice): bool => $invoice['kind'] === 'invoice'), 'number'), Invoice::query()->where('kind', 'invoice')->orderBy('id')->pluck('number')->all());

        // The carried-in invoices and the carried-in credit: id, number and the copies they keep.
        $copies = ['bill_to_name', 'bill_to_address', 'bill_to_email', 'seller_name', 'seller_address', 'tax_exempt', 'tax_exempt_note'];
        foreach ($expected['invoices'] as $want) {
            if ($want['kind'] === 'carried_in') {
                $row = (array) DB::table('invoices')->where('kind', 'carried_in')->where('number', $want['number'])->first();
                $this->assertSame(array_intersect_key($want, array_flip(['id', 'number', ...$copies])), ['id' => (int) $row['id'], 'number' => $row['number']] + $this->copiesOf($row), $want['number']);
            }
        }
        foreach ($expected['carried_in_credits'] as $want) {
            $row = (array) DB::table('credit_notes')->where('kind', 'carried_in')->where('number', $want['number'])->first();
            $this->assertSame(
                array_intersect_key($want, array_flip(['id', 'number', 'date', 'amount', 'reason', ...$copies])),
                ['id' => (int) $row['id'], 'number' => $row['number'], 'date' => substr((string) $row['credit_date'], 0, 10), 'amount' => (int) $row['total_minor'], 'reason' => $row['reason']] + $this->copiesOf($row),
                $want['number'],
            );
            $this->assertNull($row['entry_id']);
        }
        $this->assertSame(count($expected['carried_in_credits']), DB::table('credit_notes')->where('kind', 'carried_in')->count());

        // Every entry after the year's 112.
        $entries = LedgerEntry::query()->where('id', '>', 112)->orderBy('id')->get();
        $this->assertSame(array_column($expected['entries'], 'number'), $entries->pluck('number')->all());

        foreach ($expected['entries'] as $index => $want) {
            $this->assertSame($this->entryAsExpected($want), $this->entryAsStored($entries[$index]), $want['number']);
        }

        // The trial balance at each month end.
        $codes = LedgerAccount::query()->pluck('code', 'id')->all();

        foreach ($expected['trial_balances'] as $date => $trialBalance) {
            $want = [];

            foreach ($trialBalance['rows'] as $row) {
                $want[$row['code']] = $row['debit'] - $row['credit'];
            }

            $got = [];

            foreach (app(Balances::class)->trialBalance($date) as $id => $balance) {
                $got[$codes[$id]] = $balance->minor();
            }

            ksort($want);
            ksort($got);
            $this->assertSame($want, $got, "the trial balance at {$date}");
        }

        // Counts and numbering.
        $counts = $expected['counts'];
        $this->assertSame([$counts['invoices_issued'], $counts['carried_in'], $counts['entries']], [
            Invoice::query()->where('kind', 'invoice')->count(), Invoice::query()->where('kind', 'carried_in')->count(), LedgerEntry::query()->count(),
        ]);
        $byKind = LedgerEntry::query()->where('id', '>', 112)->toBase()->selectRaw('kind, count(*) as n')->groupBy('kind')->pluck('n', 'kind')->map(static fn (mixed $n): int => (int) $n)->all();
        $wantByKind = $counts['by_kind'];
        ksort($byKind);
        ksort($wantByKind);
        $this->assertSame($wantByKind, $byKind);
        $this->assertSame([$counts['ledger_debits']], [(int) DB::table('ledger_lines')->where('amount_minor', '>', 0)->sum('amount_minor')]);
        $this->assertSame(1055, (int) DB::table('sequences')->where('key', 'invoice')->value('next_number'), 'INV-1054 was the last');
        $this->assertSame(141, (int) DB::table('sequences')->where('key', 'journal')->value('next_number'), 'J-0140 was the last');
        $this->assertSame(1, (int) DB::table('sequences')->where('key', 'credit_note')->value('next_number'), 'no credit note is issued by this step');
        $this->assertSame(10, InvoiceDraft::query()->count(), 'drafts 1 to 10, issued; draft 11 discarded');
        $this->assertSame(0, InvoiceDraft::query()->whereNull('issued_invoice_id')->count());

        [$exit, $output] = $this->artisanRun('anvil:ledger:check');
        $this->assertSame(0, $exit, $output);
        [$exit, $output] = $this->artisanRun('anvil:documents:check');
        $this->assertSame(0, $exit, $output);
        $this->assertStringStartsWith('PASS: 10 invoices and 0 credit notes checked', $output);
    }

    /** @param array<string, mixed> $event */
    private function replay(array $event): void
    {
        $drafts = app(InvoiceDrafts::class);

        switch ($event['type']) {
            case 'invoice':
                $this->day($event['drafted_on'] ?? $event['done_on']);
                $fields = ['contact_id' => $this->customerIds[$event['contact']], 'issue_date' => $event['date'], 'lines' => array_map($this->draftLine(...), $event['lines'])];

                if (isset($this->draftIds[$event['draft']])) {
                    $draft = InvoiceDraft::query()->findOrFail($this->draftIds[$event['draft']]);
                    $draft = $drafts->update($draft, $draft->version, $fields + ['copied_from_invoice_id' => $draft->copied_from_invoice_id]);
                } else {
                    $draft = $drafts->create($fields);
                    $this->draftIds[$event['draft']] = $draft->id;
                }

                $this->day($event['done_on']);
                $invoice = app(Invoices::class)->issue($draft, $draft->version);
                $this->assertTrue($invoice->wasRecentlyCreated, $event['key']);
                $this->invoiceIds[$event['key']] = $invoice->id;
                $this->entryIds[$event['key']] = (int) $invoice->entry_id;

                return;

            case 'void':
                $this->day($event['done_on']);
                $want = $this->expectedEntries[$event['key']];
                $reversal = app(Reversal::class)->reverse($this->entryIds[$event['document']], $event['date'], $want['memo']);
                $this->entryIds[$event['key']] = $reversal->id;

                if (isset($event['copy_to_draft'])) {
                    $invoice = Invoice::query()->findOrFail($this->invoiceIds[$event['document']]);
                    $draft = $drafts->create([
                        'contact_id' => $invoice->contact_id, 'issue_date' => $event['date'], 'note' => $invoice->note, 'memo' => $invoice->memo, 'copied_from_invoice_id' => $invoice->id,
                        'lines' => InvoiceLine::query()->where('invoice_id', $invoice->id)->orderBy('line_no')->get()->map(static fn (InvoiceLine $line): array => [
                            'item_id' => $line->item_id, 'description' => $line->description, 'quantity' => $line->quantity, 'unit_price_minor' => $line->unit_price_minor, 'account_id' => $line->account_id, 'taxable' => $line->taxable,
                        ])->all(),
                    ]);
                    $this->draftIds[$event['copy_to_draft']] = $draft->id;
                }

                return;

            case 'tax_rate':
                $this->day($event['done_on']);
                app(SalesTaxRates::class)->add(array_intersect_key($event['rate'], array_flip(['name', 'rate_millionths', 'starts_on'])));

                return;

            case 'journal':
                $this->day($event['done_on']);
                $journal = app(JournalDrafts::class);
                $draft = $journal->create($event['date'], $event['memo'], array_map(fn (array $line): array => ['account_id' => $this->accountId($line['account']), 'amount_minor' => $line['amount']], $event['lines']));
                $this->assertSame($event['draft'], $draft->id);
                $journal->post($draft);

                return;

            case 'apply_credit':
                return; // nothing posts; applications are a later step

            default: // payment, credit_note, refund, write_off: the expected entry, as a stand-in
                $this->day($event['done_on']);
                $want = $this->expectedEntries[$event['key']];
                $entry = app(Posting::class)->post(new EntryInput(
                    new Source($want['source']['type'], $want['source']['id'], $want['source']['event']),
                    $want['date'],
                    $want['memo'],
                    $want['kind'],
                    array_map(fn (array $line): LineInput => new LineInput(
                        $this->accountId($line['account']),
                        $line['debit'] - $line['credit'],
                        $line['contact'] === null ? null : (int) Contact::query()->where('name', $line['contact'])->value('id'),
                    ), $want['lines']),
                ));
                $this->entryIds[$event['key']] = $entry->id;
        }
    }

    /**
     * The fixture's attempts that this step can make, after the event or lock change named.
     *
     * @param  list<array<string, mixed>>  $attempts
     */
    private function attempts(array $attempts, string $after): void
    {
        foreach ($attempts as $attempt) {
            if ($attempt['after'] !== $after) {
                continue;
            }

            if ($attempt['action'] === 'repeat_issue') {
                $this->day($attempt['attempted_on']);
                $before = [Invoice::query()->count(), LedgerEntry::query()->count(), (int) DB::table('sequences')->where('key', 'invoice')->value('next_number')];
                $again = app(Invoices::class)->issue($this->draftIds[$attempt['draft']]);
                $this->assertSame([false, $this->invoiceIds['inv-1045']], [$again->wasRecentlyCreated, $again->id], $attempt['key']);
                $this->assertSame($before, [Invoice::query()->count(), LedgerEntry::query()->count(), (int) DB::table('sequences')->where('key', 'invoice')->value('next_number')]);
            }

            if ($attempt['action'] === 'invoice') {
                $this->day($attempt['attempted_on']);
                $invoice = $attempt['invoice'];
                $draft = app(InvoiceDrafts::class)->create([
                    'contact_id' => $this->customerIds[$invoice['contact']], 'issue_date' => $invoice['date'], 'lines' => array_map($this->draftLine(...), $invoice['lines']),
                ]);
                $this->assertSame($invoice['draft'], count($this->draftIds) + 1, "{$attempt['key']}: the draft's number");
                $this->draftIds[$invoice['draft']] = $draft->id;
                $before = [Invoice::query()->count(), LedgerEntry::query()->count(), (int) DB::table('sequences')->where('key', 'invoice')->value('next_number')];

                try {
                    app(Invoices::class)->issue($draft);
                    $this->fail("{$attempt['key']} is refused.");
                } catch (Refused $refused) {
                    $this->assertSame($attempt['refused_because'], $refused->reasons(), $attempt['key']);
                }

                $this->assertSame($before, [Invoice::query()->count(), LedgerEntry::query()->count(), (int) DB::table('sequences')->where('key', 'invoice')->value('next_number')], "{$attempt['key']}: no number taken");

                if ($attempt['key'] === 'zero-total') {
                    app(InvoiceDrafts::class)->discard($draft);
                }
            }
        }
    }

    /** @return array<string, int> receivables by customer name, from every line posted so far; customers at zero left out */
    private function receivablesByCustomer(): array
    {
        $rows = DB::table('ledger_lines')
            ->join('ledger_accounts', 'ledger_accounts.id', '=', 'ledger_lines.account_id')
            ->join('contacts', 'contacts.id', '=', 'ledger_lines.contact_id')
            ->where('ledger_accounts.code', '1200')
            ->groupBy('contacts.name')
            ->selectRaw('contacts.name as name, sum(ledger_lines.amount_minor) as total')
            ->get();

        $byCustomer = [];

        foreach ($rows as $row) {
            if ((int) $row->total !== 0) {
                $byCustomer[(string) $row->name] = (int) $row->total;
            }
        }

        return $byCustomer;
    }

    /**
     * The stored invoice in expected.json's shape, the fields this step makes.
     *
     * @param  array<string, mixed>  $want
     * @return array<string, mixed>
     */
    private function invoiceAsExpected(array $want): array
    {
        $invoice = Invoice::query()->where('number', $want['number'])->firstOrFail();
        $draft = InvoiceDraft::query()->where('issued_invoice_id', $invoice->id)->firstOrFail();
        $codes = LedgerAccount::query()->pluck('code', 'id')->all();
        $items = array_flip($this->itemIds);
        $keys = array_flip($this->invoiceIds);

        $got = [
            'id' => $invoice->id,
            'key' => $keys[$invoice->id],
            'kind' => $invoice->kind,
            'number' => $invoice->number,
            'customer' => $invoice->bill_to_name,
            'issue_date' => substr((string) $invoice->issue_date, 0, 10),
            'due_date' => substr((string) $invoice->due_date, 0, 10),
            'terms_days' => $invoice->terms_days,
            'draft' => (int) array_search($draft->id, $this->draftIds, true),
            'copied_from' => $draft->copied_from_invoice_id === null ? null : Invoice::query()->whereKey($draft->copied_from_invoice_id)->value('number'),
            'bill_to_name' => $invoice->bill_to_name,
            'bill_to_address' => $invoice->bill_to_address,
            'bill_to_email' => $invoice->bill_to_email,
            'seller_name' => $invoice->seller_name,
            'seller_address' => $invoice->seller_address,
            'tax_rate_name' => $invoice->tax_rate_name,
            'tax_rate_millionths' => $invoice->tax_rate_millionths,
            'tax_exempt' => $invoice->tax_exempt,
            'tax_exempt_note' => $invoice->tax_exempt_note,
            'lines' => InvoiceLine::query()->where('invoice_id', $invoice->id)->orderBy('line_no')->get()->map(static fn (InvoiceLine $line): array => [
                'line_no' => $line->line_no, 'item' => $line->item_id === null ? null : $items[$line->item_id], 'description' => $line->description, 'quantity' => $line->quantity,
                'unit_price' => $line->unit_price_minor, 'amount' => $line->amount_minor, 'account' => $codes[$line->account_id], 'taxable' => $line->taxable,
            ])->all(),
            'subtotal' => $invoice->subtotal_minor,
            'taxable' => $invoice->taxable_minor,
            'exempt' => $invoice->exempt_minor,
            'non_taxable' => $invoice->subtotal_minor - $invoice->taxable_minor - $invoice->exempt_minor,
            'tax' => $invoice->tax_minor,
            'total' => $invoice->total_minor,
            'entry' => LedgerEntry::query()->whereKey($invoice->entry_id)->value('number'),
        ];

        // Void, open balances and statuses are later steps' (voids, payments, the aging).
        return $got + array_diff_key($want, $got);
    }

    /**
     * The kept copies of a carried-in row, read straight from its table.
     *
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function copiesOf(array $row): array
    {
        return [
            'bill_to_name' => $row['bill_to_name'], 'bill_to_address' => $row['bill_to_address'], 'bill_to_email' => $row['bill_to_email'],
            'seller_name' => $row['seller_name'], 'seller_address' => $row['seller_address'],
            'tax_exempt' => (bool) $row['tax_exempt'], 'tax_exempt_note' => $row['tax_exempt_note'],
        ];
    }

    /**
     * @param  array<string, mixed>  $want
     * @return array<string, mixed>
     */
    private function entryAsExpected(array $want): array
    {
        return array_intersect_key($want, array_flip(['id', 'number', 'kind', 'date', 'posted_on', 'source', 'memo', 'reverses', 'lines']));
    }

    /** @return array<string, mixed> */
    private function entryAsStored(LedgerEntry $entry): array
    {
        $lines = DB::table('ledger_lines')
            ->join('ledger_accounts', 'ledger_accounts.id', '=', 'ledger_lines.account_id')
            ->leftJoin('contacts', 'contacts.id', '=', 'ledger_lines.contact_id')
            ->where('entry_id', $entry->id)->orderBy('line_no')
            ->get(['line_no', 'code', 'amount_minor', 'contacts.name as contact']);

        return [
            'id' => $entry->id,
            'number' => $entry->number,
            'kind' => $entry->kind,
            'date' => substr((string) $entry->entry_date, 0, 10),
            'posted_on' => $entry->posted_at->toDateString(), // posted at noon, so the same day in UTC
            'source' => ['type' => $entry->source_type, 'id' => $entry->source_id, 'event' => $entry->source_event],
            'memo' => $entry->memo,
            'reverses' => $entry->reverses_entry_id === null ? null : LedgerEntry::query()->whereKey($entry->reverses_entry_id)->value('number'),
            'lines' => $lines->map(static fn (object $line): array => [
                'line_no' => (int) $line->line_no,
                'account' => (string) $line->code,
                'debit' => max(0, (int) $line->amount_minor),
                'credit' => max(0, -(int) $line->amount_minor),
                'contact' => $line->contact === null ? null : (string) $line->contact,
            ])->all(),
        ];
    }
}
