<?php

namespace Tests\Feature\Invoicing;

use App\Invoicing\CreditNotes;
use App\Invoicing\DocumentVoids;
use App\Invoicing\InvoiceDrafts;
use App\Invoicing\Invoices;
use App\Invoicing\SalesTaxRates;
use App\Invoicing\Settlements;
use App\Journal\JournalDrafts;
use App\Ledger\Balances;
use App\Ledger\Lock;
use App\Ledger\Refused;
use App\Models\Contact;
use App\Models\CreditNote;
use App\Models\CreditNoteLine;
use App\Models\DocumentVoid;
use App\Models\Invoice;
use App\Models\InvoiceApplication;
use App\Models\InvoiceDraft;
use App\Models\InvoiceLine;
use App\Models\LedgerAccount;
use App\Models\LedgerEntry;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\SetsUpLarkspurInvoicing;
use Tests\Support\WritesSettlementStandIns;
use Tests\TestCase;

/**
 * The invoicing fixture (tests/Support/LarkspurInvoicing) replayed through
 * the services built so far, in the fixture's order, and compared with
 * expected.json as far as order step 8 reaches.
 *
 * Through the services: every invoice (drafted, then issued on its day, the
 * 8.25% rate entered through SalesTaxRates on March 30); the void of INV-1049
 * with its copy (DocumentVoids::voidAndCopy(), draft 6, then corrected and
 * issued); the void of INV-1048 from closed books, which releases the
 * carried-in credit applied to it (DocumentVoids::voidInvoice()); CN-0001 and
 * its application to INV-1047 (CreditNotes::issue()); the sales tax journal
 * entry (through JournalDrafts, draft 109); the two closes (through Lock);
 * and six of the fixture's attempts: issuing draft 1 again, the credit note
 * larger than its invoice, voiding INV-1047 while CN-0001 names it, issuing
 * draft 7 into closed books, voiding INV-1053 while its write-off stands, and
 * draft 11's zero total.
 *
 * Stand-ins, because their services are later steps (WritesSettlementStandIns):
 * the carried-in invoices and the carried-in credit are written as rows at
 * setup; each payment, the refund and the write-off post the entry
 * expected.json gives them through Posting and write their rows; their
 * applications and the two credit applications are written as the rows
 * expected.json gives (ids, dates, sources, amounts); the void of payment 9 is
 * the framework's Reversal and a row of voids. The other ten attempts (the
 * payment, refund, apply-credit and journal ones) are not replayed.
 *
 * Compared: every issued invoice's row and lines (id, number, customer, dates,
 * terms, rate copy, exempt flag and note, the kept copies, totals, the draft
 * it came from and the invoice that draft was copied from), its void, and its
 * open balance on every date expected.json lists; every invoice's open amount
 * and, for a void one, its status at each month end; the carried-in invoices'
 * and the carried-in credit's kept copies; CN-0001's row, lines, totals, tax,
 * copies and entry; the three voids rows; the eighteen applications with
 * their ids and order; each customer's credit on the dates expected.json
 * gives; every entry's number, id, kind, date, source, memo, reversed entry
 * and lines; the receivables by customer after every event; the trial balance
 * at each month end; the counts and the numbering; anvil:ledger:check and
 * anvil:documents:check at the end.
 */
class InvoicingFixtureReplayTest extends TestCase
{
    use RunsOnEngines;
    use SetsUpLarkspurInvoicing;
    use WritesSettlementStandIns;

    /** @var array<string, int> invoice key => invoice id */
    private array $invoiceIds = [];

    /** @var array<int, int> payment number (1, 2, ...) => customer_payments id */
    private array $paymentIds = [];

    /** @var array<string, int> payment event key => customer_payments id */
    private array $paymentByKey = [];

    /** @var list<array<string, mixed>> expected.json's applications, in id order */
    private array $expectedApplications = [];

    /** The index in expectedApplications of the next row to be written. */
    private int $nextApplication = 0;

    /** @var list<string> the credit note and void attempts made */
    private array $madeAttempts = [];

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

        $this->expectedApplications = $expected['applications'];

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
        $this->assertSame(count($this->expectedApplications), $this->nextApplication, 'every application was written');
        $this->assertSame(['credit-note-over-invoice', 'void-while-credit-note', 'void-while-written-off'], $this->madeAttempts);

        // CN-0001: its row, lines, totals, tax, copies and entry.
        foreach ($expected['credit_notes'] as $want) {
            $this->assertSame($want, $this->creditNoteAsExpected($want), $want['number']);
        }

        $this->assertSame(array_column($expected['credit_notes'], 'number'), CreditNote::query()->where('kind', 'credit_note')->orderBy('id')->pluck('number')->all());

