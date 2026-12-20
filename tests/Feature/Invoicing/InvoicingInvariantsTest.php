<?php

namespace Tests\Feature\Invoicing;

use Anvil\Platform\Branding;
use App\Invoicing\DocumentStore;
use App\Invoicing\DocumentVoids;
use App\Invoicing\InvoicePdfs;
use App\Invoicing\SalesTaxSummary;
use App\Ledger\Dates;
use App\Ledger\Reasons;
use App\Ledger\Refused;
use App\Ledger\Reports\BalanceSheet;
use App\Models\CreditNote;
use App\Models\Invoice;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\ChecksInvoicingInvariants;
use Tests\Support\ReplaysLarkspurInvoicing;
use Tests\TestCase;

/**
 * The invoicing plan's invariants on its fixture (order step 13):
 *
 *  - every invariant of ChecksInvoicingInvariants holds after every event
 *    and close of the replayed fixture, the ledger's own and the documents
 *    check after the last, and the accounting equation on every day from
 *    January 1 to April 30, 2027;
 *  - voiding restores every balance: each document of the fixture that can
 *    be voided is voided in a copy of the replayed books (what depends on it
 *    undone first, in the order the rules require), and every account's
 *    balance and every customer's receivables, open invoices and credit
 *    then equal the books without it; for one document of each kind the
 *    books without it are replayed for real and compared;
 *  - a voided credit note puts its tax back in the sales tax summary once;
 *  - nothing a person reads (an invoice's page, its download and print, the
 *    customer's page, a statement, a receipt, the lists) makes a stored
 *    invoice or credit note again, and neither does a void.
 */
class InvoicingInvariantsTest extends TestCase
{
    use ChecksInvoicingInvariants;
    use ReplaysLarkspurInvoicing;
    use RunsOnEngines;

    /** The day the copies are voided on: after every event of the fixture, in open books. */
    private const VOID_DATE = '2027-05-03';

    /** One document of each kind whose books without it the fixture can replay: nothing later names it or draws on it. */
    private const REPLAYED_WITHOUT = [
        'inv-1054' => ['invoice', 'invoice'],
        'cn-okafor' => ['credit_note', 'credit_note'],
        'pay-pinecrest-apr' => ['customer_payment', 'payment'],
        'refund-westbrook' => ['customer_refund', 'refund'],
        'write-off-inv-1053' => ['write_off', 'write_off'],
    ];

    public function test_every_invariant_holds_after_every_event_of_the_fixture(): void
    {
        $checked = 0;

        $this->replayLarkspurInvoicing(function (string $key) use (&$checked): void {
            $this->assertTheInvoicingInvariantsHold("after {$key}", null);
            $checked++;
        });

        $this->assertSame(count(self::invoicingFixture()['events']), $checked);
        $this->assertTheInvoicingInvariantsHold('after the whole fixture', ['2027-02-28', '2027-03-31', '2027-04-30']);

        foreach (['anvil:ledger:check', 'anvil:documents:check'] as $command) {
            [$exit, $output] = $this->artisanRun($command);
            $this->assertSame(0, $exit, "{$command}: {$output}");
        }

        // The accounting equation on every day of the invoicing year to April 30, 2027, as the balance sheet shows it.
        $sheet = app(BalanceSheet::class);

        for ($day = '2027-01-01'; $day <= '2027-04-30'; $day = Dates::addDays($day, 1)) {
            $this->assertTrue($sheet->on($day)->balances(), "invariant accounting-equation: assets equal liabilities and equity on {$day}");
        }
    }

