<?php

namespace Tests\Feature\Invoicing;

use Anvil\Platform\Branding;
use Anvil\Platform\Pdf\PdfException;
use Anvil\Platform\SettingsStore;
use App\Contacts\Contacts;
use App\History\Action;
use App\Invoicing\DocumentNumbers;
use App\Invoicing\DocumentStore;
use App\Invoicing\DraftView;
use App\Invoicing\InvoiceArithmetic;
use App\Invoicing\InvoiceDrafts;
use App\Invoicing\InvoicePdfs;
use App\Invoicing\Invoices;
use App\Invoicing\SalesTaxRates;
use App\Invoicing\StoredDocumentFault;
use App\Invoicing\StoredDocuments;
use App\Ledger\ChartOfAccounts;
use App\Ledger\Lock;
use App\Ledger\PostingCheck;
use App\Ledger\PostingChecks;
use App\Ledger\PostingContext;
use App\Ledger\Reasons;
use App\Ledger\Refusal;
use App\Ledger\Refused;
use App\Ledger\YearClose;
use App\Models\HistoryEntry;
use App\Models\Invoice;
use App\Models\InvoiceDraft;
use App\Models\InvoiceLine;
use App\Models\LedgerEntry;
use App\Models\SalesTaxRate;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\MakesImages;
use Tests\Support\ReadsPdfText;
use Tests\Support\SetsUpLarkspurInvoicing;
use Tests\TestCase;

/**
 * Invoice drafts and issuing (the invoicing plan's order step 7; no pages
 * yet): the draft's server-worked figures (section E), its version and its
 * history; every refusal of section C's list, named, writing nothing and
 * taking no number; the issued invoice with its copies, its entry (section
 * G) and its PDF stored by SHA-256 (section H); issuing twice; a failed
 * render and a refused posting that leave nothing behind; the PDF's figures
 * and wording read back from its text layer; the draft's preview; the
 * stored PDF read and checked, never made again; anvil:documents:check; and
 * the year close counting invoice drafts.
 *
 * On top of the ledger fixture and the invoicing fixture's setup (February 1,
 * 2027). Runs on whichever engine ANVIL_TEST_DB selects.
 */
