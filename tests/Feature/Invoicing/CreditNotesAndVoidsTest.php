<?php

namespace Tests\Feature\Invoicing;

use Anvil\Platform\Branding;
use Anvil\Platform\Pdf\PdfException;
use App\History\Action;
use App\Invoicing\CreditNotes;
use App\Invoicing\CustomerPayments;
use App\Invoicing\CustomerRefunds;
use App\Invoicing\DocumentStore;
use App\Invoicing\DocumentVoids;
use App\Invoicing\InvoiceDrafts;
use App\Invoicing\InvoicePdfs;
use App\Invoicing\Invoices;
use App\Invoicing\Quantity;
use App\Invoicing\RequestKeys;
use App\Invoicing\SalesTaxRates;
use App\Invoicing\Settlements;
use App\Invoicing\StoredDocuments;
use App\Invoicing\WriteOffs;
use App\Ledger\Lock;
use App\Ledger\Reasons;
use App\Ledger\Refused;
use App\Models\CreditNote;
use App\Models\CreditNoteLine;
use App\Models\DocumentVoid;
use App\Models\HistoryEntry;
use App\Models\Invoice;
use App\Models\InvoiceApplication;
use App\Models\InvoiceDraft;
use App\Models\InvoiceLine;
use App\Models\LedgerEntry;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\ReadsPdfText;
use Tests\Support\SetsUpLarkspurInvoicing;
use Tests\TestCase;

/**
 * Voids, "Void and copy to a new draft" and credit notes (the invoicing
 * plan's order step 8; sections C, D, G, H and I), through
 * App\Invoicing\DocumentVoids and App\Invoicing\CreditNotes, on the invoicing
 * fixture's start. The write-offs, payments and refunds these need are made
 * through WriteOffs, CustomerPayments and CustomerRefunds (tested in
 * WriteOffsAndCarriedInTest and CustomerSettlementsTest); one application is
 * written as a row, because no service makes it (a customer's credit applied
 * to another customer's invoice).
 */