        // The voids, in id order. Each form's request key is its event's key (conventions, request_keys), hashed to the key's shape.
        $voidKeys = array_combine(array_map('md5', array_column($expected['voids'], 'key')), array_column($expected['voids'], 'key'));
        $this->assertSame($expected['voids'], DocumentVoid::query()->orderBy('id')->get()->map(fn (DocumentVoid $void): array => [
            'id' => $void->id,
            'key' => $voidKeys[$void->request_key] ?? $void->request_key,
            // The fixture names a payment's void "payment"; the voids table's document type for it is customer_payment (DocumentVoid::DOCUMENT_TYPES).
            'document_type' => $void->document_type === 'customer_payment' ? 'payment' : $void->document_type,
            'document' => $this->documentLabel($void->document_type, $void->document_id),
            'date' => substr((string) $void->void_date, 0, 10),
            'reason' => $void->reason,
            'reversal_entry' => LedgerEntry::query()->whereKey($void->reversal_entry_id)->value('number'),
        ])->all());

        // The applications and releases, with their ids and order.
        $this->assertSame($expected['applications'], InvoiceApplication::query()->orderBy('id')->get()->map(fn (InvoiceApplication $row): array => [
            'id' => $row->id,
            'date' => substr((string) $row->applied_date, 0, 10),
            'invoice' => Invoice::query()->whereKey($row->invoice_id)->value('number'),
            'from_type' => $row->from_type,
            'from' => $this->fromLabel($row->from_type, $row->from_id),
            'amount' => $row->amount_minor,
            'reason' => $row->reason,
            'releases' => $row->releases_application_id,
        ])->all());

        // Each invoice's open amount and, where it is void, its status at each month end; each customer's credit.
        $settlements = app(Settlements::class);

        foreach ($expected['invoice_status'] as $date => $statuses) {
            foreach ($statuses as $number => $want) {
                $invoice = Invoice::query()->where('number', (string) $number)->firstOrFail();
                $void = $settlements->voidOf('invoice', $invoice->id);
                $this->assertSame($want['open'], $settlements->openBalance($invoice, $date), "{$number} open on {$date}");
                $this->assertSame($want['status'] === 'void', $void !== null && substr((string) $void->void_date, 0, 10) <= $date, "{$number} void on {$date}");
            }
        }

        foreach ($expected['customer_credit'] as $date => $credits) {
            $got = [];

            foreach ($this->customerIds as $id) {
                $credit = $settlements->creditOn($id, $date);

                if ($credit !== 0) {
                    $got[(string) Contact::query()->whereKey($id)->value('name')] = $credit;
                }
            }

            ksort($got);
            ksort($credits);
            $this->assertSame($credits, $got, "customers' credit on {$date}");
        }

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
        $this->assertSame(2, (int) DB::table('sequences')->where('key', 'credit_note')->value('next_number'), 'CN-0001 was the last');
        $this->assertSame([$counts['credit_notes'], $counts['carried_in_credits'], $counts['voids'], $counts['applications']], [
            CreditNote::query()->where('kind', 'credit_note')->count(), CreditNote::query()->where('kind', 'carried_in')->count(), DocumentVoid::query()->count(), InvoiceApplication::query()->count(),
        ]);
        $this->assertSame(10, InvoiceDraft::query()->count(), 'drafts 1 to 10, issued; draft 11 discarded');
        $this->assertSame(0, InvoiceDraft::query()->whereNull('issued_invoice_id')->count());

        [$exit, $output] = $this->artisanRun('anvil:ledger:check');
        $this->assertSame(0, $exit, $output);
        [$exit, $output] = $this->artisanRun('anvil:documents:check');
        $this->assertSame(0, $exit, $output);
        $this->assertStringStartsWith('PASS: 10 invoices and 1 credit note checked', $output);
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

                if (isset($this->paymentByKey[$event['document']])) {
                    // A payment's void is step 9's: the Reversal and a row of voids, as a stand-in.
                    $reversal = $this->voidStandIn('customer_payment', $this->paymentByKey[$event['document']], $event['date'], $event['reason'], $want['memo'], md5($event['key']));
                    $this->entryIds[$event['key']] = $reversal->id;

                    return;
                }

                $voids = app(DocumentVoids::class);
                $invoiceId = $this->invoiceIds[$event['document']];

                if (isset($event['copy_to_draft'])) {
                    $made = $voids->voidAndCopy($invoiceId, $event['date'], $event['reason'], md5($event['key']));
                    $this->assertSame($invoiceId, $made->draft->copied_from_invoice_id);
                    $this->draftIds[$event['copy_to_draft']] = $made->draft->id;
                    $void = $made->void;
                } else {
                    $void = $voids->voidInvoice($invoiceId, $event['date'], $event['reason'], md5($event['key']));
                }