    public function test_voiding_any_document_restores_every_balance(): void
    {
        $this->replayLarkspurInvoicing();
        $this->travelTo(self::VOID_DATE.' 12:00:00');
        $books = $this->invoicingBooks();
        $documents = [];

        foreach (['invoice' => 'invoices', 'credit_note' => 'credit_notes', 'customer_payment' => 'payments', 'customer_refund' => 'refunds', 'write_off' => 'write_offs'] as $type => $table) {
            foreach ($books[$table] as $id => $document) {
                if (($document['kind'] ?? null) !== 'carried_in' && ! isset($books['voids'][$type][$id])) {
                    $documents[] = [$type, $id];
                }
            }
        }

        $this->assertCount(22, $documents, 'every issued document, payment, refund and write-off of the fixture not void already');
        $literal = [];

        foreach ($documents as [$type, $id]) {
            DB::beginTransaction();

            try {
                $voided = $this->voidWithWhatDependsOnIt($type, $id);
                $after = $this->invoicingBooks();
                $this->assertTheBooksAreTheBooksWithout($books, $after, $voided, "voiding {$type} {$id}");

                foreach (self::REPLAYED_WITHOUT as $key => [$voidType]) {
                    if ($voidType === $type && $id === $this->documentIdOf($key)) {
                        $literal[$key] = [$this->balancesOn($after, self::VOID_DATE), $this->receivablesByCustomerOn($after, self::VOID_DATE), $voided];
                    }
                }
            } finally {
                DB::rollBack();
            }
        }

        $this->assertSame(array_keys(self::REPLAYED_WITHOUT), array_keys(array_intersect_key(self::REPLAYED_WITHOUT, $literal)), 'each document replayed without was voided');

        // The books without the document, replayed for real: the same balances and receivables on the void's date.
        foreach ($literal as $key => [$balances, $receivables, $voided]) {
            $this->assertSame([[self::REPLAYED_WITHOUT[$key][0], $this->documentIdOf($key)]], $voided, "{$key} is voided alone: nothing depends on it");
            $this->migrateFreshOnTheSelectedEngine();
            $this->replayedInvoices = $this->replayedPayments = $this->itemIds = $this->customerIds = $this->carriedInIds = $this->carriedInCreditIds = [];
            $this->replayLarkspurInvoicing(null, [$key]);
            $without = $this->invoicingBooks();
            $this->assertSame($balances, $this->balancesOn($without, self::VOID_DATE), "every account's balance after voiding {$key} is the balance of the books without it");
            $this->assertSame($receivables, $this->receivablesByCustomerOn($without, self::VOID_DATE), "every customer's receivables after voiding {$key} are those of the books without it");
        }
    }

    public function test_a_voided_credit_note_puts_its_tax_back_in_the_sales_tax_summary_once(): void
    {
        $this->replayLarkspurInvoicing();
        $note = CreditNote::query()->where('kind', CreditNote::KIND_CREDIT_NOTE)->orderBy('id')->firstOrFail();
        $this->assertGreaterThan(0, (int) $note->tax_minor);
        $this->travelTo(self::VOID_DATE.' 12:00:00');
        $march = app(SalesTaxSummary::class)->between('2027-03-01', '2027-03-31');

        app(DocumentVoids::class)->voidCreditNote($note, self::VOID_DATE, 'Returned part was not returned after all', md5('void the credit note'));

        // Its own month is as it was; the void's month carries the credit note's figures back, once.
        $this->assertSame($march['net'], app(SalesTaxSummary::class)->between('2027-03-01', '2027-03-31')['net']);
        $may = app(SalesTaxSummary::class)->between('2027-05-01', '2027-05-31');
        $this->assertSame(['taxable' => (int) $note->taxable_minor, 'exempt' => (int) $note->exempt_minor, 'non_taxable' => (int) $note->subtotal_minor - (int) $note->taxable_minor - (int) $note->exempt_minor, 'tax' => (int) $note->tax_minor], $may['net']);
        $this->assertSame([(int) $note->tax_minor, true], [$may['account_moved_by_documents'], $may['agrees']]);
        $this->assertTheInvoicingInvariantsHold('after the credit note is voided', null);
    }

