<?php

namespace Tests\Feature\Invoicing;

use App\Invoicing\CarriedInCheck;
use App\Invoicing\CreditApplications;
use App\Invoicing\CreditNotes;
use App\Invoicing\CustomerPayments;
use App\Invoicing\CustomerRefunds;
use App\Invoicing\DocumentVoids;
use App\Invoicing\InvoiceDrafts;
use App\Invoicing\Invoices;
use App\Invoicing\SalesTaxRates;
use App\Invoicing\Settlements;
use App\Invoicing\WriteOffs;
use App\Journal\JournalDrafts;
use App\Ledger\Balances;
use App\Ledger\EntryInput;
use App\Ledger\LineInput;
use App\Ledger\Lock;
use App\Ledger\Posting;
use App\Ledger\Refused;
use App\Ledger\Source;
use App\Models\Contact;
use App\Models\CreditNote;
use App\Models\CreditNoteLine;
use App\Models\CustomerPayment;
use App\Models\CustomerRefund;
use App\Models\DocumentVoid;
use App\Models\Invoice;
use App\Models\InvoiceApplication;
use App\Models\InvoiceDraft;
use App\Models\InvoiceLine;
use App\Models\LedgerAccount;
use App\Models\LedgerEntry;
use App\Models\RefundDraw;
use App\Models\WriteOff;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\SetsUpLarkspurInvoicing;
use Tests\TestCase;

/**
 * The invoicing fixture (tests/Support/LarkspurInvoicing) replayed through
 * its services, in the fixture's order, and compared with expected.json.
 *
 * Through the services, with nothing written as rows: the five carried-in
 * invoices and the carried-in credit CI-0001, at setup (CarriedIn, CI-0001
 * numbered from its own sequence); every invoice (drafted, then issued on its day, the
 * 8.25% rate entered through SalesTaxRates on March 30); the void of INV-1049
 * with its copy (DocumentVoids::voidAndCopy(), draft 6, then corrected and
 * issued); the void of INV-1048 from closed books, which releases the
 * carried-in credit applied to it (DocumentVoids::voidInvoice()); CN-0001 and
 * its application to INV-1047 (CreditNotes::issue()); the twelve payments
 * and their applications (CustomerPayments::record()); the three credit
 * applications, drawn oldest first (CreditApplications::apply()); the refund
 * and what it drew from (CustomerRefunds::pay()); the void of payment 9
 * (DocumentVoids::voidPayment()); the sales tax journal entry (through
 * JournalDrafts, draft 109); the write-off of INV-1053, its entry and the
 * application that closes it (WriteOffs::record()); the two closes (through
 * Lock); and all sixteen of the fixture's attempts, each refused with the
 * fixture's reasons in its order and writing nothing, or (the forms sent
 * twice) returning the first document. The journal entry to receivables is
 * posted through the ledger with the year's attempts' source, so it takes no
 * draft's number, and refused by ReceivablesOnlyThroughDocuments.
 *
 * Compared: every issued invoice's row and lines (id, number, customer, dates,
 * terms, rate copy, exempt flag and note, the kept copies, totals, the draft
 * it came from and the invoice that draft was copied from), its void, and its
 * open balance on every date expected.json lists; every invoice's open amount
 * and, for a void one, its status at each month end; the carried-in invoices'
 * rows, their open balances on the dates expected.json gives, and the
 * carried-in credit's kept copies and what is left of it on each date; the
 * write-off's row; the check of the carried-in items against receivables by
 * customer on January 31, 2027 (CarriedInCheck); the carried-in credit
 * sequence after CI-0001; CN-0001's row, lines, totals,
 * tax, copies and entry; the payments' rows; the refund's row and what it drew
 * from; the three voids rows; the eighteen applications with their ids and
 * order; the tie case's draws; each customer's credit on the dates
 * expected.json gives and, after every event, as its open invoices less its
 * receivables; every entry's number, id, kind, date, source, memo, reversed
 * entry and lines; the receivables by customer after every event; the trial
 * balance at each month end; the counts and the numbering;
 * anvil:ledger:check and anvil:documents:check at the end.
 */