                $this->assertTrue($void->wasRecentlyCreated, $event['key']);
                $this->entryIds[$event['key']] = $void->reversal_entry_id;
                $this->wroteApplications(InvoiceApplication::query()->where('request_key', md5($event['key']))->count(), $event['key']);

                return;

            case 'credit_note':
                $this->day($event['done_on']);
                $note = app(CreditNotes::class)->issue($this->invoiceIds[$event['invoice']], [
                    'credit_date' => $event['date'], 'reason' => $event['reason'], 'lines' => array_map($this->draftLine(...), $event['lines']),
                ], md5($event['key']));
                $this->assertTrue($note->wasRecentlyCreated, $event['key']);
                $this->entryIds[$event['key']] = (int) $note->entry_id;
                $this->wroteApplications(InvoiceApplication::query()->where('request_key', md5($event['key']))->count(), $event['key']);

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
                $this->day($event['done_on']);
                $this->standInApplications($event);

                return;

            case 'payment':
                $this->day($event['done_on']);
                $want = $this->expectedEntries[$event['key']];
                $id = $this->paymentStandIn($this->customerIds[$event['contact']], $event['date'], $event['amount'], [], $want['memo'], $event['method'], $event['reference']);
                $this->assertSame($want['source']['id'], $id, $event['key']);
                $this->paymentIds[count($this->paymentIds) + 1] = $id;
                $this->paymentByKey[$event['key']] = $id;
                $this->entryIds[$event['key']] = (int) DB::table('customer_payments')->where('id', $id)->value('entry_id');
                $this->standInApplications($event, count($this->paymentIds));

                return;

            case 'refund':
                $this->day($event['done_on']);
                $want = $this->expectedEntries[$event['key']];
                $id = $this->refundStandIn($this->customerIds[$event['contact']], $event['date'], $event['amount'], $want['memo'], $event['method'], $event['reference']);
                $this->assertSame($want['source']['id'], $id, $event['key']);

                return;

            case 'write_off':
                $this->day($event['done_on']);
                $want = $this->expectedEntries[$event['key']];
                $invoice = Invoice::query()->findOrFail($this->invoiceIds[$event['invoice']]);
                $amount = app(Settlements::class)->openBalance($invoice, $event['date']);
                $id = $this->writeOffStandIn($invoice->id, $event['date'], $amount, $event['reason'], $want['memo']);
                $this->assertSame($want['source']['id'], $id, $event['key']);
                $this->wroteApplications(1, $event['key']);

                return;