    public function test_nothing_a_person_reads_and_no_void_makes_a_stored_document_again(): void
    {
        $pdfs = new class(app(Branding::class)) extends InvoicePdfs
        {
            public int $stored = 0;

            public function issued(Invoice $invoice, iterable $lines): string
            {
                $this->stored++;

                return parent::issued($invoice, $lines);
            }

            public function creditNote(CreditNote $creditNote, iterable $lines, Invoice $invoice, int $appliedMinor): string
            {
                $this->stored++;

                return parent::creditNote($creditNote, $lines, $invoice, $appliedMinor);
            }

            protected function render(string $html, string $css, CarbonInterface $at): string
            {
                $this->renders++;

                return "%PDF-1.4\n% A stand-in for a test: ".hash('sha256', $html.$css)."\n1 0 obj << /Type /Page >> endobj\n%%EOF\n";
            }
        };
        $this->app->instance(InvoicePdfs::class, $pdfs);
        $this->replayLarkspurInvoicing();

        $made = $pdfs->stored;
        $this->assertSame(Invoice::query()->where('kind', Invoice::KIND_INVOICE)->count() + CreditNote::query()->where('kind', CreditNote::KIND_CREDIT_NOTE)->count(), $made, 'each issued document was made once, at issue');
        $files = $this->storedFiles();
        $this->travelTo(self::VOID_DATE.' 12:00:00');

        $invoice = Invoice::query()->where('kind', Invoice::KIND_INVOICE)->orderBy('id')->firstOrFail();
        $note = CreditNote::query()->where('kind', CreditNote::KIND_CREDIT_NOTE)->orderBy('id')->firstOrFail();
        $payment = (int) DB::table('customer_payments')->orderBy('id')->value('id');
        $reads = [
            route('sales.invoice', ['invoice' => $invoice->id]),
            route('sales.invoice.pdf', ['invoice' => $invoice->id]),
            route('sales.invoice.pdf', ['invoice' => $invoice->id, 'download' => 1]),
            route('sales.credit-note', ['creditNote' => $note->id]),
            route('sales.credit-note.pdf', ['creditNote' => $note->id]),
            route('sales.credit-note.pdf', ['creditNote' => $note->id, 'download' => 1]),
            route('sales.customer', ['contact' => $invoice->contact_id]),
            route('sales.statement', ['contact' => $invoice->contact_id]),
            route('sales.statement.pdf', ['contact' => $invoice->contact_id]),
            route('sales.payment', ['payment' => $payment]),
            route('sales.payment.receipt', ['payment' => $payment]),
            route('sales'),
            route('sales.receivables'),
            route('sales.tax'),
            route('sales.invoice.void', ['invoice' => $invoice->id]),
        ];

        foreach ($reads as $url) {
            $response = $this->get($url);
            $this->assertLessThan(500, $response->getStatusCode(), $url);
        }

        // Download and print serve the stored bytes as they are.
        $this->assertSame(file_get_contents(DocumentStore::store()->path((string) $invoice->pdf_sha256)), $this->get(route('sales.invoice.pdf', ['invoice' => $invoice->id, 'download' => 1]))->assertOk()->getContent());
        $this->assertSame(file_get_contents(DocumentStore::store()->path((string) $note->pdf_sha256)), $this->get(route('sales.credit-note.pdf', ['creditNote' => $note->id]))->assertOk()->getContent());

        // A void of each kind, and a void and copy.
        $voidable = Invoice::query()->where('kind', Invoice::KIND_INVOICE)->orderByDesc('id')->get()->first(fn (Invoice $candidate): bool => app(DocumentVoids::class)->refusals('invoice', $candidate->id, self::VOID_DATE) === []);
        $this->assertNotNull($voidable);
        app(DocumentVoids::class)->voidAndCopy($voidable, self::VOID_DATE, 'Entered twice', md5('void and copy'));
        app(DocumentVoids::class)->voidCreditNote($note, self::VOID_DATE, 'Not returned', md5('void the credit note'));
        app(DocumentVoids::class)->voidPayment((int) DB::table('customer_payments')->orderByDesc('id')->value('id'), self::VOID_DATE, 'Bounced', md5('void a payment'));

        $this->assertSame($made, $pdfs->stored, 'nothing read and no void made a stored invoice or credit note again');
        $this->assertSame($files, $this->storedFiles(), 'and the documents store holds the same files, unchanged');
    }

    // ---- Voiding, with what depends on it -------------------------------------------------------------------