class InvoicingFixtureReplayTest extends TestCase
{
    use RunsOnEngines;
    use SetsUpLarkspurInvoicing;

    /** @var array<string, int> invoice key => invoice id */
    private array $invoiceIds = [];

    /** @var array<int, int> payment number (1, 2, ...) => customer_payments id */
    private array $paymentIds = [];

    /** @var array<string, int> payment event key => customer_payments id */
    private array $paymentByKey = [];

    /** @var array<string, int> refund event key => customer_refunds id */
    private array $refundByKey = [];

    /** @var list<array<string, mixed>> expected.json's applications, in id order */
    private array $expectedApplications = [];

    /** The index in expectedApplications of the next row to be written. */
    private int $nextApplication = 0;

    /** @var list<string> the attempts made that are refused */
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
            $this->assertCreditIsOpenLessReceivables($event['done_on'], $event['key']);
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
        // Every one of the fixture's sixteen attempts was made, each refused with its reasons (or, for a form or a
        // draft sent again, answered with the first document), writing nothing.
        $this->assertSame(array_column($fixture['not_posted'], 'key'), $this->madeAttempts);
        $this->assertCount($expected['counts']['not_posted'], $this->madeAttempts);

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
            'document_type' => $void->document_type,
            'document' => $this->documentLabel($void->document_type, $void->document_id),
            'date' => substr((string) $void->void_date, 0, 10),
            'reason' => $void->reason,
            'reversal_entry' => LedgerEntry::query()->whereKey($void->reversal_entry_id)->value('number'),
        ])->all());

        // The payments and the refund, row by row; what the refund drew from.
        $this->assertSame($expected['payments'], CustomerPayment::query()->orderBy('id')->get()->map(fn (CustomerPayment $payment): array => $this->paymentAsExpected($payment))->all());
        $this->assertSame($expected['refunds'], CustomerRefund::query()->orderBy('id')->get()->map(fn (CustomerRefund $refund): array => $this->refundAsExpected($refund))->all());

        // The tie case: the credit drawn by the rule (by date, then the one recorded first).
        foreach ($expected['tie_cases'] as $tie) {
            $this->assertSame(
                array_map(static fn (array $draw): array => array_intersect_key($draw, array_flip(['from', 'from_date', 'for', 'amount'])), $tie['by_the_rule']['drawn']),
                InvoiceApplication::query()->where('request_key', md5($tie['event']))->orderBy('id')->get()->map(fn (InvoiceApplication $row): array => [
                    'from' => $this->fromLabel($row->from_type, $row->from_id),
                    'from_date' => (string) CustomerPayment::query()->whereKey($row->from_id)->value('payment_date'),
                    'for' => (string) Invoice::query()->whereKey($row->invoice_id)->value('number'),
                    'amount' => $row->amount_minor,
                ])->all(),
                "the tie case of {$tie['event']}",
            );
        }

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

        // The carried-in invoices, entered through CarriedIn: every field expected.json gives (status is the aging's).
        $copies = ['bill_to_name', 'bill_to_address', 'bill_to_email', 'seller_name', 'seller_address', 'tax_exempt', 'tax_exempt_note'];
        foreach ($expected['invoices'] as $want) {
            if ($want['kind'] === 'carried_in') {
                $this->assertSame($want, $this->carriedInAsExpected($want), $want['number']);
            }
        }
        $this->assertSame(array_column(array_filter($expected['invoices'], static fn (array $invoice): bool => $invoice['kind'] === 'carried_in'), 'number'), Invoice::query()->where('kind', 'carried_in')->orderBy('id')->pluck('number')->all());

        // The write-off of INV-1053, through WriteOffs: its row; its entry and its application are compared with the
        // others above.
        $this->assertSame($expected['write_offs'], WriteOff::query()->orderBy('id')->get()->map(fn (WriteOff $writeOff): array => [
            'id' => $writeOff->id,
            'key' => $writeOff->request_key === md5('write-off-inv-1053') ? 'write-off-inv-1053' : $writeOff->request_key,
            'invoice' => (string) Invoice::query()->whereKey($writeOff->invoice_id)->value('number'),
            'customer' => (string) Contact::query()->whereKey(Invoice::query()->whereKey($writeOff->invoice_id)->value('contact_id'))->value('name'),
            'date' => substr((string) $writeOff->write_off_date, 0, 10),
            'amount' => $writeOff->amount_minor,
            'account' => (string) LedgerAccount::query()->whereKey($writeOff->account_id)->value('code'),
            'reason' => $writeOff->reason,
            'entry' => LedgerEntry::query()->whereKey($writeOff->entry_id)->value('number'),
        ])->all());
        $this->assertNotNull(app(Settlements::class)->standingWriteOff($this->invoiceIds['inv-1053']), 'the write-off stands on April 30');

        // The check of the carried-in items against receivables by customer on January 31, 2027, through CarriedInCheck.
        $check = app(CarriedInCheck::class);
        $this->assertSame($expected['carried_in_check']['on'], $check->on());
        $this->assertEquals($expected['carried_in_check']['by_customer'], collect($check->byCustomer())->mapWithKeys(static fn (array $row): array => [
            $row['name'] => array_intersect_key($row, array_flip(['carried_in_invoices', 'carried_in_credits', 'net', 'receivables', 'difference'])),
        ])->all());
        $this->assertSame(array_keys($expected['carried_in_check']['by_customer']), array_column($check->byCustomer(), 'name'), 'every customer, in id order');
        $this->assertTrue($check->matches());

        // CI-0001 took its number from its own sequence.
        $this->assertSame(['CI-', 2], [(string) DB::table('sequences')->where('key', 'carried_in_credit')->value('prefix'), (int) DB::table('sequences')->where('key', 'carried_in_credit')->value('next_number')], 'CI-0001 was the last');
        foreach ($expected['carried_in_credits'] as $want) {
            $row = (array) DB::table('credit_notes')->where('kind', 'carried_in')->where('number', $want['number'])->first();
            $this->assertSame(
                array_intersect_key($want, array_flip(['id', 'number', 'date', 'amount', 'reason', ...$copies])),
                ['id' => (int) $row['id'], 'number' => $row['number'], 'date' => substr((string) $row['credit_date'], 0, 10), 'amount' => (int) $row['total_minor'], 'reason' => $row['reason']] + $this->copiesOf($row),
                $want['number'],
            );
            $this->assertNull($row['entry_id']);

            $source = collect(app(Settlements::class)->creditSources((int) $row['contact_id']))->firstWhere('id', (int) $row['id']);
            foreach ($want['unapplied_from'] as $date => $left) {
                $this->assertSame($left, app(Settlements::class)->leftOn($source, (string) $date), "{$want['number']} left on {$date}");
            }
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
        $this->assertSame([$counts['credit_notes'], $counts['carried_in_credits'], $counts['voids'], $counts['applications'], $counts['payments'], $counts['refunds']], [
            CreditNote::query()->where('kind', 'credit_note')->count(), CreditNote::query()->where('kind', 'carried_in')->count(), DocumentVoid::query()->count(), InvoiceApplication::query()->count(),
            CustomerPayment::query()->count(), CustomerRefund::query()->count(),
        ]);
        $this->assertSame(3, DB::table('credit_applications')->count(), 'the three credit applications');
        $this->assertSame($counts['write_offs'], WriteOff::query()->count());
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
                $voids = app(DocumentVoids::class);

                if (isset($this->paymentByKey[$event['document']])) {
                    $void = $voids->voidPayment($this->paymentByKey[$event['document']], $event['date'], $event['reason'], md5($event['key']));
                    $this->assertTrue($void->wasRecentlyCreated, $event['key']);
                    $this->entryIds[$event['key']] = $void->reversal_entry_id;
                    $this->wroteApplications(InvoiceApplication::query()->where('request_key', md5($event['key']))->count(), $event['key']);

                    return;
                }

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
                $form = app(CreditApplications::class)->apply($this->customerIds[$event['contact']], $this->creditFields($event), md5($event['key']));
                $this->assertTrue($form->wasRecentlyCreated, $event['key']);
                $this->wroteApplications(InvoiceApplication::query()->where('request_key', md5($event['key']))->count(), $event['key']);

                return;

            case 'payment':
                $this->day($event['done_on']);
                $want = $this->expectedEntries[$event['key']];
                $payment = app(CustomerPayments::class)->record($this->paymentFields($event), md5($event['key']));
                $this->assertTrue($payment->wasRecentlyCreated, $event['key']);
                $this->assertSame($want['source']['id'], $payment->id, $event['key']);
                $this->paymentIds[count($this->paymentIds) + 1] = $payment->id;
                $this->paymentByKey[$event['key']] = $payment->id;
                $this->entryIds[$event['key']] = (int) $payment->entry_id;
                $this->wroteApplications(InvoiceApplication::query()->where('request_key', md5($event['key']))->count(), $event['key']);

                return;

            case 'refund':
                $this->day($event['done_on']);
                $want = $this->expectedEntries[$event['key']];
                $refund = app(CustomerRefunds::class)->pay($this->customerIds[$event['contact']], $this->refundFields($event), md5($event['key']));
                $this->assertTrue($refund->wasRecentlyCreated, $event['key']);
                $this->assertSame($want['source']['id'], $refund->id, $event['key']);
                $this->refundByKey[$event['key']] = $refund->id;
                $this->entryIds[$event['key']] = (int) $refund->entry_id;

                return;

            case 'write_off':
                $this->day($event['done_on']);
                $want = $this->expectedEntries[$event['key']];
                $writeOff = app(WriteOffs::class)->record($this->invoiceIds[$event['invoice']], [
                    'write_off_date' => $event['date'], 'account_id' => $this->accountId($event['account']), 'reason' => $event['reason'],
                ], md5($event['key']));
                $this->assertTrue($writeOff->wasRecentlyCreated, $event['key']);
                $this->assertSame($want['source']['id'], $writeOff->id, $event['key']);
                $this->entryIds[$event['key']] = $writeOff->entry_id;
                $this->wroteApplications(InvoiceApplication::query()->where('request_key', md5($event['key']))->count(), $event['key']);

                return;

            default:
                $this->fail("An event of type {$event['type']} is not replayed.");
        }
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

    /** An invoice the fixture names by key, issued here or carried in. */
    private function invoiceIdOf(string $key): int
    {
        return $this->invoiceIds[$key] ?? $this->carriedInIds[$key];
    }

    /**
     * A payment event or attempt as CustomerPayments::record() takes it.
     *
     * @param  array<string, mixed>  $payment
     * @return array<string, mixed>
     */
    private function paymentFields(array $payment): array
    {
        return [
            'contact_id' => $this->customerIds[$payment['contact']],
            'payment_date' => $payment['date'],
            'amount_minor' => $payment['amount'],
            'method' => $payment['method'],
            'reference' => $payment['reference'],
            'account_id' => $this->accountId($payment['account']),
            'applications' => $this->applicationRows($payment['applications']),
            'keep_credit' => $payment['keep_credit'],
        ];
    }

    /**
     * @param  array<string, mixed>  $applying
     * @return array<string, mixed>
     */
    private function creditFields(array $applying): array
    {
        return ['applied_date' => $applying['date'], 'applications' => $this->applicationRows($applying['applications'])];
    }

    /**
     * @param  array<string, mixed>  $refund
     * @return array<string, mixed>
     */
    private function refundFields(array $refund): array
    {
        return ['refund_date' => $refund['date'], 'amount_minor' => $refund['amount'], 'account_id' => $this->accountId($refund['account']), 'method' => $refund['method'], 'reference' => $refund['reference']];
    }

    /**
     * @param  list<array{invoice: string, amount: int}>  $applications
     * @return list<array{invoice_id: int, amount_minor: int}>
     */
    private function applicationRows(array $applications): array
    {
        return array_map(fn (array $row): array => ['invoice_id' => $this->invoiceIdOf($row['invoice']), 'amount_minor' => $row['amount']], $applications);
    }

    /**
     * Each customer's credit on a date is what its open invoices come to less
     * what it owes on receivables (V9), customer by customer.
     */
    private function assertCreditIsOpenLessReceivables(string $date, string $key): void
    {
        $settlements = app(Settlements::class);
        $receivables = $this->receivablesByCustomer();

        foreach ($this->customerIds as $id) {
            $name = (string) Contact::query()->whereKey($id)->value('name');
            $open = 0;

            foreach (Invoice::query()->where('contact_id', $id)->where('issue_date', '<=', $date)->get() as $invoice) {
                $open += $settlements->openBalance($invoice, $date);
            }

            $this->assertSame($open - ($receivables[$name] ?? 0), $settlements->creditOn($id, $date), "{$name}'s credit after {$key}");
        }
    }

    /**
     * A payment in expected.json's shape.
     *
     * @return array<string, mixed>
     */
    private function paymentAsExpected(CustomerPayment $payment): array
    {
        $keys = array_flip($this->paymentByKey);
        $void = app(Settlements::class)->voidOf('customer_payment', $payment->id);
        $applied = (int) InvoiceApplication::query()->where('from_type', 'payment')->where('from_id', $payment->id)->where('request_key', $payment->request_key)->sum('amount_minor');

        return [
            'id' => $payment->id,
            'key' => $payment->request_key === md5($keys[$payment->id]) ? $keys[$payment->id] : $payment->request_key,
            'customer' => (string) Contact::query()->whereKey($payment->contact_id)->value('name'),
            'date' => substr((string) $payment->payment_date, 0, 10),
            'amount' => $payment->amount_minor,
            'method' => $payment->method,
            'reference' => $payment->reference,
            'account' => (string) LedgerAccount::query()->whereKey($payment->account_id)->value('code'),
            'kept_as_credit' => $applied < $payment->amount_minor,
            'entry' => LedgerEntry::query()->whereKey($payment->entry_id)->value('number'),
            'void' => $void === null ? null : [
                'date' => substr((string) $void->void_date, 0, 10),
                'entry' => LedgerEntry::query()->whereKey($void->reversal_entry_id)->value('number'),
                'reason' => $void->reason,
            ],
        ];
    }

    /**
     * A refund in expected.json's shape, with what it drew from.
     *
     * @return array<string, mixed>
     */
    private function refundAsExpected(CustomerRefund $refund): array
    {
        $keys = array_flip($this->refundByKey);

        return [
            'id' => $refund->id,
            'key' => $refund->request_key === md5($keys[$refund->id]) ? $keys[$refund->id] : $refund->request_key,
            'customer' => (string) Contact::query()->whereKey($refund->contact_id)->value('name'),
            'date' => substr((string) $refund->refund_date, 0, 10),
            'amount' => $refund->amount_minor,
            'method' => $refund->method,
            'reference' => $refund->reference,
            'account' => (string) LedgerAccount::query()->whereKey($refund->account_id)->value('code'),
            'entry' => LedgerEntry::query()->whereKey($refund->entry_id)->value('number'),
            'drawn_from' => RefundDraw::query()->where('refund_id', $refund->id)->orderBy('id')->get()
                ->map(fn (RefundDraw $draw): array => ['from' => $this->fromLabel($draw->from_type, $draw->from_id), 'amount' => $draw->amount_minor])->all(),
        ];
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
                $this->madeAttempts[] = $attempt['key'];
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
                $this->madeAttempts[] = $attempt['key'];

                if ($attempt['key'] === 'zero-total') {
                    app(InvoiceDrafts::class)->discard($draft);
                }
            }

            if ($attempt['action'] === 'repeat_payment') {
                $this->day($attempt['attempted_on']);
                $before = $this->footprint();
                $event = collect(self::invoicingFixture()['events'])->firstWhere('key', $attempt['request_key']);
                $again = app(CustomerPayments::class)->record($this->paymentFields($event), md5($attempt['request_key']));
                $this->assertSame([false, $this->paymentByKey[$attempt['request_key']]], [$again->wasRecentlyCreated, $again->id], $attempt['key']);
                $this->assertSame($before, $this->footprint(), "{$attempt['key']}: nothing new recorded");
                $this->madeAttempts[] = $attempt['key'];
            }

            if ($attempt['action'] === 'journal') {
                // A journal entry to receivables, posted through the ledger as the year's attempts are (source
                // "fixture_attempt"), so it takes no journal draft's number: draft 109 is the sales tax entry's.
                $this->day($attempt['attempted_on']);
                $before = $this->footprint();
                $journal = $attempt['journal'];

                try {
                    app(Posting::class)->post(new EntryInput(new Source('fixture_attempt', 1, 'posted'), $journal['date'], $journal['memo'], 'journal', array_map(
                        fn (array $line): LineInput => new LineInput($line['account'], $line['amount'], isset($line['contact']) ? $this->customerIds[$line['contact']] : null),
                        $journal['lines'],
                    )));
                    $this->fail("{$attempt['key']} is refused.");
                } catch (Refused $refused) {
                    $this->assertSame($attempt['refused_because'], $refused->reasons(), $attempt['key']);
                }

                $this->assertSame($before, $this->footprint(), "{$attempt['key']}: nothing written, no number taken");
                $this->madeAttempts[] = $attempt['key'];
            }

            if (in_array($attempt['action'], ['payment', 'apply_credit', 'refund'], true) || ($attempt['action'] === 'void' && isset($this->paymentByKey[$attempt['document']]))) {
                $this->day($attempt['attempted_on']);
                $before = $this->footprint();

                try {
                    match ($attempt['action']) {
                        'payment' => app(CustomerPayments::class)->record($this->paymentFields($attempt['payment']), md5($attempt['key'])),
                        'apply_credit' => app(CreditApplications::class)->apply($this->customerIds[$attempt['apply_credit']['contact']], $this->creditFields($attempt['apply_credit']), md5($attempt['key'])),
                        'refund' => app(CustomerRefunds::class)->pay($this->customerIds[$attempt['refund']['contact']], $this->refundFields($attempt['refund']), md5($attempt['key'])),
                        default => app(DocumentVoids::class)->voidPayment($this->paymentByKey[$attempt['document']], $attempt['date'], $attempt['reason'], md5($attempt['key'])),
                    };
                    $this->fail("{$attempt['key']} is refused.");
                } catch (Refused $refused) {
                    $this->assertSame($attempt['refused_because'], $refused->reasons(), $attempt['key']);
                }

                $this->assertSame($before, $this->footprint(), "{$attempt['key']}: nothing written, no number taken");
                $this->madeAttempts[] = $attempt['key'];

                if ($attempt['refused_only_on_later_dates'] ?? false) {
                    $this->assertFitsOnItsDateAlone($attempt);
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

    /**
     * What a refused attempt would leave behind: the count of every invoicing
     * and ledger table, and every sequence.
     *
     * @return array{0: list<int>, 1: array<string, mixed>}
     */
    private function footprint(): array
    {
        $tables = ['customer_payments', 'customer_refunds', 'credit_applications', 'refund_draws', 'credit_notes', 'voids', 'applications', 'ledger_entries', 'ledger_lines', 'activity_history'];

        return [array_map(static fn (string $table): int => DB::table($table)->count(), $tables), DB::table('sequences')->orderBy('key')->pluck('next_number', 'key')->all()];
    }

    /**
     * An attempt the fixture refuses only because of a later date would pass
     * on its own date: the payment fits the open balance that day, the void
     * leaves the credit at zero or more that day.
     *
     * @param  array<string, mixed>  $attempt
     */
    private function assertFitsOnItsDateAlone(array $attempt): void
    {
        $settlements = app(Settlements::class);

        if ($attempt['action'] === 'payment') {
            foreach ($attempt['payment']['applications'] as $row) {
                $invoice = Invoice::query()->findOrFail($this->invoiceIdOf($row['invoice']));
                $this->assertGreaterThanOrEqual($row['amount'], $settlements->openBalance($invoice, $attempt['payment']['date']), "{$attempt['key']}: fits on its date");
            }

            return;
        }

        $payment = CustomerPayment::query()->findOrFail($this->paymentByKey[$attempt['document']]);
        $left = $payment->amount_minor - $settlements->appliedFrom('payment', $payment->id, $attempt['date']);
        $this->assertGreaterThanOrEqual(0, $settlements->creditOn($payment->contact_id, $attempt['date']) - $left, "{$attempt['key']}: fits on its date");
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
     * A carried-in invoice in expected.json's shape: its row, and its open
     * balance from each date expected.json gives. Its status at the month
     * ends is the aging's (a later step), taken as expected.
     *
     * @param  array<string, mixed>  $want
     * @return array<string, mixed>
     */
    private function carriedInAsExpected(array $want): array
    {
        $invoice = Invoice::query()->where('kind', 'carried_in')->where('number', $want['number'])->firstOrFail();
        $void = app(Settlements::class)->voidOf('invoice', $invoice->id);

        $got = [
            'id' => $invoice->id,
            'key' => (string) array_search($invoice->id, $this->carriedInIds, true),
            'kind' => $invoice->kind,
            'number' => $invoice->number,
            'customer' => (string) Contact::query()->whereKey($invoice->contact_id)->value('name'),
            'issue_date' => substr((string) $invoice->issue_date, 0, 10),
            'due_date' => substr((string) $invoice->due_date, 0, 10),
            'terms_days' => $invoice->terms_days,
            'draft' => InvoiceDraft::query()->where('issued_invoice_id', $invoice->id)->value('id'),
            'copied_from' => null,
            'bill_to_name' => $invoice->bill_to_name,
            'bill_to_address' => $invoice->bill_to_address,
            'bill_to_email' => $invoice->bill_to_email,
            'seller_name' => $invoice->seller_name,
            'seller_address' => $invoice->seller_address,
            'tax_rate_name' => $invoice->tax_rate_name,
            'tax_rate_millionths' => $invoice->tax_rate_millionths,
            'tax_exempt' => $invoice->tax_exempt,
            'tax_exempt_note' => $invoice->tax_exempt_note,
            'lines' => InvoiceLine::query()->where('invoice_id', $invoice->id)->count() === 0 ? [] : ['lines'],
            'subtotal' => $invoice->subtotal_minor,
            'taxable' => $invoice->taxable_minor,
            'exempt' => $invoice->exempt_minor,
            // Non-taxable sales are its lines not marked taxable: a carried-in invoice has none.
            'non_taxable' => (int) InvoiceLine::query()->where('invoice_id', $invoice->id)->where('taxable', false)->sum('amount_minor'),
            'tax' => $invoice->tax_minor,
            'total' => $invoice->total_minor,
            'entry' => $invoice->entry_id,
            'void' => $void?->id,
            'open_balance_from' => [],
        ];

        foreach (array_keys($want['open_balance_from']) as $date) {
            $got['open_balance_from'][$date] = app(Settlements::class)->openBalance($invoice, (string) $date);
        }

        $this->assertNull($invoice->pdf_sha256, $want['number']);
        $this->assertSame($want['customer'], $invoice->bill_to_name);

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