            default:
                $this->fail("An event of type {$event['type']} is not replayed.");
        }
    }

    /**
     * The stand-in applications an event writes: the rows of expected.json's
     * applications that come next, dated the event's date, until they add up
     * to what the event applies (a payment's from the payment alone; applying
     * credit from whichever credit expected.json names, oldest first).
     *
     * @param  array<string, mixed>  $event
     */
    private function standInApplications(array $event, ?int $paymentNumber = null): void
    {
        $left = array_sum(array_column($event['applications'], 'amount'));

        while ($left > 0) {
            $want = $this->expectedApplications[$this->nextApplication];
            $this->assertSame($event['date'], $want['date'], "{$event['key']}: application {$want['id']}");
            $this->assertNull($want['releases']);

            if ($paymentNumber !== null) {
                $this->assertSame("payment {$paymentNumber}", $want['from'], "{$event['key']}: application {$want['id']}");
            }

            $invoiceId = (int) Invoice::query()->where('number', $want['invoice'])->value('id');
            $id = $this->applicationStandIn($invoiceId, $want['from_type'], $this->fromId($want['from']), $want['amount'], $event['date'], md5($event['key']));
            $this->assertSame($want['id'], $id, "{$event['key']}: application {$want['id']}");
            $this->nextApplication++;
            $left -= $want['amount'];
        }

        $this->assertSame(0, $left, "{$event['key']}: the applications add up");
    }

    /** A built service wrote the next $count applications of expected.json. */
    private function wroteApplications(int $count, string $key): void
    {
        $this->assertSame(
            array_column(array_slice($this->expectedApplications, $this->nextApplication, $count), 'id'),
            InvoiceApplication::query()->orderByDesc('id')->limit($count)->pluck('id')->reverse()->values()->all(),
            "{$key}: the applications it wrote",
        );
        $this->nextApplication += $count;
    }

    /** The row an application's source names in expected.json ("payment 3", "CI-0001", "CN-0001", "write-off 1"). */
    private function fromId(string $from): int
    {
        if (preg_match('/^payment (\d+)$/', $from, $match) === 1) {
            return $this->paymentIds[(int) $match[1]];
        }

        if (preg_match('/^write-off (\d+)$/', $from, $match) === 1) {
            return (int) $match[1];
        }

        return (int) CreditNote::query()->where('number', $from)->value('id');
    }

    /** An application's source as expected.json names it. */
    private function fromLabel(string $fromType, int $fromId): string
    {
        return match ($fromType) {
            'payment' => 'payment '.array_search($fromId, $this->paymentIds, true),
            'write_off' => "write-off {$fromId}",
            default => (string) CreditNote::query()->whereKey($fromId)->value('number'),
        };
    }

    /** A voided document as expected.json names it. */
    private function documentLabel(string $documentType, int $documentId): string
    {
        return match ($documentType) {
            'invoice' => (string) Invoice::query()->whereKey($documentId)->value('number'),
            'credit_note' => (string) CreditNote::query()->whereKey($documentId)->value('number'),
            'customer_payment' => sprintf('payment %d from %s', array_search($documentId, $this->paymentIds, true), Contact::query()->whereKey(DB::table('customer_payments')->where('id', $documentId)->value('contact_id'))->value('name')),
            default => "{$documentType} {$documentId}",
        };
    }

    /**
     * A credit note in expected.json's shape.
     *
     * @param  array<string, mixed>  $want
     * @return array<string, mixed>
     */
    private function creditNoteAsExpected(array $want): array
    {
        $note = CreditNote::query()->where('kind', 'credit_note')->where('number', $want['number'])->firstOrFail();
        $codes = LedgerAccount::query()->pluck('code', 'id')->all();
        $items = array_flip($this->itemIds);

        return [
            'id' => $note->id,
            'key' => $note->request_key === md5($want['key']) ? $want['key'] : $note->request_key,
            'number' => $note->number,
            'customer' => (string) Contact::query()->whereKey($note->contact_id)->value('name'),
            'invoice' => Invoice::query()->whereKey($note->invoice_id)->value('number'),
            'date' => substr((string) $note->credit_date, 0, 10),
            'reason' => $note->reason,
            'bill_to_name' => $note->bill_to_name,
            'bill_to_address' => $note->bill_to_address,
            'bill_to_email' => $note->bill_to_email,
            'seller_name' => $note->seller_name,
            'seller_address' => $note->seller_address,
            'tax_rate_name' => $note->tax_rate_name,
            'tax_rate_millionths' => $note->tax_rate_millionths,
            'tax_exempt' => $note->tax_exempt,
            'tax_exempt_note' => $note->tax_exempt_note,
            'lines' => CreditNoteLine::query()->where('credit_note_id', $note->id)->orderBy('line_no')->get()->map(static fn (CreditNoteLine $line): array => [
                'line_no' => $line->line_no, 'item' => $line->item_id === null ? null : $items[$line->item_id], 'description' => $line->description, 'quantity' => $line->quantity,
                'unit_price' => $line->unit_price_minor, 'amount' => $line->amount_minor, 'account' => $codes[$line->account_id], 'taxable' => $line->taxable,
            ])->all(),
            'subtotal' => $note->subtotal_minor,
            'taxable' => $note->taxable_minor,
            'exempt' => $note->exempt_minor,
            'non_taxable' => $note->subtotal_minor - $note->taxable_minor - $note->exempt_minor,
            'tax' => $note->tax_minor,
            'total' => $note->total_minor,
            'entry' => LedgerEntry::query()->whereKey($note->entry_id)->value('number'),
        ];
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

            if ($attempt['action'] === 'credit_note' || ($attempt['action'] === 'void' && isset($this->invoiceIds[$attempt['document']]))) {
                $this->day($attempt['attempted_on']);
                $tables = ['credit_notes', 'credit_note_lines', 'voids', 'applications', 'ledger_entries', 'activity_history', 'invoice_drafts'];
                $footprint = static fn (): array => [array_map(static fn (string $table): int => DB::table($table)->count(), $tables), DB::table('sequences')->orderBy('key')->pluck('next_number', 'key')->all()];
                $before = $footprint();

                try {
                    if ($attempt['action'] === 'credit_note') {
                        $note = $attempt['credit_note'];
                        app(CreditNotes::class)->issue($this->invoiceIds[$note['invoice']], [
                            'credit_date' => $note['date'], 'reason' => $note['reason'], 'lines' => array_map($this->draftLine(...), $note['lines']),
                        ], md5($attempt['key']));
                    } else {
                        app(DocumentVoids::class)->voidInvoice($this->invoiceIds[$attempt['document']], $attempt['date'], $attempt['reason'], md5($attempt['key']));
                    }

                    $this->fail("{$attempt['key']} is refused.");
                } catch (Refused $refused) {
                    $this->assertSame($attempt['refused_because'], $refused->reasons(), $attempt['key']);
                }

                $this->assertSame($before, $footprint(), "{$attempt['key']}: nothing written, no number taken");
                $this->madeAttempts[] = $attempt['key'];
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