    /**
     * Void a document on VOID_DATE, undoing first what the rules say must go
     * first: a credit note that names the invoice, a write-off that stands,
     * a refund that drew the credit. Returns every document voided, in order.
     *
     * @return list<array{0: string, 1: int}>
     */
    private function voidWithWhatDependsOnIt(string $type, int $id, int $depth = 0): array
    {
        $this->assertLessThan(5, $depth, "the documents that depend on {$type} {$id} come to an end");
        $voids = app(DocumentVoids::class);
        $method = ['invoice' => 'voidInvoice', 'credit_note' => 'voidCreditNote', 'customer_payment' => 'voidPayment', 'customer_refund' => 'voidRefund', 'write_off' => 'voidWriteOff'][$type];
        $done = [];

        for ($attempt = 0; $attempt < 4; $attempt++) {
            try {
                $voids->{$method}($id, self::VOID_DATE, 'Voided for the invariant test', md5("void {$type} {$id}"));

                return [...$done, [$type, $id]];
            } catch (Refused $refused) {
                $reasons = $refused->reasons();
                $this->assertSame([], array_diff($reasons, [Reasons::CREDIT_NOTE_NAMES_INVOICE, Reasons::WRITE_OFF_STANDS, Reasons::CREDIT_BELOW_ZERO]), "voiding {$type} {$id} on ".self::VOID_DATE.' is refused only for what depends on it: '.implode(', ', $reasons));
                $contact = (int) match ($type) {
                    'invoice' => DB::table('invoices')->where('id', $id)->value('contact_id'),
                    'credit_note' => DB::table('credit_notes')->where('id', $id)->value('contact_id'),
                    default => DB::table('customer_payments')->where('id', $id)->value('contact_id'),
                };
                $invoices = match ($type) {
                    'invoice' => [$id],
                    'credit_note' => [(int) DB::table('credit_notes')->where('id', $id)->value('invoice_id')],
                    default => DB::table('applications')->where('from_type', 'payment')->where('from_id', $id)->orderBy('invoice_id')->distinct()->pluck('invoice_id')->map(static fn ($v): int => (int) $v)->all(),
                };

                if (in_array(Reasons::CREDIT_NOTE_NAMES_INVOICE, $reasons, true)) {
                    foreach (DB::table('credit_notes')->where('invoice_id', $id)->orderBy('id')->pluck('id') as $noteId) {
                        if (! $this->isVoid('credit_note', (int) $noteId)) {
                            array_push($done, ...$this->voidWithWhatDependsOnIt('credit_note', (int) $noteId, $depth + 1));
                        }
                    }
                }

                if (in_array(Reasons::WRITE_OFF_STANDS, $reasons, true)) {
                    foreach (DB::table('write_offs')->whereIn('invoice_id', $invoices ?: [0])->orderBy('id')->pluck('id') as $writeOffId) {
                        if (! $this->isVoid('write_off', (int) $writeOffId)) {
                            array_push($done, ...$this->voidWithWhatDependsOnIt('write_off', (int) $writeOffId, $depth + 1));
                        }
                    }
                }

                if (in_array(Reasons::CREDIT_BELOW_ZERO, $reasons, true)) {
                    foreach (DB::table('customer_refunds')->where('contact_id', $contact)->orderBy('id')->pluck('id') as $refundId) {
                        if (! $this->isVoid('customer_refund', (int) $refundId)) {
                            array_push($done, ...$this->voidWithWhatDependsOnIt('customer_refund', (int) $refundId, $depth + 1));
                        }
                    }
                }
            }
        }

        $this->fail("{$type} {$id} could not be voided even with what depends on it undone");
    }

    private function isVoid(string $type, int $id): bool
    {
        return DB::table('voids')->where('document_type', $type)->where('document_id', $id)->exists();
    }