class CreditNotesAndVoidsTest extends TestCase
{
    use ReadsPdfText;
    use RunsOnEngines;
    use SetsUpLarkspurInvoicing;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpLarkspurInvoicing(withCarriedIn: true);
    }

    private function day(string $date): void
    {
        $this->travelTo("{$date} 12:00:00");
    }

    private function key(string $name): string
    {
        return md5($name);
    }

    /**
     * A payment into 1010 through CustomerPayments, applied as given, by check.
     *
     * @param  list<array{0: int, 1: int}>  $applications  [invoice id, amount]
     * @return int the payment's id
     */
    private function payment(string $customer, string $date, int $amount, array $applications): int
    {
        return app(CustomerPayments::class)->record([
            'contact_id' => $this->customerIds[$customer], 'payment_date' => $date, 'amount_minor' => $amount, 'method' => 'check', 'reference' => null,
            'account_id' => (int) DB::table('ledger_accounts')->where('code', '1010')->value('id'),
            'applications' => array_map(static fn (array $row): array => ['invoice_id' => $row[0], 'amount_minor' => $row[1]], $applications),
            'keep_credit' => false,
        ], $this->key("payment {$customer} {$date} {$amount}"))->id;
    }

    /** A refund out of 1010 through CustomerRefunds, by check. @return int the refund's id */
    private function refund(string $customer, string $date, int $amount): int
    {
        return app(CustomerRefunds::class)->pay($this->customerIds[$customer], [
            'refund_date' => $date, 'amount_minor' => $amount, 'account_id' => (int) DB::table('ledger_accounts')->where('code', '1010')->value('id'), 'method' => 'check',
        ], $this->key("refund {$customer} {$date} {$amount}"))->id;
    }

    /**
     * One application row written straight into its table: a customer's credit applied to another customer's
     * invoice, which no service makes, so a void's release is seen to follow the row whatever made it.
     */
    private function applicationRow(int $invoiceId, string $fromType, int $fromId, int $amount, string $date): void
    {
        DB::table('applications')->insert([
            'invoice_id' => $invoiceId, 'from_type' => $fromType, 'from_id' => $fromId, 'amount_minor' => $amount, 'applied_date' => $date,
            'reason' => null, 'releases_application_id' => null, 'request_key' => null, 'recorded_at' => $date.' 12:00:00', 'recorded_by' => 1,
        ]);
    }

    /** INV-1047's shape for Tamsin Okafor: 2.25 hours of repair (195.01) and a damper part (23.80, taxable); tax 1.90, total 220.71. */
    private function okaforInvoice(string $date = '2027-02-12'): Invoice
    {
        $this->day($date);

        return app(Invoices::class)->issue(app(InvoiceDrafts::class)->create([
            'contact_id' => $this->customerIds['okafor'],
            'lines' => [
                ['item_id' => $this->itemIds['repair-labor'], 'description' => 'Repair labor, sticking keys', 'quantity' => '2.25'],
                ['item_id' => $this->itemIds['parts'], 'description' => 'Damper part', 'quantity' => '1', 'unit_price_minor' => 2380],
            ],
        ]));
    }

    /** @param list<array<string, mixed>> $lines */
    private function creditNote(Invoice $invoice, string $date, array $lines, string $key, string $reason = 'Damper part returned unused.'): CreditNote
    {
        $this->day($date);

        return app(CreditNotes::class)->issue($invoice, ['credit_date' => $date, 'reason' => $reason, 'lines' => $lines], $this->key($key));
    }

    /** @return list<array<string, mixed>> the damper part, returned */
    private function damper(): array
    {
        return [['item_id' => $this->itemIds['parts'], 'description' => 'Damper part, returned', 'quantity' => '1', 'unit_price_minor' => 2380]];
    }

    /** @return list<array<string, mixed>> a line of repair labor at a price */
    private function labor(string $quantity, ?int $price = null): array
    {
        return [['item_id' => $this->itemIds['repair-labor'], 'description' => 'Repair labor', 'quantity' => $quantity, 'unit_price_minor' => $price ?? 8667]];
    }

    /** @return array<string, mixed> every count and number a void or a credit note could change, and the stored files */
    private function footprint(): array
    {
        $tables = ['invoices', 'invoice_drafts', 'credit_notes', 'credit_note_lines', 'applications', 'voids', 'ledger_entries', 'ledger_lines', 'activity_history'];
        $print = array_combine($tables, array_map(static fn (string $table): int => DB::table($table)->count(), $tables));
        $print['sequences'] = DB::table('sequences')->orderBy('key')->pluck('next_number', 'key')->map(static fn (mixed $next): int => (int) $next)->all();
        $print['files'] = DocumentStore::store()->hashes();

        return $print;
    }

    /** @return list<string> the reasons, after checking the refusal wrote nothing */
    private function refusedBy(Closure $attempt, ?string &$message = null): array
    {
        $before = $this->footprint();

        try {
            $attempt();
        } catch (Refused $refused) {
            $this->assertSame($before, $this->footprint(), 'a refusal writes nothing and takes no number');
            $message = $refused->getMessage();

            return $refused->reasons();
        }

        $this->fail('It was not refused.');
    }

    /** @return list<array{0: string, 1: int, 2: string|null}> an entry's lines: account code, amount, contact name */
    private function linesOf(int $entryId): array
    {
        return DB::table('ledger_lines')
            ->join('ledger_accounts', 'ledger_accounts.id', '=', 'ledger_lines.account_id')
            ->leftJoin('contacts', 'contacts.id', '=', 'ledger_lines.contact_id')
            ->where('entry_id', $entryId)->orderBy('line_no')
            ->get(['code', 'amount_minor', 'contacts.name as contact'])
            ->map(static fn (object $line): array => [(string) $line->code, (int) $line->amount_minor, $line->contact === null ? null : (string) $line->contact])->all();
    }

    private function receivablesOf(string $customer): int
    {
        return (int) DB::table('ledger_lines')->join('ledger_accounts', 'ledger_accounts.id', '=', 'ledger_lines.account_id')
            ->where('ledger_accounts.code', '1200')->where('contact_id', $this->customerIds[$customer])->sum('amount_minor');
    }

    // Credit notes -----------------------------------------------------------------------------------------

    public function test_a_credit_note_issues_posts_applies_and_keeps_its_pdf_once(): void
    {
        $invoice = $this->okaforInvoice();
        $before = $this->receivablesOf('okafor');
        $note = $this->creditNote($invoice, '2027-03-05', $this->damper(), 'cn-okafor');

        $this->assertTrue($note->wasRecentlyCreated);
        $this->assertSame(['CN-0001', 'credit_note', $invoice->id, '2027-03-05', 'Damper part returned unused.'], [$note->number, $note->kind, $note->invoice_id, $note->credit_date, $note->reason]);
        $this->assertSame([2380, 2380, 0, 190, 2570], [$note->subtotal_minor, $note->taxable_minor, $note->exempt_minor, $note->tax_minor, $note->total_minor], 'the whole taxable amount, so exactly the invoice\'s tax');
        $this->assertSame(['Sales tax', 80000, false, null], [$note->tax_rate_name, $note->tax_rate_millionths, $note->tax_exempt, $note->tax_exempt_note]);
        $this->assertSame([$invoice->bill_to_name, $invoice->seller_name], [$note->bill_to_name, $note->seller_name]);
        $this->assertSame(
            [[1, 'Damper part, returned', '1.0000', 2380, 2380, true]],
            CreditNoteLine::query()->where('credit_note_id', $note->id)->get()->map(static fn (CreditNoteLine $line): array => [$line->line_no, $line->description, $line->quantity, $line->unit_price_minor, $line->amount_minor, $line->taxable])->all(),
        );

        $entry = LedgerEntry::query()->findOrFail($note->entry_id);
        $this->assertSame(['J-0113', 'credit_note', '2027-03-05', 'credit_note', $note->id, 'issued', 'Credit note CN-0001 on INV-1045, Tamsin Okafor'], [
            $entry->number, $entry->kind, substr((string) $entry->entry_date, 0, 10), $entry->source_type, $entry->source_id, $entry->source_event, $entry->memo,
        ]);
        $this->assertSame([['4030', 2380, null], ['2200', 190, null], ['1200', -2570, 'Tamsin Okafor']], $this->linesOf($entry->id));
        $this->assertSame($before - 2570, $this->receivablesOf('okafor'));

        $application = InvoiceApplication::query()->sole();
        $this->assertSame([$invoice->id, 'credit_note', $note->id, 2570, '2027-03-05', null, null, $this->key('cn-okafor')], [
            $application->invoice_id, $application->from_type, $application->from_id, $application->amount_minor, $application->applied_date,
            $application->reason, $application->releases_application_id, $application->request_key,
        ]);
        $this->assertSame(19501, app(Settlements::class)->openBalance($invoice, '2027-03-05'));
        $this->assertSame(22071, app(Settlements::class)->openBalance($invoice, '2027-03-04'));
        $this->assertSame(0, app(Settlements::class)->creditOn($this->customerIds['okafor'], '2027-03-05'), 'all of it applied; nothing kept as credit');

        $history = HistoryEntry::query()->where('batch', HistoryEntry::query()->where('action', Action::CREDIT_NOTE_ISSUED)->value('batch'))->orderBy('id')->get();
        $this->assertSame([Action::ENTRY_POSTED, Action::CREDIT_NOTE_ISSUED], $history->pluck('action')->all());
        $this->assertSame(2, (int) DB::table('sequences')->where('key', 'credit_note')->value('next_number'));
        $this->assertSame($note->pdf_sha256, hash('sha256', app(StoredDocuments::class)->creditNotePdf($note)));

        // The same form sent again returns the first credit note and writes nothing.
        $footprint = $this->footprint();
        $again = $this->creditNote($invoice, '2027-03-05', $this->damper(), 'cn-okafor');
        $this->assertSame([$note->id, false], [$again->id, $again->wasRecentlyCreated]);
        $this->assertSame($footprint, $this->footprint());

        [$exit, $output] = $this->artisanRun('anvil:documents:check');
        $this->assertSame(0, $exit, $output);
        $this->assertStringStartsWith('PASS: 1 invoice and 1 credit note checked', $output, 'the carried-in credit CI-0001 is neither counted nor a fault');
    }

    public function test_the_documents_check_reads_a_credit_notes_pdf_and_totals_and_never_makes_it_again(): void
    {
        $counting = new class(app(Branding::class)) extends InvoicePdfs
        {
            protected function render(string $html, string $css, CarbonInterface $at): string
            {
                return parent::render($html, $css, $at);
            }
        };
        $this->app->instance(InvoicePdfs::class, $counting);
        $note = $this->creditNote($this->okaforInvoice(), '2027-03-05', $this->damper(), 'cn');
        $this->assertSame(2, $counting->renders, 'the invoice once and the credit note once');
        $path = DocumentStore::store()->path((string) $note->pdf_sha256);
        $bytes = (string) file_get_contents($path);

        unlink($path);
        [$exit, $output] = $this->artisanRun('anvil:documents:check');
        $this->assertSame(1, $exit);
        $this->assertStringContainsString('FAULT (pdf_missing): CN-0001', $output);
        $this->assertStringContainsString('FAIL: 1 fault in 1 invoice and 1 credit note.', $output);
        $this->assertSame(2, $counting->renders, 'never made again');
        file_put_contents($path, $bytes);

        // Written behind the services' back (on SQLite there is no guard pack), as a hand edit would.
        DB::table('credit_notes')->where('id', $note->id)->update(['total_minor' => 2571]);
        DB::table('credit_note_lines')->where('credit_note_id', $note->id)->update(['amount_minor' => 2381]);
        [$exit, $output] = $this->artisanRun('anvil:documents:check');
        $this->assertSame(1, $exit);
        $this->assertStringContainsString("FAULT (line_amount_differs): CN-0001: line 1's amount is not its quantity times its unit price.", $output);
        $this->assertStringContainsString('FAULT (totals_differ): CN-0001: its totals are not what its lines add up to.', $output);
    }

    public function test_the_credit_note_pdf_says_its_figures_and_wording_in_their_places(): void
    {
        $invoice = $this->okaforInvoice();
        $note = $this->creditNote($invoice, '2027-03-05', $this->damper(), 'cn-okafor');
        $pdf = app(StoredDocuments::class)->creditNotePdf($note);
        $text = $this->pdfWords($pdf);

        $this->assertSame(1, $this->pdfPageCount($pdf));
        $this->assertSame('Credit note CN-0001', $this->pdfTitle($pdf));
        $this->assertMatchesRegularExpression('~/Lang\s*\(en-US\)~', $pdf);
        $this->assertStringContainsString('/MediaBox [0.000 0.000 612.000 792.000]', $pdf, 'US Letter portrait');

        foreach ([
            'Larkspur Piano Service 14 Larkspur Lane Brindlewick Credit note CN-0001',
            'BILL TO Tamsin Okafor 7 Quillfeather Close Brindlewick tamsin.okafor@mail.test',
            'DETAILS Date March 5, 2027 On invoice INV-1045, February 12, 2027 Reason Damper part returned unused.',
            'DESCRIPTION QUANTITY UNIT PRICE AMOUNT',
            'Damper part, returned (taxable) 1 23.80 23.80',
            'Subtotal 23.80 Sales tax 8% on $23.80 1.90 Total credit $25.70',
            'Applied to invoice INV-1045: what is owed on it is lowered by $25.70.',
            'Larkspur Piano Service · CN-0001 Page 1 of 1',
        ] as $phrase) {
            $this->assertStringContainsString($phrase, $text);
        }

        foreach (['Amount due', 'Draft', 'Due date', 'exempt'] as $absent) {
            $this->assertStringNotContainsString($absent, $text);
        }

        // On the paper: the left margin is three quarters of an inch, the footer sits in the bottom margin clear of
        // the edge, and the figures stand right of their headings, the amounts at the right.
        $places = $this->pdfTextPlaces($pdf);
        $this->assertEqualsWithDelta(54.0, min(array_column($places, 'x')), 0.5, 'the left margin');
        $at = static function (string $text) use ($places): array {
            $found = array_values(array_filter($places, static fn (array $place): bool => $place['text'] === $text));

            return $found[0] ?? throw new \RuntimeException("\"{$text}\" is not on the page.");
        };
        $footer = $at('Page 1 of 1');
        $this->assertGreaterThan(18.0, $footer['y'], 'the footer is a quarter inch or more above the bottom edge');
        $this->assertLessThan(68.4, $footer['y'], 'the footer is inside the bottom margin');
        $this->assertGreaterThan($at('DESCRIPTION')['x'] + 200, $at('AMOUNT')['x'], 'the amount column is at the right');
        $this->assertGreaterThan($at('UNIT PRICE')['x'], $at('AMOUNT')['x']);
        $this->assertGreaterThan(612 - 54 - 60, $at('$25.70')['x'], 'the total credit ends at the right margin');
        $this->assertLessThan(612 - 54, $at('$25.70')['x']);
        $this->assertGreaterThan($at('Total credit')['y'] - 1, $at('$25.70')['y'], 'the total is on its label\'s line');
        $this->assertLessThan($at('Subtotal')['y'], $at('Total credit')['y'], 'below the subtotal');
    }

    public function test_a_credit_note_takes_the_invoices_kept_rate_and_returns_exactly_the_tax_left(): void
    {
        // An invoice at 8%, then a rate of 8.25% from April 1: a credit note in April still uses the invoice's 8%.
        $this->day('2027-03-25');
        $invoice = app(Invoices::class)->issue(app(InvoiceDrafts::class)->create([
            'contact_id' => $this->customerIds['westbrook'],
            'lines' => [['item_id' => $this->itemIds['parts'], 'description' => 'Key bushings', 'quantity' => '3', 'unit_price_minor' => 1245]],
        ]));
        $this->assertSame([3735, 299], [$invoice->taxable_minor, $invoice->tax_minor]);
        $this->day('2027-03-30');
        app(SalesTaxRates::class)->add(['name' => 'Sales tax', 'rate_millionths' => 82500, 'starts_on' => '2027-04-01']);

        $bushing = [['item_id' => $this->itemIds['parts'], 'description' => 'Key bushing, returned', 'quantity' => '1', 'unit_price_minor' => 1245]];
        $one = $this->creditNote($invoice, '2027-04-05', $bushing, 'one bushing');
        $this->assertSame([80000, 1245, 100], [$one->tax_rate_millionths, $one->taxable_minor, $one->tax_minor], '12.45 at 8% is 0.996, so 1.00 (at 8.25% it would be 1.03)');

        // The rest of the taxable amount, 24.90: its tax is exactly the tax left, 2.99 less 1.00.
        $two = $this->creditNote($invoice, '2027-04-06', [['item_id' => $this->itemIds['parts'], 'description' => 'Key bushings, returned', 'quantity' => '2', 'unit_price_minor' => 1245]], 'two bushings');
        $this->assertSame([2490, 199, 2689], [$two->taxable_minor, $two->tax_minor, $two->total_minor]);
        $this->assertSame(299, $one->tax_minor + $two->tax_minor, 'a full credit returns the exact tax');

        // Where rounding each credit note alone would give back more tax than was charged, the last one takes what is left.
        $this->day('2027-04-07');
        $small = app(Invoices::class)->issue(app(InvoiceDrafts::class)->create([
            'contact_id' => $this->customerIds['westbrook'],
            'lines' => [['item_id' => $this->itemIds['parts'], 'description' => 'Felt washers', 'quantity' => '3', 'unit_price_minor' => 19]],
        ]));
        $this->assertSame([57, 5], [$small->taxable_minor, $small->tax_minor], '0.57 at 8% is 0.0456, so 0.05');
        $washer = [['item_id' => $this->itemIds['parts'], 'description' => 'Felt washer, returned', 'quantity' => '1', 'unit_price_minor' => 19]];
        $taxes = [];

        foreach (['washer 1', 'washer 2', 'washer 3'] as $key) {
            $taxes[] = $this->creditNote($small, '2027-04-08', $washer, $key)->tax_minor;
        }

        $this->assertSame([2, 2, 1], $taxes, '0.19 at 8% is 0.0152, so 0.02, twice; the third takes the 0.01 left');

        // An exempt customer's credit note: the taxable lines are exempt sales and no tax.
        $this->day('2027-04-09');
        $hollis = app(Invoices::class)->issue(app(InvoiceDrafts::class)->create([
            'contact_id' => $this->customerIds['hollis'],
            'lines' => [['item_id' => $this->itemIds['parts'], 'description' => 'Hammer felts', 'quantity' => '4', 'unit_price_minor' => 1875]],
        ]));
        $exempt = $this->creditNote($hollis, '2027-04-09', [['item_id' => $this->itemIds['parts'], 'description' => 'Hammer felt, returned', 'quantity' => '1', 'unit_price_minor' => 1875]], 'hollis felt');
        $this->assertSame([0, 1875, 0, 1875, true, 'Exemption certificate on file, January 2027'], [
            $exempt->taxable_minor, $exempt->exempt_minor, $exempt->tax_minor, $exempt->total_minor, $exempt->tax_exempt, $exempt->tax_exempt_note,
        ]);
        $this->assertStringContainsString('Sales tax: exempt 0.00 Total credit $18.75', $this->pdfWords(app(StoredDocuments::class)->creditNotePdf($exempt)));
    }

    public function test_a_credit_note_larger_than_its_invoice_is_refused_on_its_date_and_every_later_date(): void
    {
        $invoice = $this->okaforInvoice();
        $this->day('2027-03-05');
        $reasons = $this->refusedBy(fn () => $this->creditNote($invoice, '2027-03-05', $this->labor('3'), 'over', 'Repair labor credited'), $message);
        $this->assertSame([Reasons::CREDIT_NOTE_OVER_INVOICE], $reasons);
        $this->assertStringContainsString('Its total, $260.01, is more than INV-1045\'s total, $220.71.', (string) $message);

        // A credit note of 200.00 dated March 10; then one of 25.70 dated March 5. On March 5 alone it fits; from
        // March 10 the two come to 225.70, more than 220.71, so it is refused.
        $later = $this->creditNote($invoice, '2027-03-10', $this->labor('1', 20000), 'labor 200');
        $reasons = $this->refusedBy(fn () => $this->creditNote($invoice, '2027-03-05', $this->damper(), 'damper early'), $message);
        $this->assertSame([Reasons::CREDIT_NOTE_OVER_INVOICE], $reasons);
        $this->assertStringContainsString('with the $200.00 of CN-0001', (string) $message);

        // Voided, the later one no longer counts.
        app(DocumentVoids::class)->voidCreditNote($later, '2027-03-11', 'Entered by mistake', $this->key('void labor 200'));
        $this->assertSame('CN-0002', $this->creditNote($invoice, '2027-03-11', $this->damper(), 'damper again')->number);
    }

    public function test_every_refusal_of_a_credit_note_is_named_and_writes_nothing(): void
    {
        $invoice = $this->okaforInvoice();
        $this->day('2027-03-05');
        $notes = app(CreditNotes::class);
        $issue = fn (array $fields, ?Invoice $on = null) => fn () => $notes->issue($on ?? $invoice, $fields + ['credit_date' => '2027-03-05', 'reason' => 'Returned', 'lines' => $this->damper()], $this->key('refused'));

        $this->assertSame([Reasons::CREDIT_NOTE_BEFORE_INVOICE], $this->refusedBy($issue(['credit_date' => '2027-02-11'])));
        $this->assertSame([Reasons::DATE_IN_CLOSED_BOOKS, Reasons::CREDIT_NOTE_BEFORE_INVOICE], $this->refusedBy($issue(['credit_date' => '2026-12-31'])));
        $this->assertSame([Reasons::REASON_REQUIRED], $this->refusedBy($issue(['reason' => ' '])));
        $this->assertSame([Reasons::NO_LINES], $this->refusedBy($issue(['lines' => []])));
        $this->assertSame([Reasons::ZERO_LINE, Reasons::TOTAL_NOT_ABOVE_ZERO], $this->refusedBy($issue(['lines' => $this->labor('1', 0)])));
        $this->assertSame([Reasons::ACCOUNT_NOT_INCOME], $this->refusedBy($issue(['lines' => [['description' => 'Returned', 'quantity' => '1', 'unit_price_minor' => 100, 'account_id' => $this->accountId('1010')]]])));
        $this->assertSame([Reasons::TOTAL_NOT_ABOVE_ZERO], $this->refusedBy($issue(['lines' => $this->labor('1', -100)])));
        $this->assertSame([Reasons::DATE_INVALID], $this->refusedBy($issue(['credit_date' => '2027-02-30'])));

        // A carried-in invoice takes no credit note.
        $carried = Invoice::query()->where('kind', 'carried_in')->where('number', '1043')->firstOrFail();
        $this->assertSame([Reasons::CARRIED_IN_ITEM], $this->refusedBy($issue(['lines' => $this->labor('1', 100)], $carried)));

        // Nor a void one.
        app(DocumentVoids::class)->voidInvoice($invoice, '2027-03-05', 'Wrong customer', $this->key('void'));
        $this->assertSame([Reasons::INVOICE_VOID], $this->refusedBy($issue([])));

        // Nor one with a write-off standing.
        $other = $this->okaforInvoice('2027-03-06');
        $this->assertSame($other->total_minor, app(WriteOffs::class)->record($other->id, ['write_off_date' => '2027-03-07', 'reason' => 'Written off'], md5('write-off '.$other->id))->amount_minor);
        $this->day('2027-03-08');
        $this->assertSame([Reasons::WRITE_OFF_STANDS], $this->refusedBy(fn () => $notes->issue($other, ['credit_date' => '2027-03-08', 'reason' => 'Returned', 'lines' => $this->damper()], $this->key('refused'))));
        $this->assertSame(1, (int) DB::table('sequences')->where('key', 'credit_note')->value('next_number'), 'no number was taken');
    }

    public function test_what_a_credit_note_cannot_apply_is_kept_as_credit_and_a_failed_render_writes_nothing(): void
    {
        $invoice = $this->okaforInvoice();
        $this->payment('okafor', '2027-02-20', 20000, [[$invoice->id, 20000]]);

        // A failed render refuses the issue, with nothing written and no number taken.
        $failing = new class(app(Branding::class)) extends InvoicePdfs
        {
            protected function render(string $html, string $css, CarbonInterface $at): string
            {
                throw new PdfException('The PDF could not be made.');
            }
        };
        $this->app->instance(InvoicePdfs::class, $failing);
        $this->assertSame([Reasons::PDF_FAILED], $this->refusedBy(fn () => $this->creditNote($invoice, '2027-03-05', $this->damper(), 'cn')));
        $this->app->forgetInstance(InvoicePdfs::class);
        $this->app->forgetInstance(CreditNotes::class);

        // 20.71 is open, so 20.71 is applied and 4.99 is the customer's credit.
        $note = $this->creditNote($invoice, '2027-03-05', $this->damper(), 'cn');
        $this->assertSame([2071], InvoiceApplication::query()->where('from_type', 'credit_note')->pluck('amount_minor')->all());
        $this->assertSame(0, app(Settlements::class)->openBalance($invoice, '2027-03-05'));
        $this->assertSame(499, app(Settlements::class)->creditOn($this->customerIds['okafor'], '2027-03-05'));
        $this->assertStringContainsString('Applied to invoice INV-1045: what is owed on it is lowered by $20.71. The rest, $4.99, is kept as the customer\'s credit.', $this->pdfWords(app(StoredDocuments::class)->creditNotePdf($note)));
    }

    // Voiding an invoice -----------------------------------------------------------------------------------

    public function test_voiding_an_invoice_reverses_its_entry_and_releases_what_was_applied(): void
    {
        $invoice = $this->okaforInvoice('2027-02-18');
        $credit = (int) $this->carriedInCreditIds['ci-credit-pinecrest'];
        $payment = $this->payment('okafor', '2027-02-20', 10000, [[$invoice->id, 10000]]);
        $this->applicationRow($invoice->id, 'credit_note', $credit, 5000, '2027-02-21');

        // February closes; the void is dated in March, in open books.
        $this->day('2027-03-12');
        app(Lock::class)->close('2027-02-28');
        $this->day('2027-03-16');
        $receivables = $this->receivablesOf('okafor');
        $void = app(DocumentVoids::class)->voidInvoice($invoice, '2027-03-16', 'Visit already billed; duplicate invoice.', $this->key('void'));

        $this->assertTrue($void->wasRecentlyCreated);
        $this->assertSame(['invoice', $invoice->id, '2027-03-16', 'Visit already billed; duplicate invoice.', $this->key('void')], [$void->document_type, $void->document_id, $void->void_date, $void->reason, $void->request_key]);
        $reversal = LedgerEntry::query()->findOrFail($void->reversal_entry_id);
        $this->assertSame(['reversal', '2027-03-16', 'ledger_entry', $invoice->entry_id, 'reversed', $invoice->entry_id, 'Void of INV-1045: Visit already billed; duplicate invoice.'], [
            $reversal->kind, substr((string) $reversal->entry_date, 0, 10), $reversal->source_type, $reversal->source_id, $reversal->source_event, $reversal->reverses_entry_id, $reversal->memo,
        ]);
        $this->assertSame(array_map(static fn (array $line): array => [$line[0], -$line[1], $line[2]], $this->linesOf((int) $invoice->entry_id)), $this->linesOf($reversal->id));
        $this->assertSame($receivables - 22071, $this->receivablesOf('okafor'));

        // Both applications released, dated the void's date, in id order; what paid it is the customers' credit again.
        $releases = InvoiceApplication::query()->whereNotNull('releases_application_id')->orderBy('id')->get();
        $this->assertSame([
            [$invoice->id, 'payment', $payment, -10000, '2027-03-16', 'invoice voided', $this->key('void')],
            [$invoice->id, 'credit_note', $credit, -5000, '2027-03-16', 'invoice voided', $this->key('void')],
        ], $releases->map(static fn (InvoiceApplication $row): array => [$row->invoice_id, $row->from_type, $row->from_id, $row->amount_minor, $row->applied_date, $row->reason, $row->request_key])->all());
        $this->assertSame(InvoiceApplication::query()->whereNull('releases_application_id')->orderBy('id')->pluck('id')->all(), $releases->pluck('releases_application_id')->all());
        $settlements = app(Settlements::class);
        $this->assertSame([7071, 0], [$settlements->openBalance($invoice, '2027-03-15'), $settlements->openBalance($invoice, '2027-03-16')]);
        $this->assertSame([0, 10000], [$settlements->creditOn($this->customerIds['okafor'], '2027-03-15'), $settlements->creditOn($this->customerIds['okafor'], '2027-03-16')]);
        $this->assertSame(33000 - 5000 + 5000, $settlements->creditOn($this->customerIds['pinecrest'], '2027-03-16'));

        $history = HistoryEntry::query()->where('action', Action::INVOICE_VOIDED)->sole();
        $this->assertSame(Action::SUBJECT_INVOICE, $history->subject_type);
        $this->assertSame([Action::ENTRY_REVERSED, Action::INVOICE_VOIDED], HistoryEntry::query()->where('batch', $history->batch)->orderBy('id')->pluck('action')->all());

        // The invoice keeps its number and its stored PDF.
        $this->assertSame('INV-1045', Invoice::query()->findOrFail($invoice->id)->number);
        $this->assertSame($invoice->pdf_sha256, hash('sha256', app(StoredDocuments::class)->invoicePdf($invoice)));
    }

    public function test_a_void_is_made_once(): void
    {
        $invoice = $this->okaforInvoice('2027-02-22');
        $voids = app(DocumentVoids::class);
        $this->day('2027-02-24');
        $first = $voids->voidInvoice($invoice, '2027-02-24', 'Tuning entered twice', $this->key('void'));
        $footprint = $this->footprint();

        // The same form again, and the same void asked for with a fresh key: the first void, nothing written.
        foreach ([$this->key('void'), $this->key('retried')] as $key) {
            $again = $voids->voidInvoice($invoice->id, '2027-02-24', 'Tuning entered twice', $key);
            $this->assertSame([$first->id, false], [$again->id, $again->wasRecentlyCreated]);
        }

        $this->assertSame($footprint, $this->footprint());

        // A different void of the void invoice is refused, and says which void stands.
        $reasons = $this->refusedBy(fn () => $voids->voidInvoice($invoice, '2027-02-25', 'Another reason', $this->key('another')), $message);
        $this->assertSame([Reasons::ALREADY_VOID], $reasons);
        $this->assertStringContainsString('voided already, on February 24, 2027 by J-0113', (string) $message);
        $this->assertSame(1, DocumentVoid::query()->count());
    }

    public function test_every_refusal_of_an_invoice_void_is_named_and_writes_nothing(): void
    {
        $invoice = $this->okaforInvoice();
        $voids = app(DocumentVoids::class);
        $void = fn (string $date, string $reason = 'Wrong invoice', ?Invoice $on = null) => fn () => $voids->voidInvoice($on ?? $invoice, $date, $reason, $this->key('refused'));
        $this->day('2027-03-08');

        $this->assertSame([Reasons::VOID_BEFORE_DOCUMENT_DATE], $this->refusedBy($void('2027-02-11')));
        $this->assertSame([Reasons::REASON_REQUIRED], $this->refusedBy($void('2027-03-08', '  ')));
        $this->assertSame([Reasons::DATE_IN_CLOSED_BOOKS, Reasons::VOID_BEFORE_DOCUMENT_DATE], $this->refusedBy($void('2026-12-31')));
        $this->assertSame([Reasons::DATE_INVALID], $this->refusedBy($void('next week')));

        // Something applied after the void's date would be released before it was applied.
        $this->payment('okafor', '2027-03-01', 1000, [[$invoice->id, 1000]]);
        $this->assertSame([Reasons::VOID_BEFORE_APPLICATION], $this->refusedBy($void('2027-02-20')));

        // A credit note names it: void the credit note first.
        $note = $this->creditNote($invoice, '2027-03-05', $this->damper(), 'cn');
        $this->day('2027-03-08');
        $this->assertSame([Reasons::CREDIT_NOTE_NAMES_INVOICE], $this->refusedBy($void('2027-03-08'), $message));
        $this->assertStringContainsString('Credit note CN-0001 names INV-1045. Void the credit note first, then void the invoice.', (string) $message);
        $voids->voidCreditNote($note, '2027-03-08', 'Issued on the wrong invoice', $this->key('void cn'));
        $this->assertTrue($voids->voidInvoice($invoice, '2027-03-08', 'Wrong invoice', $this->key('now'))->wasRecentlyCreated);

        // A write-off stands: undo it first.
        $other = $this->okaforInvoice('2027-03-25');
        $this->assertSame($other->total_minor, app(WriteOffs::class)->record($other->id, ['write_off_date' => '2027-04-28', 'reason' => 'Written off'], md5('write-off '.$other->id))->amount_minor);
        $this->day('2027-04-29');
        $this->assertSame([Reasons::WRITE_OFF_STANDS], $this->refusedBy($void('2027-04-29', 'Customer moved', $other), $message));
        $this->assertStringContainsString('A write-off of INV-1046 stands (April 28, 2027, J-', (string) $message);

        // A carried-in invoice has no entry to reverse.
        $carried = Invoice::query()->where('kind', 'carried_in')->where('number', '1042')->firstOrFail();
        $this->assertSame([Reasons::CARRIED_IN_ITEM], $this->refusedBy($void('2027-04-29', 'Paid elsewhere', $carried)));
    }

    public function test_void_and_copy_voids_and_makes_the_draft_in_one_step(): void
    {
        $this->day('2027-02-22');
        $invoice = app(Invoices::class)->issue(app(InvoiceDrafts::class)->create([
            'contact_id' => $this->customerIds['lindqvist'],
            'memo' => 'Private memo',
            'lines' => [
                ['item_id' => $this->itemIds['tuning'], 'quantity' => '2'],
                ['item_id' => $this->itemIds['parts'], 'description' => 'Bass string', 'quantity' => '1', 'unit_price_minor' => 4000],
            ],
        ]));
        $this->day('2027-02-24');
        $made = app(DocumentVoids::class)->voidAndCopy($invoice, '2027-02-24', 'Tuning entered twice; replaced by a corrected invoice.', $this->key('void and copy'));

        $this->assertSame($invoice->id, $made->void->document_id);
        $this->assertSame([$invoice->id, null, $invoice->contact_id, 'Private memo', $invoice->note, '2027-02-24'], [
            $made->draft->copied_from_invoice_id, $made->draft->issued_invoice_id, $made->draft->contact_id, $made->draft->memo, $made->draft->note, $made->draft->issue_date,
        ]);
        $copied = static fn (int $draftId): array => DB::table('invoice_draft_lines')->where('draft_id', $draftId)->orderBy('line_no')->get(['item_id', 'description', 'quantity', 'unit_price_minor', 'account_id', 'taxable'])
            ->map(static fn (object $line): array => [(int) $line->item_id ?: null, $line->description, Quantity::normalise((string) $line->quantity), (int) $line->unit_price_minor, (int) $line->account_id, (bool) $line->taxable])->all();
        $this->assertSame(
            InvoiceLine::query()->where('invoice_id', $invoice->id)->orderBy('line_no')->get()->map(static fn (InvoiceLine $line): array => [$line->item_id, $line->description, $line->quantity, $line->unit_price_minor, $line->account_id, $line->taxable])->all(),
            $copied($made->draft->id),
        );

        // The same form again: the same void and the same draft.
        $footprint = $this->footprint();
        $again = app(DocumentVoids::class)->voidAndCopy($invoice, '2027-02-24', 'Tuning entered twice; replaced by a corrected invoice.', $this->key('void and copy'));
        $this->assertSame([$made->void->id, $made->draft->id], [$again->void->id, $again->draft->id]);
        $this->assertSame($footprint, $this->footprint());

        // Corrected and issued, the copy takes the next number; the void invoice keeps its own.
        $drafts = app(InvoiceDrafts::class);
        $view = $drafts->view($made->draft);
        $lines = $view->lines;
        $lines[0]['quantity'] = '1';
        $draft = $drafts->update($made->draft, $made->draft->version, ['contact_id' => $made->draft->contact_id, 'issue_date' => '2027-02-24', 'note' => $made->draft->note, 'memo' => $made->draft->memo, 'lines' => array_map(static fn (array $line): array => array_intersect_key($line, array_flip(['item_id', 'description', 'quantity', 'unit_price_minor', 'account_id', 'taxable'])), $lines)]);
        $copy = app(Invoices::class)->issue($draft);
        $this->assertSame(['INV-1046', 20820], [$copy->number, $copy->total_minor]);
        $this->assertSame('INV-1045', Invoice::query()->findOrFail($invoice->id)->number);

        // A refused void makes no draft either.
        $before = InvoiceDraft::query()->count();
        $this->assertSame([Reasons::VOID_BEFORE_DOCUMENT_DATE], $this->refusedBy(fn () => app(DocumentVoids::class)->voidAndCopy($copy, '2027-02-01', 'Too early', $this->key('too early'))));
        $this->assertSame($before, InvoiceDraft::query()->count());
    }

    /** R284: the draft is made by the request that voids the invoice, and by no later one. */
    public function test_void_and_copy_of_an_invoice_that_is_void_already_makes_no_draft(): void
    {
        $issue = fn () => app(Invoices::class)->issue(app(InvoiceDrafts::class)->create(['contact_id' => $this->customerIds['lindqvist'], 'lines' => [['item_id' => $this->itemIds['tuning'], 'quantity' => '1']]]));
        $voids = app(DocumentVoids::class);
        $this->day('2027-02-24');

        // A plain void, then an older window's "Void and copy": its own key, a new one, and the plain void's.
        $plain = $issue();
        $void = $voids->voidInvoice($plain, '2027-02-24', 'Entered twice', $this->key('plain'));

        foreach (['older window', 'another window', 'plain'] as $key) {
            $this->assertSame([Reasons::ALREADY_VOID], $this->refusedBy(fn () => $voids->voidAndCopy($plain, '2027-02-24', 'Entered twice', $this->key($key)), $message));
            $this->assertSame("{$plain->number} was voided already, on February 24, 2027 by ".LedgerEntry::query()->findOrFail($void->reversal_entry_id)->number.', so no copy of it was made. Make a new invoice instead, or, if it came from an estimate, copy the estimate\'s lines again.', $message);
        }

        $this->assertSame(0, InvoiceDraft::query()->where('copied_from_invoice_id', $plain->id)->count());
        $this->assertSame($void->id, $voids->voidInvoice($plain, '2027-02-24', 'Entered twice', $this->key('plain again'))->id, 'a plain void again is the first, as before');

        // Its draft standing: the same form and the same void with a new key give it, and still do once it is issued.
        $copied = $issue();
        $send = fn (string $key) => $voids->voidAndCopy($copied, '2027-02-24', 'Wrong lines', $this->key($key));
        $draft = $send('copied')->draft;
        $again = function () use ($send, $draft): void {
            $before = $this->footprint();
            $this->assertSame([$draft->id, $draft->id], [$send('copied')->draft->id, $send('copied, a new key')->draft->id]);
            $this->assertSame($before, $this->footprint());
        };
        $again();
        app(Invoices::class)->issue($draft->id);
        $again();

        // Its draft discarded: the form sent again makes no second one.
        $gone = $issue();
        $late = fn (string $key) => $voids->voidAndCopy($gone, '2027-02-24', 'Wrong lines', $this->key($key));
        app(InvoiceDrafts::class)->discard($late('gone')->draft);
        $this->assertSame([Reasons::ALREADY_VOID], $this->refusedBy(fn () => $late('gone')));
        $this->assertSame([Reasons::ALREADY_VOID], $this->refusedBy(fn () => $late('gone, a new key')));
    }

    // Voiding a credit note --------------------------------------------------------------------------------

    public function test_voiding_a_credit_note_reverses_it_and_takes_its_credit_off_the_invoice(): void
    {
        $invoice = $this->okaforInvoice();
        $note = $this->creditNote($invoice, '2027-03-05', $this->damper(), 'cn');
        $this->day('2027-03-07');
        $receivables = $this->receivablesOf('okafor');
        $void = app(DocumentVoids::class)->voidCreditNote($note, '2027-03-07', 'Issued in error', $this->key('void cn'));

        $this->assertSame(['credit_note', $note->id], [$void->document_type, $void->document_id]);
        $reversal = LedgerEntry::query()->findOrFail($void->reversal_entry_id);
        $this->assertSame('Void of CN-0001: Issued in error', $reversal->memo);
        $this->assertSame([['4030', -2380, null], ['2200', -190, null], ['1200', 2570, 'Tamsin Okafor']], $this->linesOf($reversal->id));
        $this->assertSame($receivables + 2570, $this->receivablesOf('okafor'));

        $release = InvoiceApplication::query()->whereNotNull('releases_application_id')->sole();
        $this->assertSame(['credit_note', $note->id, -2570, '2027-03-07', 'credit note voided'], [$release->from_type, $release->from_id, $release->amount_minor, $release->applied_date, $release->reason]);
        $this->assertSame([19501, 22071], [app(Settlements::class)->openBalance($invoice, '2027-03-06'), app(Settlements::class)->openBalance($invoice, '2027-03-07')]);
        $this->assertSame(1, HistoryEntry::query()->where('action', Action::CREDIT_NOTE_VOIDED)->where('subject_id', $note->id)->count());

        // Void again: the same void; a carried-in credit has no entry to reverse.
        $this->assertSame($void->id, app(DocumentVoids::class)->voidCreditNote($note, '2027-03-07', 'Issued in error', $this->key('void cn'))->id);
        $carried = CreditNote::query()->where('kind', 'carried_in')->firstOrFail();
        $this->assertSame([Reasons::CARRIED_IN_ITEM], $this->refusedBy(fn () => app(DocumentVoids::class)->voidCreditNote($carried, '2027-03-07', 'Paid back', $this->key('ci'))));
    }

    public function test_a_credit_note_void_that_would_leave_credit_below_zero_is_refused_on_its_date_and_later(): void
    {
        $invoice = $this->okaforInvoice();
        $this->payment('okafor', '2027-02-20', $invoice->total_minor, [[$invoice->id, $invoice->total_minor]]);

        // The invoice is paid, so the whole credit note is credit, and it is refunded on March 24.
        $note = $this->creditNote($invoice, '2027-03-05', $this->damper(), 'cn');
        $this->assertSame([], InvoiceApplication::query()->where('from_type', 'credit_note')->pluck('id')->all());
        $this->assertSame(2570, app(Settlements::class)->creditOn($this->customerIds['okafor'], '2027-03-05'));
        $refund = $this->refund('okafor', '2027-03-24', 2570);
        $this->day('2027-03-24');

        $reasons = $this->refusedBy(fn () => app(DocumentVoids::class)->voidCreditNote($note, '2027-03-24', 'Issued in error', $this->key('void')), $message);
        $this->assertSame([Reasons::CREDIT_BELOW_ZERO], $reasons);
        $this->assertStringContainsString('Voiding it would leave Tamsin Okafor\'s credit at −$25.70', (string) $message);

        // Dated before the refund it would fit on its own date; from March 24 the credit would be below zero.
        $this->assertSame([Reasons::CREDIT_BELOW_ZERO], $this->refusedBy(fn () => app(DocumentVoids::class)->voidCreditNote($note, '2027-03-20', 'Issued in error', $this->key('void early'))));

        // Once the refund is voided, the credit note can be.
        app(DocumentVoids::class)->voidRefund($refund, '2027-03-25', 'Check not sent', $this->key('void refund'));
        $this->day('2027-03-25');
        $this->assertTrue(app(DocumentVoids::class)->voidCreditNote($note, '2027-03-25', 'Issued in error', $this->key('void late'))->wasRecentlyCreated);
        $this->assertSame(0, app(Settlements::class)->creditOn($this->customerIds['okafor'], '2027-03-25'));
    }

    public function test_a_credit_note_whose_invoice_is_written_off_cannot_be_voided(): void
    {
        $invoice = $this->okaforInvoice();
        $note = $this->creditNote($invoice, '2027-03-05', $this->damper(), 'cn');
        $this->assertSame(19501, app(WriteOffs::class)->record($invoice->id, ['write_off_date' => '2027-03-06', 'reason' => 'Written off'], md5('write-off '.$invoice->id))->amount_minor);
        $this->day('2027-03-07');

        $this->assertSame([Reasons::WRITE_OFF_STANDS], $this->refusedBy(fn () => app(DocumentVoids::class)->voidCreditNote($note, '2027-03-07', 'Issued in error', $this->key('void'))));
        $this->assertSame([Reasons::VOID_BEFORE_DOCUMENT_DATE, Reasons::WRITE_OFF_STANDS], $this->refusedBy(fn () => app(DocumentVoids::class)->voidCreditNote($note, '2027-03-04', 'Issued in error', $this->key('void'))));
    }

    public function test_a_request_key_is_32_lower_case_hex_characters(): void
    {
        $invoice = $this->okaforInvoice();
        $this->assertMatchesRegularExpression('/\A[0-9a-f]{32}\z/', RequestKeys::make());
        $this->assertSame('0123abcd-0123-4567-89ab-cdef01234567', RequestKeys::asFormKey('0123abcd0123456789abcdef01234567'));

        // MariaDB's uuid column refuses a version digit of 8 or above with a variant digit below 8
        // (this key, as it stood, was refused there on December 20, 2026): the form key never has that shape.
        $this->assertSame('d9488c32-2912-40c2-8817-3bc4c8862cd9', RequestKeys::asFormKey('d9488c32291280c208173bc4c8862cd9'));
        $this->assertSame('ffffffff-ffff-4fff-bfff-ffffffffffff', RequestKeys::asFormKey(str_repeat('f', 32)));

        for ($i = 0; $i < 200; $i++) {
            $this->assertMatchesRegularExpression('/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/', RequestKeys::asFormKey(RequestKeys::make()));
        }

        foreach (['', 'ABCDEF0123456789ABCDEF0123456789', str_repeat('a', 31), str_repeat('g', 32)] as $bad) {
            try {
                app(DocumentVoids::class)->voidInvoice($invoice, '2027-02-12', 'Wrong', $bad);
                $this->fail("\"{$bad}\" is not a request key.");
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->assertSame(0, DocumentVoid::query()->count());
    }
}