class InvoiceIssuingTest extends TestCase
{
    use MakesImages;
    use ReadsPdfText;
    use RunsOnEngines;
    use SetsUpLarkspurInvoicing;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpLarkspurInvoicing(withCarriedIn: true);
        $this->travelTo('2027-02-03 12:00:00');
    }

    private function drafts(): InvoiceDrafts
    {
        return app(InvoiceDrafts::class);
    }

    private function invoices(): Invoices
    {
        return app(Invoices::class);
    }

    /** INV-1045's draft: two tunings and three key bushings for the choir. @param array<string, mixed> $fields */
    private function westbrookDraft(array $fields = []): InvoiceDraft
    {
        return $this->drafts()->create($fields + [
            'contact_id' => $this->customerIds['westbrook'],
            'lines' => [
                ['item_id' => $this->itemIds['tuning'], 'quantity' => '2'],
                ['item_id' => $this->itemIds['parts'], 'description' => 'Key bushings', 'quantity' => '3', 'unit_price_minor' => 1245],
            ],
        ]);
    }

    /** @return array<string, mixed> every count and number an issue or a refusal could change, and the stored files */
    private function footprint(): array
    {
        $tables = ['invoices', 'invoice_lines', 'invoice_drafts', 'invoice_draft_lines', 'ledger_entries', 'ledger_lines', 'activity_history'];
        $print = array_combine($tables, array_map(static fn (string $table): int => DB::table($table)->count(), $tables));
        $print['sequences'] = DB::table('sequences')->orderBy('key')->pluck('next_number', 'key')->map(static fn (mixed $next): int => (int) $next)->all();
        $print['drafts'] = DB::table('invoice_drafts')->orderBy('id')->get(['id', 'version', 'issued_invoice_id'])->map(static fn (object $row): array => (array) $row)->all();
        $print['files'] = DocumentStore::store()->hashes();

        return $print;
    }

    /** @return list<string> the reasons, after checking the refusal wrote nothing */
    private function refusedBy(Closure $attempt): array
    {
        $before = $this->footprint();

        try {
            $attempt();
        } catch (Refused $refused) {
            $this->assertSame($before, $this->footprint(), 'a refusal writes nothing and takes no number');
            $this->assertNotSame('', $refused->getMessage());

            return $refused->reasons();
        }

        $this->fail('It was not refused.');
    }

    /** An InvoicePdfs whose renders fail, or are counted. */
    private function pdfsThat(bool $fail): InvoicePdfs
    {
        return new class(app(Branding::class), $fail) extends InvoicePdfs
        {
            public function __construct(Branding $branding, private readonly bool $fail)
            {
                parent::__construct($branding);
            }

            protected function render(string $html, string $css, CarbonInterface $at): string
            {
                if ($this->fail) {
                    $this->renders++;

                    throw new PdfException('The PDF could not be made.');
                }

                return parent::render($html, $css, $at);
            }
        };
    }

    // The arithmetic --------------------------------------------------------------------------------------

    public function test_the_arithmetic_rounds_each_line_and_the_tax_once_half_away_from_zero(): void
    {
        $this->assertSame('19501', (string) InvoiceArithmetic::lineAmount('2.25', 8667), '195.0075 rounds to 195.01');
        $this->assertSame('17334', (string) InvoiceArithmetic::lineAmount('2.0000', 8667));
        $this->assertSame('-6000', (string) InvoiceArithmetic::lineAmount('1', -6000));
        $this->assertSame('1', (string) InvoiceArithmetic::lineAmount('0.5', 1), 'half a cent rounds up');
        $this->assertSame('-1', (string) InvoiceArithmetic::lineAmount('0.5', -1), 'and away from zero below zero');
        $this->assertSame('0', (string) InvoiceArithmetic::lineAmount('0.4999', 1));
        $this->assertSame('299', (string) InvoiceArithmetic::tax(3735, 80000), '2.988 rounds up to 2.99');
        $this->assertSame('190', (string) InvoiceArithmetic::tax(2380, 80000), '1.904 rounds to 1.90');
        $this->assertSame('159', (string) InvoiceArithmetic::tax(1990, 80000), '1.592 rounds down to 1.59');
        $this->assertSame('256', (string) InvoiceArithmetic::tax(3100, 82500), '2.5575 rounds to 2.56');
        $this->assertSame(['8', '8.25', '8.875'], [InvoiceArithmetic::percent(80000), InvoiceArithmetic::percent(82500), InvoiceArithmetic::percent(88750)]);
        $this->assertSame(['2', '2.25', '0.0001'], [InvoiceArithmetic::quantityText('2.0000'), InvoiceArithmetic::quantityText('2.2500'), InvoiceArithmetic::quantityText('0.0001')]);

        // Tax once on the taxable total, not line by line: three lines of 0.10 at 8% are 0.024, so 0.02 (per line it would be 0.03).
        $line = ['quantity' => '1', 'unit_price_minor' => 10, 'taxable' => true, 'account_id' => 1];
        $figures = InvoiceArithmetic::figures([$line, $line, $line], false, 80000);
        $this->assertSame([30, 30, 2, 32], [$figures->taxableMinor, $figures->subtotalMinor, $figures->taxMinor, $figures->totalMinor]);

        // An exempt customer: the taxable lines are exempt sales and no tax is charged.
        $figures = InvoiceArithmetic::figures([['quantity' => '4', 'unit_price_minor' => 1875, 'taxable' => true, 'account_id' => 1], ['quantity' => '6', 'unit_price_minor' => 16500, 'taxable' => false, 'account_id' => 2]], true, 80000);
        $this->assertSame([106500, 0, 7500, 99000, 0, 106500], [$figures->subtotalMinor, $figures->taxableMinor, $figures->exemptMinor, $figures->nonTaxableMinor, $figures->taxMinor, $figures->totalMinor]);
        $this->assertSame([1 => 7500, 2 => 99000], $figures->byAccount);

        // An incomplete line has no amount yet, and adds nothing.
        $figures = InvoiceArithmetic::figures([['quantity' => null, 'unit_price_minor' => 100, 'taxable' => false, 'account_id' => null], ['quantity' => '2', 'unit_price_minor' => 100, 'taxable' => false, 'account_id' => null]], false, null);
        $this->assertSame([null, 200], $figures->lineAmounts);
        $this->assertFalse($figures->complete);
        $this->assertSame(200, $figures->totalMinor);

        // Too large to keep: refused at issue, never an overflow.
        $figures = InvoiceArithmetic::figures([['quantity' => '9999999999.9999', 'unit_price_minor' => 99999999999, 'taxable' => false, 'account_id' => 1]], false, null);
        $this->assertTrue($figures->tooLarge);
    }

    public function test_a_credit_notes_tax_never_passes_the_tax_left_on_its_invoice(): void
    {
        // 0.50 taxable at 5% is 0.025, so 0.03 of tax; three credit notes of 0.10 take 0.005 each, rounded up to 0.01.
        $this->assertSame('3', (string) InvoiceArithmetic::tax(50, 50000));
        $this->assertSame(1, InvoiceArithmetic::creditNoteTax(10, 50000, 50, 3));
        $this->assertSame(1, InvoiceArithmetic::creditNoteTax(10, 50000, 40, 2));
        $this->assertSame(1, InvoiceArithmetic::creditNoteTax(10, 50000, 30, 1));
        // A fourth 0.10 would be 0.01 more, but no tax is left: it takes none.
        $this->assertSame(0, InvoiceArithmetic::creditNoteTax(10, 50000, 20, 0), 'capped at the tax left');
        // The last of the taxable amount takes exactly the tax left, whatever its own rounding.
        $this->assertSame(0, InvoiceArithmetic::creditNoteTax(20, 50000, 20, 0));
        $this->assertSame(2, InvoiceArithmetic::creditNoteTax(30, 50000, 30, 2), '0.015 would round to 0.02 too');
        $this->assertSame(1, InvoiceArithmetic::creditNoteTax(30, 50000, 30, 1), 'the tax left, not 0.02');
        $this->assertSame(0, InvoiceArithmetic::creditNoteTax(0, 50000, 30, 1));
        $this->assertSame(0, InvoiceArithmetic::creditNoteTax(10, null, 30, 1));
    }

    // Drafts ----------------------------------------------------------------------------------------------

    public function test_a_draft_works_its_figures_on_the_server_and_copies_what_its_items_say(): void
    {
        $draft = $this->drafts()->create([
            'contact_id' => $this->customerIds['okafor'],
            'lines' => [
                ['item_id' => $this->itemIds['repair-labor'], 'description' => 'Repair labor, sticking keys', 'quantity' => '2.25'],
                ['item_id' => $this->itemIds['parts'], 'description' => 'Damper part', 'quantity' => '1', 'unit_price_minor' => 2380],
            ],
        ]);

        $this->assertSame('2027-02-03', $draft->issue_date, 'today by default');
        $this->assertSame('Thank you. Please pay by the due date shown.', $draft->note, 'the note for new invoices');
        $this->assertSame(1, $draft->version);

        $view = $this->drafts()->view($draft);
        $this->assertInstanceOf(DraftView::class, $view);
        $this->assertSame([], $view->refusals);
        $this->assertSame(['2.2500', 8667, $this->accountId('4020'), false], [$view->lines[0]['quantity'], $view->lines[0]['unit_price_minor'], $view->lines[0]['account_id'], $view->lines[0]['taxable']], 'the item\'s price, account and taxable choice');
        $this->assertSame([19501, 2380], array_column($view->lines, 'amount_minor'));
        $this->assertSame([21881, 2380, 190, 22071], [$view->figures->subtotalMinor, $view->figures->taxableMinor, $view->figures->taxMinor, $view->figures->totalMinor]);
        $this->assertSame([30, '2027-03-05'], [$view->termsDays, $view->dueDate], 'net 30, the install\'s default');
        $this->assertSame(80000, $view->rate?->rate_millionths);

        // A due date typed by hand is kept; terms of the draft's own change the worked-out date.
        $draft = $this->drafts()->update($draft, 1, ['contact_id' => $this->customerIds['okafor'], 'issue_date' => '2027-02-03', 'terms_days' => 0, 'lines' => []]);
        $this->assertSame([0, '2027-02-03'], [$this->drafts()->view($draft)->termsDays, $this->drafts()->view($draft)->dueDate]);
        $draft = $this->drafts()->update($draft, 2, ['contact_id' => $this->customerIds['okafor'], 'issue_date' => '2027-02-03', 'due_date' => '2027-02-20', 'lines' => []]);
        $this->assertSame([30, '2027-02-20'], [$this->drafts()->view($draft)->termsDays, $this->drafts()->view($draft)->dueDate]);
    }

    public function test_a_draft_changes_with_its_version_and_is_discarded_with_one_history_line_each(): void
    {
        $mark = (int) HistoryEntry::query()->max('id');
        $draft = $this->westbrookDraft();
        $draft = $this->drafts()->update($draft, 1, ['contact_id' => $this->customerIds['westbrook'], 'issue_date' => '2027-02-04', 'memo' => 'Choir, spring', 'lines' => [['item_id' => $this->itemIds['tuning'], 'quantity' => '1']]]);
        $this->assertSame(2, $draft->version);
        $this->assertSame(1, DB::table('invoice_draft_lines')->where('draft_id', $draft->id)->count());
        $this->assertNull($draft->note, 'update replaces every field');

        // Another tab still on version 1.
        $this->assertSame([Reasons::DRAFT_CHANGED_ELSEWHERE], $this->refusedBy(fn () => $this->drafts()->update($draft->id, 1, ['lines' => []])));
        $this->assertSame([Reasons::DRAFT_CHANGED_ELSEWHERE], $this->refusedBy(fn () => $this->invoices()->issue($draft->id, 1)));

        $this->drafts()->discard($draft->id);
        $this->assertSame(0, InvoiceDraft::query()->count());
        $this->assertSame(0, DB::table('invoice_draft_lines')->count());

        $history = HistoryEntry::query()->where('id', '>', $mark)->orderBy('id')->get();
        $this->assertSame([Action::INVOICE_DRAFT_CREATED, Action::INVOICE_DRAFT_CHANGED, Action::INVOICE_DRAFT_DISCARDED], $history->pluck('action')->all());
        $this->assertSame('Choir, spring', $history[2]->old_values['memo'] ?? null, 'the history keeps what was discarded');
        $this->assertSame('Piano tuning', $history[2]->old_values['lines'][0]['description'] ?? null);

        // The new-invoice form sent twice makes one draft.
        $key = '0b6f6d1e-1111-4222-8333-944455556666';
        $first = $this->drafts()->create(['contact_id' => $this->customerIds['westbrook']], $key);
        $this->assertSame($first->id, $this->drafts()->create(['contact_id' => $this->customerIds['westbrook']], $key)->id);
        $this->assertSame(1, InvoiceDraft::query()->count());
    }

    public function test_saving_a_draft_refuses_what_cannot_be_kept(): void
    {
        $vendor = $this->customerIds['cedar'];
        $tuning = $this->itemIds['tuning'];
        $cases = [
            'a contact that does not exist' => [['contact_id' => 999999], [Reasons::UNKNOWN_CONTACT]],
            'a date that is not a date' => [['issue_date' => '2027-02-30'], [Reasons::DATE_INVALID]],
            'terms over a year' => [['terms_days' => 366], [Reasons::TERMS_INVALID]],
            'a memo too long' => [['memo' => str_repeat('m', 501)], [Reasons::TOO_LONG]],
            'a quantity with five places' => [['lines' => [['item_id' => $tuning, 'quantity' => '1.00001']]], [Reasons::QUANTITY_INVALID]],
            'a quantity that is not a number' => [['lines' => [['item_id' => $tuning, 'quantity' => 'two']]], [Reasons::QUANTITY_INVALID]],
            'a price of a billion' => [['lines' => [['description' => 'Gold', 'quantity' => '1', 'unit_price_minor' => 100000000000]]], [Reasons::PRICE_INVALID]],
            'an account not in the chart' => [['lines' => [['description' => 'Odd', 'quantity' => '1', 'unit_price_minor' => 100, 'account_id' => 999999]]], [Reasons::UNKNOWN_ACCOUNT]],
            'an item not in the list' => [['lines' => [['item_id' => 999999, 'quantity' => '1']]], [Reasons::UNKNOWN_ITEM]],
            'too many lines' => [['lines' => array_fill(0, InvoiceDrafts::MAX_LINES + 1, ['item_id' => $tuning, 'quantity' => '1'])], [Reasons::TOO_LONG]],
        ];

        foreach ($cases as $what => [$fields, $reasons]) {
            $this->assertSame($reasons, $this->refusedBy(fn () => $this->drafts()->create($fields + ['contact_id' => $vendor])), $what);
        }

        // An incomplete draft saves: only issuing asks for the rest.
        $draft = $this->drafts()->create(['contact_id' => null, 'issue_date' => null, 'lines' => [['description' => 'Half written']]]);
        $this->assertSame([Reasons::CUSTOMER_REQUIRED, Reasons::DATE_REQUIRED, Reasons::QUANTITY_NOT_ABOVE_ZERO, Reasons::ZERO_LINE, Reasons::ACCOUNT_NOT_INCOME], array_map(static fn (Refusal $refusal): string => $refusal->reason, $this->drafts()->view($draft)->refusals));
    }

    // Issuing ---------------------------------------------------------------------------------------------

    public function test_issuing_writes_the_invoice_its_copies_its_entry_its_pdf_and_one_history_line(): void
    {
        (new SettingsStore)->updateBusiness('Larkspur Piano Service', "1 Test Lane\nSampletown");
        app(Contacts::class)->change($this->customerIds['westbrook'], ['address' => "2 Example Road\nSampletown", 'email' => 'treasurer@example.test']);
        $draft = $this->westbrookDraft();
        $mark = (int) HistoryEntry::query()->max('id');

        $invoice = $this->invoices()->issue($draft, 1);

        $this->assertTrue($invoice->wasRecentlyCreated);
        $stored = Invoice::query()->findOrFail($invoice->id);
        $this->assertSame([
            'kind' => 'invoice', 'number' => 'INV-1045', 'contact_id' => $this->customerIds['westbrook'], 'issue_date' => '2027-02-03', 'due_date' => '2027-03-05', 'terms_days' => 30,
            'bill_to_name' => 'Westbrook Community Choir', 'bill_to_address' => "2 Example Road\nSampletown", 'bill_to_email' => 'treasurer@example.test',
            'seller_name' => 'Larkspur Piano Service', 'seller_address' => "1 Test Lane\nSampletown", 'tax_rate_name' => 'Sales tax', 'tax_rate_millionths' => 80000,
            'tax_exempt' => false, 'tax_exempt_note' => null, 'subtotal_minor' => 36735, 'taxable_minor' => 3735, 'exempt_minor' => 0, 'tax_minor' => 299, 'total_minor' => 37034,
            'note' => 'Thank you. Please pay by the due date shown.', 'memo' => null, 'issued_by' => 1,
        ], array_intersect_key([
            'kind' => $stored->kind, 'number' => $stored->number, 'contact_id' => $stored->contact_id, 'issue_date' => substr((string) $stored->issue_date, 0, 10), 'due_date' => substr((string) $stored->due_date, 0, 10), 'terms_days' => $stored->terms_days,
            'bill_to_name' => $stored->bill_to_name, 'bill_to_address' => $stored->bill_to_address, 'bill_to_email' => $stored->bill_to_email,
            'seller_name' => $stored->seller_name, 'seller_address' => $stored->seller_address, 'tax_rate_name' => $stored->tax_rate_name, 'tax_rate_millionths' => $stored->tax_rate_millionths,
            'tax_exempt' => $stored->tax_exempt, 'tax_exempt_note' => $stored->tax_exempt_note, 'subtotal_minor' => $stored->subtotal_minor, 'taxable_minor' => $stored->taxable_minor, 'exempt_minor' => $stored->exempt_minor, 'tax_minor' => $stored->tax_minor, 'total_minor' => $stored->total_minor,
            'note' => $stored->note, 'memo' => $stored->memo, 'issued_by' => $stored->issued_by,
        ], array_flip(['kind', 'number', 'contact_id', 'issue_date', 'due_date', 'terms_days', 'bill_to_name', 'bill_to_address', 'bill_to_email', 'seller_name', 'seller_address', 'tax_rate_name', 'tax_rate_millionths', 'tax_exempt', 'tax_exempt_note', 'subtotal_minor', 'taxable_minor', 'exempt_minor', 'tax_minor', 'total_minor', 'note', 'memo', 'issued_by'])));

        $lines = InvoiceLine::query()->where('invoice_id', $invoice->id)->orderBy('line_no')->get();
        $this->assertSame([
            [1, $this->itemIds['tuning'], 'Piano tuning', '2.0000', 16500, 33000, $this->accountId('4010'), false],
            [2, $this->itemIds['parts'], 'Key bushings', '3.0000', 1245, 3735, $this->accountId('4030'), true],
        ], $lines->map(static fn (InvoiceLine $line): array => [$line->line_no, $line->item_id, $line->description, $line->quantity, $line->unit_price_minor, $line->amount_minor, $line->account_id, $line->taxable])->all());

        // The entry (section G): receivables up for the customer, each income account down, the tax down.
        $entry = LedgerEntry::query()->findOrFail($invoice->entry_id);
        $this->assertSame(['J-0112', '2027-02-03', 'invoice', 'invoice', $invoice->id, 'issued', 'Invoice INV-1045, Westbrook Community Choir'], [$entry->number, substr((string) $entry->entry_date, 0, 10), $entry->kind, $entry->source_type, $entry->source_id, $entry->source_event, $entry->memo]);
        $this->assertSame([
            [1, '1200', 37034, $this->customerIds['westbrook']],
            [2, '4010', -33000, null],
            [3, '4030', -3735, null],
            [4, '2200', -299, null],
        ], DB::table('ledger_lines')->join('ledger_accounts', 'ledger_accounts.id', '=', 'ledger_lines.account_id')->where('entry_id', $entry->id)->orderBy('line_no')
            ->get(['line_no', 'code', 'amount_minor', 'contact_id'])->map(static fn (object $line): array => [(int) $line->line_no, (string) $line->code, (int) $line->amount_minor, $line->contact_id === null ? null : (int) $line->contact_id])->all());

        // The PDF, stored under the SHA-256 the invoice keeps.
        $this->assertSame([$invoice->pdf_sha256], DocumentStore::store()->hashes());
        $this->assertTrue(DocumentStore::store()->matches((string) $invoice->pdf_sha256));
        $this->assertStringStartsWith('%PDF-', app(StoredDocuments::class)->invoicePdf($invoice));

        // The draft names its invoice and is read-only from now on.
        $draft->refresh();
        $this->assertSame([$invoice->id, 2], [$draft->issued_invoice_id, $draft->version]);
        $this->assertSame([Reasons::DRAFT_ISSUED], $this->refusedBy(fn () => $this->drafts()->update($draft->id, 2, ['lines' => []])));
        $this->assertSame([Reasons::DRAFT_ISSUED], $this->refusedBy(fn () => $this->drafts()->discard($draft->id)));

        // One history line for the issue; the entry's own shares its batch.
        $history = HistoryEntry::query()->where('id', '>', $mark)->orderBy('id')->get();
        $this->assertSame([Action::ENTRY_POSTED, Action::INVOICE_ISSUED], $history->pluck('action')->all());
        $this->assertNotNull($history[0]->batch);
        $this->assertSame($history[0]->batch, $history[1]->batch);
        $this->assertSame(['INV-1045', $draft->id, 37034, 'J-0112'], [$history[1]->new_values['number'], $history[1]->new_values['draft_id'], $history[1]->new_values['total_minor'], $history[1]->new_values['entry']]);

        // The ledger still holds together.
        [$exit, $output] = $this->artisanRun('anvil:ledger:check');
        $this->assertSame(0, $exit, $output);
    }

    public function test_an_exempt_customer_and_a_discount_line_post_as_section_g_says(): void
    {
        $hollis = $this->drafts()->create([
            'contact_id' => $this->customerIds['hollis'],
            'lines' => [
                ['item_id' => $this->itemIds['tuning'], 'quantity' => '6'],
                ['item_id' => $this->itemIds['parts'], 'description' => 'Hammer felts', 'quantity' => '4', 'unit_price_minor' => 1875],
            ],
        ]);
        $invoice = $this->invoices()->issue($hollis);
        $this->assertSame([true, 'Exemption certificate on file, January 2027', 0, 7500, 0, 106500, 80000], [$invoice->tax_exempt, $invoice->tax_exempt_note, $invoice->taxable_minor, $invoice->exempt_minor, $invoice->tax_minor, $invoice->total_minor, $invoice->tax_rate_millionths]);
        $this->assertSame(['1200' => 106500, '4010' => -99000, '4030' => -7500], $this->entryLines($invoice), 'no sales tax line when the tax is zero');

        // A discount nets into its account: 4 tunings less 60.00 is one line on 4010.
        $choir = $this->drafts()->create([
            'contact_id' => $this->customerIds['westbrook'],
            'lines' => [
                ['item_id' => $this->itemIds['tuning'], 'quantity' => '4'],
                ['description' => 'Concert discount', 'quantity' => '1', 'unit_price_minor' => -6000, 'account_id' => $this->accountId('4010'), 'taxable' => false],
            ],
        ]);
        $invoice = $this->invoices()->issue($choir);
        $this->assertSame(['1200' => 60000, '4010' => -60000], $this->entryLines($invoice));

        // An account whose lines net to zero gets no line.
        $even = $this->drafts()->create([
            'contact_id' => $this->customerIds['westbrook'],
            'lines' => [
                ['item_id' => $this->itemIds['tuning'], 'quantity' => '1'],
                ['item_id' => $this->itemIds['parts'], 'description' => 'String', 'quantity' => '1', 'unit_price_minor' => 1000],
                ['description' => 'Part returned', 'quantity' => '1', 'unit_price_minor' => -1000, 'account_id' => $this->accountId('4030'), 'taxable' => false],
            ],
        ]);
        $invoice = $this->invoices()->issue($even);
        $this->assertSame([16500, 1000, 80, 16580], [$invoice->subtotal_minor, $invoice->taxable_minor, $invoice->tax_minor, $invoice->total_minor]);
        $this->assertSame(['1200' => 16580, '4010' => -16500, '2200' => -80], $this->entryLines($invoice));
        $this->assertSame(['INV-1045', 'INV-1046', 'INV-1047'], Invoice::query()->where('kind', 'invoice')->orderBy('id')->pluck('number')->all());
    }

    /** @return array<string, int> the invoice's entry lines, account code => amount, in line order */
    private function entryLines(Invoice $invoice): array
    {
        return DB::table('ledger_lines')->join('ledger_accounts', 'ledger_accounts.id', '=', 'ledger_lines.account_id')->where('entry_id', $invoice->entry_id)->orderBy('line_no')
            ->get(['code', 'amount_minor'])->mapWithKeys(static fn (object $line): array => [(string) $line->code => (int) $line->amount_minor])->all();
    }

    public function test_every_refusal_of_section_c_is_named_writes_nothing_and_takes_no_number(): void
    {
        $tuning = ['item_id' => $this->itemIds['tuning'], 'quantity' => '1'];
        $expense = $this->accountId('6010');
        $retiredIncome = app(ChartOfAccounts::class)->create(['code' => '4090', 'name' => 'Old income', 'type' => 'income', 'subtype' => 'income', 'contra' => false, 'role' => null]);
        app(ChartOfAccounts::class)->retire($retiredIncome->id);
        $retired = app(Contacts::class)->create(['name' => 'Gone Away Trio', 'is_customer' => true, 'is_vendor' => false]);
        app(Contacts::class)->retire($retired->id);

        $cases = [
            'no customer' => [['contact_id' => null, 'lines' => [$tuning]], [Reasons::CUSTOMER_REQUIRED]],
            'a vendor' => [['contact_id' => $this->customerIds['cedar'], 'lines' => [$tuning]], [Reasons::NOT_A_CUSTOMER]],
            'a retired customer' => [['contact_id' => $retired->id, 'lines' => [$tuning]], [Reasons::CUSTOMER_RETIRED]],
            'no lines' => [['lines' => []], [Reasons::NO_LINES]],
            'a line of $0.00' => [['lines' => [$tuning, ['description' => 'Nothing', 'quantity' => '1', 'unit_price_minor' => 0, 'account_id' => $this->accountId('4010')]]], [Reasons::ZERO_LINE]],
            'a quantity of zero' => [['lines' => [['item_id' => $this->itemIds['tuning'], 'quantity' => '0']]], [Reasons::QUANTITY_NOT_ABOVE_ZERO, Reasons::ZERO_LINE, Reasons::TOTAL_NOT_ABOVE_ZERO]],
            'a quantity below zero' => [['lines' => [$tuning, ['item_id' => $this->itemIds['tuning'], 'quantity' => '-1']]], [Reasons::QUANTITY_NOT_ABOVE_ZERO, Reasons::TOTAL_NOT_ABOVE_ZERO]],
            'no unit price' => [['lines' => [$tuning, ['description' => 'Priced later', 'quantity' => '1', 'account_id' => $this->accountId('4010')]]], [Reasons::ZERO_LINE]],
            'no description' => [['lines' => [['description' => ' ', 'quantity' => '1', 'unit_price_minor' => 100, 'account_id' => $this->accountId('4010')]]], [Reasons::DESCRIPTION_REQUIRED]],
            'an expense account' => [['lines' => [['description' => 'Odd', 'quantity' => '1', 'unit_price_minor' => 100, 'account_id' => $expense]]], [Reasons::ACCOUNT_NOT_INCOME]],
            'a retired income account' => [['lines' => [['description' => 'Odd', 'quantity' => '1', 'unit_price_minor' => 100, 'account_id' => $retiredIncome->id]]], [Reasons::ACCOUNT_NOT_INCOME]],
            'no account' => [['lines' => [['description' => 'Odd', 'quantity' => '1', 'unit_price_minor' => 100]]], [Reasons::ACCOUNT_NOT_INCOME]],
            'a total of zero' => [['lines' => [$tuning, ['description' => 'Free tuning', 'quantity' => '1', 'unit_price_minor' => -16500, 'account_id' => $this->accountId('4010')]]], [Reasons::TOTAL_NOT_ABOVE_ZERO]],
            'taxable lines below zero' => [['lines' => [$tuning, ['description' => 'Parts credit', 'quantity' => '1', 'unit_price_minor' => -1000, 'account_id' => $this->accountId('4030'), 'taxable' => true]]], [Reasons::TAXABLE_BELOW_ZERO]],
            'an amount too large' => [['lines' => [['description' => 'A great many', 'quantity' => '9999999999', 'unit_price_minor' => 99999999999, 'account_id' => $this->accountId('4010')]]], [Reasons::AMOUNT_TOO_LARGE]],
            'due before issue' => [['due_date' => '2027-02-02', 'lines' => [$tuning]], [Reasons::DUE_BEFORE_ISSUE]],
            'no issue date' => [['issue_date' => null, 'lines' => [$tuning]], [Reasons::DATE_REQUIRED]],
            'in closed books' => [['issue_date' => '2026-12-31', 'lines' => [$tuning]], [Reasons::DATE_IN_CLOSED_BOOKS, Reasons::BEFORE_INVOICING_START]],
            'before the books start' => [['issue_date' => '2025-12-31', 'lines' => [$tuning]], [Reasons::DATE_IN_CLOSED_BOOKS, Reasons::BEFORE_BOOKS_START, Reasons::BEFORE_INVOICING_START]],
            'before invoicing starts' => [['issue_date' => '2027-01-15', 'lines' => [$tuning]], [Reasons::BEFORE_INVOICING_START]],
        ];

        foreach ($cases as $what => [$fields, $reasons]) {
            $draft = $this->drafts()->create($fields + ['contact_id' => $this->customerIds['westbrook']]);
            $this->assertSame($reasons, $this->refusedBy(fn () => $this->invoices()->issue($draft)), $what);
            $this->assertSame($reasons, array_map(static fn (Refusal $refusal): string => $refusal->reason, $this->drafts()->view($draft)->refusals), "{$what}: the draft's own view says so too");
            $this->drafts()->discard($draft);
        }

        $this->assertSame(0, Invoice::query()->where('kind', 'invoice')->count());
        $this->assertSame('INV-1045', app(DocumentNumbers::class)->peek('invoice'), 'no number was used');
        $this->assertSame([], DocumentStore::store()->hashes());
    }

    public function test_a_taxable_line_with_no_rate_in_force_is_refused(): void
    {
        $rate = SalesTaxRate::query()->firstOrFail();
        app(SalesTaxRates::class)->remove($rate);
        $draft = $this->westbrookDraft();
        $this->assertSame([Reasons::NO_TAX_RATE], $this->refusedBy(fn () => $this->invoices()->issue($draft)));

        // An exempt customer needs no rate; nor does an invoice with no taxable line.
        $hollis = $this->drafts()->create(['contact_id' => $this->customerIds['hollis'], 'lines' => [['item_id' => $this->itemIds['parts'], 'description' => 'Felts', 'quantity' => '1', 'unit_price_minor' => 1875]]]);
        $invoice = $this->invoices()->issue($hollis);
        $this->assertSame([null, null, 1875, 0], [$invoice->tax_rate_name, $invoice->tax_rate_millionths, $invoice->exempt_minor, $invoice->tax_minor]);
    }

    public function test_a_draft_may_carry_a_date_in_closed_books_and_only_issuing_refuses_it(): void
    {
        $this->travelTo('2027-03-12 12:00:00');
        app(Lock::class)->close('2027-02-28');
        $this->travelTo('2027-03-14 12:00:00');

        $draft = $this->westbrookDraft(['issue_date' => '2027-02-26']);
        $this->assertSame('2027-02-26', $draft->issue_date);
        $this->assertSame([Reasons::DATE_IN_CLOSED_BOOKS], $this->refusedBy(fn () => $this->invoices()->issue($draft)));

        $draft = $this->drafts()->update($draft, 1, ['contact_id' => $this->customerIds['westbrook'], 'issue_date' => '2027-03-14', 'lines' => [['item_id' => $this->itemIds['tuning'], 'quantity' => '4']]]);
        $this->assertSame('INV-1045', $this->invoices()->issue($draft)->number, 'the refused attempt took no number');
    }

    public function test_issuing_twice_gives_one_invoice(): void
    {
        $draft = $this->westbrookDraft();
        $first = $this->invoices()->issue($draft, 1);
        $after = $this->footprint();

        $again = $this->invoices()->issue($draft->id);
        $stale = $this->invoices()->issue($draft->id, 1);

        $this->assertSame($first->id, $again->id);
        $this->assertSame($first->id, $stale->id, 'the same form sent again, with the version it was sent with');
        $this->assertFalse($again->wasRecentlyCreated);
        $this->assertSame($after, $this->footprint(), 'no number, entry, file or history line');

        // The draft's unique key: one invoice per draft, one draft per invoice.
        $other = $this->westbrookDraft();
        $this->expectException(UniqueConstraintViolationException::class);
        DB::table('invoice_drafts')->where('id', $other->id)->update(['issued_invoice_id' => $first->id]);
    }

    public function test_issuing_reads_the_lock_date_and_the_invoicing_start_date_under_the_ledgers_lock(): void
    {
        // In the lock order: the draft, the invoice sequence, the ledger (the journal sequence's row); only then
        // the dates that could refuse it, so a close or a start date set at the same moment cannot pass it by.
        $draft = $this->westbrookDraft();
        $queries = [];
        DB::listen(static function (QueryExecuted $query) use (&$queries): void {
            $queries[] = [$query->sql, $query->bindings];
        });

        $this->invoices()->issue($draft);

        $first = static function (Closure $matches) use (&$queries): ?int {
            foreach ($queries as $at => [$sql, $bindings]) {
                if ($matches(strtolower($sql), $bindings)) {
                    return $at;
                }
            }

            return null;
        };
        $draftLock = $first(static fn (string $sql): bool => str_contains($sql, 'from "invoice_drafts"') || str_contains($sql, 'from `invoice_drafts`'));
        $invoiceSequence = $first(static fn (string $sql, array $bindings): bool => str_contains($sql, 'sequences') && in_array(DocumentNumbers::INVOICE, $bindings, true));
        $ledger = $first(static fn (string $sql, array $bindings): bool => str_contains($sql, 'sequences') && in_array('journal', $bindings, true));
        $startDate = $first(static fn (string $sql): bool => str_contains($sql, 'invoicing_settings'));
        $lockDate = $first(static fn (string $sql): bool => str_contains($sql, 'lock_changes'));

        $this->assertNotContains(null, [$draftLock, $invoiceSequence, $ledger, $startDate, $lockDate]);
        $this->assertTrue($draftLock < $invoiceSequence && $invoiceSequence < $ledger, 'the draft, then the invoice sequence, then the ledger');
        $this->assertGreaterThan($ledger, $startDate, 'the invoicing start date is read after the ledger\'s lock is held');
        $this->assertGreaterThan($ledger, $lockDate, 'and so is the lock date');
    }

    public function test_a_failed_render_refuses_the_issue_and_writes_nothing(): void
    {
        $failing = $this->pdfsThat(fail: true);
        $this->app->instance(InvoicePdfs::class, $failing);
        $draft = $this->westbrookDraft();

        $this->assertSame([Reasons::PDF_FAILED], $this->refusedBy(fn () => $this->invoices()->issue($draft)));
        $this->assertSame(1, $failing->renders);
        $this->assertNull($draft->refresh()->issued_invoice_id);

        $this->app->instance(InvoicePdfs::class, $this->pdfsThat(fail: false));
        $this->assertSame(['INV-1045', 'J-0112'], [$this->invoices()->issue($draft)->number, LedgerEntry::query()->orderByDesc('id')->value('number')]);
    }

    public function test_a_refused_posting_leaves_no_row_no_number_and_no_stored_file(): void
    {
        app(PostingChecks::class)->register(new class implements PostingCheck
        {
            public function check(PostingContext $context): array
            {
                return $context->entry->kind === 'invoice' ? [Refusal::of(Reasons::UNBALANCED, 'Refused by the test.')] : [];
            }
        });

        $draft = $this->westbrookDraft();
        $this->assertSame([Reasons::UNBALANCED], $this->refusedBy(fn () => $this->invoices()->issue($draft)));
        $this->assertSame([], DocumentStore::store()->hashes(), 'the PDF is stored only after the posting');
    }

    public function test_an_issue_inside_a_transaction_that_rolls_back_leaves_nothing(): void
    {
        $draft = $this->westbrookDraft();
        $before = $this->footprint();

        DB::beginTransaction();
        $this->invoices()->issue($draft);
        DB::rollBack();

        $before['files'] = DocumentStore::store()->hashes();
        $this->assertSame($before, $this->footprint(), 'the rows, the number and the entry go back with the transaction');
        $this->assertSame('INV-1045', $this->invoices()->issue($draft)->number);
    }

    // The PDF ---------------------------------------------------------------------------------------------

    public function test_the_stored_pdf_says_the_figures_and_the_wording_in_its_text(): void
    {
        (new SettingsStore)->updateBusiness('Larkspur Piano Service', "1 Test Lane\nSampletown");
        app(Contacts::class)->change($this->customerIds['westbrook'], ['address' => "2 Example Road\nSampletown", 'email' => 'treasurer@example.test']);
        $invoice = $this->invoices()->issue($this->westbrookDraft());
        $pdf = app(StoredDocuments::class)->invoicePdf($invoice);
        $text = $this->pdfWords($pdf);

        $this->assertSame(1, $this->pdfPageCount($pdf));
        $this->assertSame('Invoice INV-1045', $this->pdfTitle($pdf));
        $this->assertMatchesRegularExpression('~/Lang\s*\(en-US\)~', $pdf, 'the document language');
        $this->assertXrefPointsAtItsObjects($pdf);
        $this->assertStringContainsString('/MediaBox [0.000 0.000 612.000 792.000]', $pdf, 'US Letter portrait');

        foreach ([
            'Larkspur Piano Service 1 Test Lane Sampletown Invoice INV-1045',
            'BILL TO Westbrook Community Choir 2 Example Road Sampletown treasurer@example.test',
            'Issue date February 3, 2027 Due date March 5, 2027 Terms Net 30',
            'DESCRIPTION QUANTITY UNIT PRICE AMOUNT',
            'Piano tuning 2 165.00 330.00',
            'Key bushings (taxable) 3 12.45 37.35',
            'Subtotal 367.35 Sales tax 8% on $37.35 2.99 Amount due $370.34',
            'Thank you. Please pay by the due date shown.',
            'Larkspur Piano Service · INV-1045 Page 1 of 1',
        ] as $phrase) {
            $this->assertStringContainsString($phrase, $text);
        }

        $this->assertStringNotContainsString('Draft', $text);
        $this->assertStringNotContainsString('exempt', $text);

        // On the paper: the text starts three quarters of an inch in, and the footer sits in the bottom margin, clear of the edge.
        $places = $this->pdfTextPlaces($pdf);
        $this->assertEqualsWithDelta(54.0, min(array_column($places, 'x')), 0.5, 'the left margin');
        $footer = array_values(array_filter($places, static fn (array $place): bool => str_starts_with($place['text'], 'Page 1 of 1')));
        $this->assertCount(1, $footer);
        $this->assertGreaterThan(18.0, $footer[0]['y'], 'the footer is at least a quarter inch above the bottom edge');
        $this->assertLessThan(68.4, $footer[0]['y'], 'the footer is inside the bottom margin, below the page\'s text');

        // The exempt customer: "Sales tax: exempt" and the note; a discount shown below zero.
        $hollis = $this->drafts()->create([
            'contact_id' => $this->customerIds['hollis'],
            'lines' => [
                ['item_id' => $this->itemIds['tuning'], 'quantity' => '6'],
                ['item_id' => $this->itemIds['parts'], 'description' => 'Hammer felts', 'quantity' => '4', 'unit_price_minor' => 1875],
                ['description' => 'School discount', 'quantity' => '1', 'unit_price_minor' => -6000, 'account_id' => $this->accountId('4010')],
            ],
        ]);
        $text = $this->pdfWords(app(StoredDocuments::class)->invoicePdf($this->invoices()->issue($hollis)));

        foreach ([
            'Hammer felts (taxable) 4 18.75 75.00',
            'School discount 1 −60.00 −60.00',
            'Subtotal 1,005.00 Sales tax: exempt 0.00 Amount due $1,005.00',
            'Tax-exempt customer. Exemption certificate on file, January 2027',
            'INV-1046 Page 1 of 1',
        ] as $phrase) {
            $this->assertStringContainsString($phrase, $text);
        }

        $this->assertStringNotContainsString('Sales tax 8%', $text);
    }

    public function test_a_long_invoice_says_page_1_of_n_on_every_page_and_a_logo_is_embedded(): void
    {
        app(Branding::class)->saveLogo($this->pngImage(120, 40));
        $lines = [];

        for ($i = 1; $i <= 60; $i++) {
            $lines[] = ['item_id' => $this->itemIds['tuning'], 'description' => "Tuning, piano {$i}", 'quantity' => '1'];
        }

        $invoice = $this->invoices()->issue($this->drafts()->create(['contact_id' => $this->customerIds['westbrook'], 'lines' => $lines]));
        $pdf = app(StoredDocuments::class)->invoicePdf($invoice);
        $pages = $this->pdfPageCount($pdf);
        $text = $this->pdfWords($pdf);

        $this->assertGreaterThan(1, $pages);

        for ($page = 1; $page <= $pages; $page++) {
            $this->assertStringContainsString("Page {$page} of {$pages}", $text);
        }

        $this->assertStringNotContainsString('of 1 ', $text.' ');
        $this->assertStringContainsString('Tuning, piano 60', $text);
        $this->assertStringContainsString('Amount due $9,900.00', $text);
        $this->assertMatchesRegularExpression('~/Subtype\s*/Image~', $pdf, 'the logo, from a data: URI');
        $this->assertXrefPointsAtItsObjects($pdf);
    }

    public function test_a_draft_preview_is_marked_on_every_page_has_no_number_and_is_never_stored(): void
    {
        $lines = [['item_id' => $this->itemIds['parts'], 'description' => 'Key bushings', 'quantity' => '3', 'unit_price_minor' => 1245]];

        for ($i = 1; $i <= 60; $i++) {
            $lines[] = ['item_id' => $this->itemIds['tuning'], 'description' => "Tuning, piano {$i}", 'quantity' => '1'];
        }

        $draft = $this->drafts()->create(['contact_id' => $this->customerIds['westbrook'], 'lines' => $lines]);
        $before = $this->footprint();
        $pdfs = app(InvoicePdfs::class);

        $pdf = $pdfs->preview($this->drafts()->view($draft), CarbonImmutable::now('UTC'));
        $pages = $this->pdfPageCount($pdf);
        $text = $this->pdfWords($pdf);

        $this->assertGreaterThan(1, $pages);
        $this->assertSame('Invoice draft preview', $this->pdfTitle($pdf));
        $this->assertSame($pages, substr_count($text, 'Draft, not issued. A preview made on request and not stored'), 'the band, on every page');
        $this->assertSame($pages * 2, substr_count($text, 'Draft, not issued'), 'the band and the mark across the page, on every page');
        $this->assertStringNotContainsString('INV-', $text, 'no number');

        // The band is in the top margin of every page, clear of the top edge, and the footer in the bottom margin.
        $places = $this->pdfTextPlaces($pdf);
        $bands = array_values(array_filter($places, static fn (array $place): bool => str_starts_with($place['text'], 'Draft, not issued. A preview')));
        $footers = array_values(array_filter($places, static fn (array $place): bool => str_starts_with($place['text'], 'Page ')));
        $this->assertSame(range(1, $pages), array_column($bands, 'page'));
        $this->assertSame(range(1, $pages), array_column($footers, 'page'));

        foreach ($bands as $band) {
            $this->assertGreaterThan(738.0, $band['y'], 'the band is above the page\'s text');
            $this->assertLessThan(766.0, $band['y'], 'the band is clear of the top edge');
        }

        foreach ($footers as $footer) {
            $this->assertGreaterThan(18.0, $footer['y']);
            $this->assertLessThan(68.4, $footer['y']);
        }
        $this->assertStringContainsString('Sales tax 8% on $37.35 2.99 Amount due $9,940.34', $text);
        $this->assertSame($before, $this->footprint(), 'a preview is never stored, and takes no number');

        // An incomplete draft previews too: its gaps are blank.
        $half = $this->drafts()->create(['contact_id' => null, 'lines' => [['description' => 'To be priced']]]);
        $this->assertStringContainsString('To be priced', $this->pdfWords($pdfs->preview($this->drafts()->view($half), CarbonImmutable::now('UTC'))));
    }

    public function test_the_stored_pdf_is_read_checked_and_never_made_again(): void
    {
        $counting = $this->pdfsThat(fail: false);
        $this->app->instance(InvoicePdfs::class, $counting);
        $draft = $this->westbrookDraft();
        $invoice = $this->invoices()->issue($draft);
        $this->assertSame(1, $counting->renders, 'made once, at issue');
        $documents = app(StoredDocuments::class);
        $bytes = $documents->invoicePdf($invoice);
        $path = DocumentStore::store()->path((string) $invoice->pdf_sha256);

        // Issued again, read, checked: nothing renders.
        $this->invoices()->issue($draft);
        $documents->invoicePdf($invoice);
        $this->artisanRun('anvil:documents:check');
        $this->assertSame(1, $counting->renders);

        // A changed file is named, not replaced.
        file_put_contents($path, $bytes.'%');

        try {
            $documents->invoicePdf($invoice);
            $this->fail('A changed file is reported.');
        } catch (StoredDocumentFault $fault) {
            $this->assertSame(StoredDocumentFault::CHANGED, $fault->fault);
            $this->assertStringContainsString('anvil:documents:check', $fault->getMessage());
        }

        [$exit, $output] = $this->artisanRun('anvil:documents:check');
        $this->assertSame(1, $exit);
        $this->assertStringContainsString('FAULT (pdf_changed): INV-1045', $output);
        $this->assertStringContainsString('FAIL: 1 fault in 1 invoice and 0 credit notes.', $output);

        // A missing file is named too.
        unlink($path);

        try {
            $documents->invoicePdf($invoice);
            $this->fail('A missing file is reported.');
        } catch (StoredDocumentFault $fault) {
            $this->assertSame(StoredDocumentFault::MISSING, $fault->fault);
        }

        [$exit, $output] = $this->artisanRun('anvil:documents:check');
        $this->assertSame(1, $exit);
        $this->assertStringContainsString('FAULT (pdf_missing): INV-1045', $output);
        $this->assertFalse(is_file($path), 'never made again');
        $this->assertSame(1, $counting->renders);

        // Put back from a "backup", it passes.
        file_put_contents($path, $bytes);
        [$exit, $output] = $this->artisanRun('anvil:documents:check');
        $this->assertSame(0, $exit, $output);
        $this->assertSame("PASS: 1 invoice and 0 credit notes checked; every stored PDF is there and matches its SHA-256, and every invoice's and credit note's totals match its lines.", trim($output));
    }

    public function test_the_documents_check_names_totals_that_do_not_match_the_lines(): void
    {
        [$exit, $output] = $this->artisanRun('anvil:documents:check');
        $this->assertSame(0, $exit, $output);
        $this->assertStringStartsWith('PASS: 0 invoices and 0 credit notes checked', $output, 'carried-in invoices have no PDF and are left out');

        $invoice = $this->invoices()->issue($this->westbrookDraft());
        // Written behind the services' back (on SQLite there is no guard pack), as a hand edit would.
        DB::table('invoices')->where('id', $invoice->id)->update(['tax_minor' => 300]);
        DB::table('invoice_lines')->where('invoice_id', $invoice->id)->where('line_no', 2)->update(['amount_minor' => 3736]);

        [$exit, $output] = $this->artisanRun('anvil:documents:check');
        $this->assertSame(1, $exit);
        $this->assertStringContainsString("FAULT (line_amount_differs): INV-1045: line 2's amount is not its quantity times its unit price.", $output);
        $this->assertStringContainsString('FAULT (totals_differ): INV-1045: its totals are not what its lines add up to.', $output);
    }

    // The year close --------------------------------------------------------------------------------------

    public function test_the_year_close_counts_an_invoice_draft_dated_in_the_year(): void
    {
        app(Lock::class)->reopen(null, 'Correcting 2026');
        $draft = $this->westbrookDraft(['issue_date' => '2026-12-20']);
        $issued = $this->westbrookDraft(['issue_date' => '2027-02-03']);
        $this->invoices()->issue($issued);

        try {
            app(YearClose::class)->close(2026);
            $this->fail('The year close is refused while an invoice draft is dated in it.');
        } catch (Refused $refused) {
            $this->assertSame([Reasons::CHECKLIST_FAILED], $refused->reasons());
            $this->assertStringContainsString('1 invoice draft dated in fiscal year 2026 is not issued: issue or discard it first.', $refused->getMessage());
        }

        $this->drafts()->discard($draft);
        $close = app(YearClose::class)->close(2026);
        $this->assertSame(0, $close->checklist['drafts_dated_in_year']);
    }

    /** Every offset in the cross-reference table points at its object, so the PDF opens after /Lang was added. */
    private function assertXrefPointsAtItsObjects(string $pdf): void
    {
        $this->assertSame(1, preg_match('~startxref\s+(\d+)\s+%%EOF\s*$~', $pdf, $start));
        $this->assertSame('xref', substr($pdf, (int) $start[1], 4));
        preg_match_all('~^(\d{10}) (\d{5}) n~m', substr($pdf, (int) $start[1]), $entries, PREG_SET_ORDER);
        $this->assertNotSame([], $entries);

        foreach ($entries as $number => $entry) {
            $this->assertMatchesRegularExpression('~^'.($number + 1).' 0 obj~', substr($pdf, (int) $entry[1], 20), "object {$number}");
        }
    }
}