    /**
     * After the voids: every balance is the books' without the voided
     * documents' entries; every invoice's open balance is its total less
     * what is applied to it by documents not voided (nothing for a voided
     * invoice); every customer's credit and receivables are those of the
     * books without the voided documents; and the invariants hold.
     *
     * @param  list<array{0: string, 1: int}>  $voided
     */
    private function assertTheBooksAreTheBooksWithout(array $before, array $after, array $voided, string $what): void
    {
        $tables = ['invoice' => 'invoices', 'credit_note' => 'credit_notes', 'customer_payment' => 'payments', 'customer_refund' => 'refunds', 'write_off' => 'write_offs'];
        $froms = ['credit_note' => 'credit_note', 'customer_payment' => 'payment', 'write_off' => 'write_off'];
        $entries = [];
        $without = $before;

        foreach ($voided as [$type, $id]) {
            $entries[] = $before[$tables[$type]][$id]['entry'];
            $without['voids'][$type][$id] = ['date' => '0000-00-00', 'reversal' => 0, 'at' => ''];
        }

        // The books without them: no entry of theirs, no application to or from them.
        foreach ($entries as $entryId) {
            unset($without['lines'][$entryId]);
        }

        $gone = static function (array $application) use ($voided, $froms): bool {
            foreach ($voided as [$type, $id]) {
                if (($type === 'invoice' && $application['invoice'] === $id) || (isset($froms[$type]) && $application['from'] === [$froms[$type], $id])) {
                    return true;
                }
            }

            return false;
        };

        foreach ($without['by']['applied_to'] as $invoice => $applications) {
            $without['by']['applied_to'][$invoice] = array_filter($applications, static fn (array $application): bool => ! $gone($application));
        }

        foreach ($without['by']['applied_from'] as $from => $applications) {
            $without['by']['applied_from'][$from] = array_filter($applications, static fn (array $application): bool => ! $gone($application));
        }

        foreach ([Dates::addDays(self::VOID_DATE, -1), self::VOID_DATE, Dates::addDays(self::VOID_DATE, 60)] as $on) {
            $expected = $on < self::VOID_DATE ? $this->balancesOn($before, $on) : $this->balancesOn($without, $on);
            $this->assertSame($expected, $this->balancesOn($after, $on), "{$what}: every account's balance on {$on}");
        }

        foreach ($this->customersInTheBooks($before) as $contact) {
            $mine = $this->customerFiguresOn($after, $contact, self::VOID_DATE);
            $theirs = ['open' => 0, 'credit' => $this->creditWorkedHere($without, $contact, self::VOID_DATE)];

            foreach (array_keys($before['by']['invoices'][$contact] ?? []) as $invoiceId) {
                $open = $this->openWorkedHere($without, $invoiceId, self::VOID_DATE);
                $theirs['open'] += $open;
                $this->assertSame($open, $this->openWorkedHere($after, $invoiceId, self::VOID_DATE), "{$what}: invoice {$before['invoices'][$invoiceId]['number']}'s open balance is what it was without the voided documents");
            }

            $this->assertSame([$theirs['open'], $theirs['credit'], $theirs['open'] - $theirs['credit']], [$mine['open'], $mine['credit'], $mine['ledger']], "{$what}: contact {$contact}'s open invoices, credit and receivables are the books' without the voided documents");
        }

        $this->assertEveryDocumentPostsExactlyWhatItSays($after, $what);
        $this->assertReceivablesByCustomerAreOpenInvoicesLessCredit($after, $what);
        $this->assertAppliedAmountsStayInBounds($after, $what);
    }

    /** @return array<string, int> every account's balance on a date, by code, from the lines */
    private function balancesOn(array $books, string $date): array
    {
        $balances = [];

        foreach ($books['lines'] as $lines) {
            foreach ($lines as [$account, $amount, , $lineDate]) {
                if ($lineDate <= $date) {
                    $code = $books['accounts'][$account]['code'];
                    $balances[$code] = ($balances[$code] ?? 0) + $amount;
                }
            }
        }

        ksort($balances);

        return array_filter($balances, static fn (int $balance): bool => $balance !== 0);
    }

    /** @return array<int, int> receivables by customer on a date, from the lines */
    private function receivablesByCustomerOn(array $books, string $date): array
    {
        $byCustomer = [];

        foreach ($books['by']['receivables'] as $contact => $lines) {
            foreach ($lines as [$lineDate, $amount]) {
                $byCustomer[$contact] = ($byCustomer[$contact] ?? 0) + ($lineDate <= $date ? $amount : 0);
            }
        }

        ksort($byCustomer);

        return array_filter($byCustomer, static fn (int $amount): bool => $amount !== 0);
    }

    private function documentIdOf(string $eventKey): int
    {
        return match (true) {
            isset($this->replayedInvoices[$eventKey]) => $this->replayedInvoices[$eventKey],
            isset($this->replayedPayments[$eventKey]) => $this->replayedPayments[$eventKey],
            default => (int) DB::table(match (self::REPLAYED_WITHOUT[$eventKey][0]) {
                'credit_note' => 'credit_notes',
                'customer_refund' => 'customer_refunds',
                'write_off' => 'write_offs',
            })->where('request_key', md5($eventKey))->value('id'),
        };
    }

    /** @return array<string, string> every stored file and its SHA-256 */
    private function storedFiles(): array
    {
        $files = [];

        foreach (DocumentStore::store()->hashes() as $hash) {
            $files[$hash] = (string) hash_file('sha256', DocumentStore::store()->path($hash));
        }

        ksort($files);

        return $files;
    }
}
