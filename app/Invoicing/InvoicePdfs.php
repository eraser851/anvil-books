<?php

namespace App\Invoicing;

use Anvil\Core\Clock;
use Anvil\Core\Money;
use Anvil\Platform\Branding;
use Anvil\Platform\Pdf\PdfException;
use Anvil\Platform\Pdf\PdfRenderer;
use App\Estimates\EstimateDraftView;
use App\Ledger\Dates;
use App\Models\CreditNote;
use App\Models\CreditNoteLine;
use App\Models\Estimate;
use App\Models\EstimateLine;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use Carbon\CarbonInterface;

/**
 * Makes invoicing's PDFs (the invoicing plan's section H) with the shared
 * PdfRenderer, from the print templates in resources/views/invoicing/pdf
 * (invoice, credit-note) and their one stylesheet, resources/pdf/invoice.css
 * (and seller-contact.css when the business's phone or email is printed): US
 * Letter portrait, a real text layer, the title and the document language
 * (the template's lang, and /Lang in the PDF, which PdfLanguage adds),
 * the logo as a data: URI when there is one, and "Page 1 of N" on every page.
 *
 *  - issued(): an issued invoice, from its rows, made once by
 *    Invoices::issue() inside the issuing transaction and stored. Nothing
 *    else calls it: an issued invoice's PDF is never made again.
 *  - preview(): a draft, made on request and never stored, marked "Draft,
 *    not issued" in a band and across every page, with no number.
 *  - creditNote(): an issued credit note, from its rows, made once by
 *    CreditNotes::issue() inside its transaction and stored, as an invoice's.
 *  - estimate(): an issued estimate (resources/views/estimates/pdf), from its
 *    rows, made once by App\Estimates\Estimates::issue() inside its
 *    transaction and stored, as an invoice's; estimatePreview() is its
 *    draft's preview, never stored.
 *  - statement() and receipt(): a customer's statement and a payment's
 *    receipt, from what Statements and PaymentReceipts give, made each time
 *    they are asked for and never stored (no file, no fingerprint), with
 *    "Made on" and the date in the footer.
 *
 * The page count is printed in the footer: the page is made once as "of 1",
 * and made again with the real count only when it runs to more pages.
 * renders counts every call of the renderer, so a test can prove when none
 * happened.
 */
class InvoicePdfs
{
    /** The documents' language, as the template's lang attribute and the PDF's /Lang give it. */
    public const LANGUAGE = 'en-US';

    /** On an estimate that shows sales tax, under its totals. */
    public const ESTIMATE_TAX_SENTENCE = 'An invoice for this work uses the sales tax rate on the invoice\'s own date.';

    public int $renders = 0;

    public function __construct(private readonly Branding $branding) {}

    /**
     * An issued invoice's PDF, from the invoice and its lines as they are (or
     * are about to be) written.
     *
     * @param  iterable<InvoiceLine>  $lines
     *
     * @throws PdfException
     */
    public function issued(Invoice $invoice, iterable $lines): string
    {
        $printed = [];

        foreach ($lines as $line) {
            $printed[] = [
                'description' => $line->description,
                'quantity' => $line->quantity,
                'unit_price_minor' => $line->unit_price_minor,
                'amount_minor' => $line->amount_minor,
                'taxable' => (bool) $line->taxable,
            ];
        }

        return $this->make($this->document(
            draft: false,
            number: $invoice->number,
            seller: Seller::keptBy($invoice),
            billTo: ['name' => $invoice->bill_to_name, 'address' => $invoice->bill_to_address, 'email' => $invoice->bill_to_email],
            issueDate: Dates::plain((string) $invoice->issue_date),
            dueDate: Dates::plain((string) $invoice->due_date),
            termsDays: $invoice->terms_days,
            lines: $printed,
            subtotal: $invoice->subtotal_minor,
            taxable: $invoice->taxable_minor,
            tax: $invoice->tax_minor,
            rateMillionths: $invoice->tax_rate_millionths,
            exempt: (bool) $invoice->tax_exempt,
            exemptNote: $invoice->tax_exempt_note,
            total: $invoice->total_minor,
            note: $invoice->note,
        ), $invoice->issued_at);
    }

    /**
     * A draft's preview: what it would look like issued now, marked as a
     * draft, with no number. Never stored.
     *
     * @throws PdfException
     */
    public function preview(DraftView $view, CarbonInterface $at): string
    {
        $contact = $view->contact;
        $figures = $view->figures;

        return $this->make($this->document(
            draft: true,
            number: null,
            seller: Seller::now(),
            billTo: ['name' => $contact?->name, 'address' => $contact?->address, 'email' => $contact?->email],
            issueDate: $view->issueDate,
            dueDate: $view->dueDate,
            termsDays: $view->termsDays,
            lines: array_map(static fn (array $line): array => [
                'description' => (string) $line['description'],
                'quantity' => $line['quantity'],
                'unit_price_minor' => $line['unit_price_minor'],
                'amount_minor' => $line['amount_minor'],
                'taxable' => $line['taxable'],
            ], $view->lines),
            subtotal: $figures->subtotalMinor,
            taxable: $figures->taxableMinor,
            tax: $figures->taxMinor,
            rateMillionths: $view->rate === null ? null : (int) $view->rate->rate_millionths,
            exempt: (bool) $contact?->tax_exempt,
            exemptNote: $contact?->tax_exempt_note,
            total: $figures->totalMinor,
            note: $view->draft->note,
        ), $at);
    }

    /**
     * The document as the template reads it: every figure already written as
     * text, so the template does no arithmetic.
     *
     * @param  array{name: string, address: string|null, phone: string|null, email: string|null}  $seller
     * @param  array{name: string|null, address: string|null, email: string|null}  $billTo
     * @param  list<array{description: string, quantity: string|null, unit_price_minor: int|null, amount_minor: int|null, taxable: bool}>  $lines
     * @return array<string, mixed>
     */
    public function document(
        bool $draft,
        ?string $number,
        array $seller,
        array $billTo,
        ?string $issueDate,
        ?string $dueDate,
        ?int $termsDays,
        array $lines,
        int $subtotal,
        int $taxable,
        int $tax,
        ?int $rateMillionths,
        bool $exempt,
        ?string $exemptNote,
        int $total,
        ?string $note,
    ): array {
        $taxRow = null;

        if ($exempt) {
            $taxRow = ['label' => 'Sales tax: exempt', 'amount' => self::amount(0)];
        } elseif ($taxable !== 0 && $rateMillionths !== null) {
            $taxRow = [
                'label' => sprintf('Sales tax %s%% on %s', InvoiceArithmetic::percent($rateMillionths), Money::ofMinor($taxable)->format()),
                'amount' => self::amount($tax),
            ];
        }

        $logo = $this->branding->logoContents();

        return [
            'title' => $draft ? 'Invoice draft preview' : "Invoice {$number}",
            'draft' => $draft,
            'number' => $number,
            'logo' => $logo === null ? null : 'data:image/png;base64,'.base64_encode($logo),
            'seller' => self::printedSeller($seller),
            'bill_to' => ['name' => $billTo['name'], 'address' => self::blankToNull($billTo['address']), 'email' => self::blankToNull($billTo['email'])],
            'issue_date' => $issueDate === null ? null : Dates::words($issueDate),
            'due_date' => $dueDate === null ? null : Dates::words($dueDate),
            'terms' => match (true) {
                $termsDays === null => null,
                $termsDays === 0 => 'Due on receipt',
                default => "Net {$termsDays}",
            },
            'lines' => array_map(static fn (array $line): array => [
                'description' => $line['description'],
                'quantity' => $line['quantity'] === null ? '' : InvoiceArithmetic::quantityText($line['quantity']),
                'unit_price' => $line['unit_price_minor'] === null ? '' : self::amount($line['unit_price_minor']),
                'amount' => $line['amount_minor'] === null ? '' : self::amount($line['amount_minor']),
                'taxable' => $line['taxable'],
            ], $lines),
            'subtotal' => self::amount($subtotal),
            'tax' => $taxRow,
            'total' => Money::ofMinor($total)->format(),
            'exempt_note' => $exempt ? (string) $exemptNote : null,
            'note' => self::blankToNull($note),
        ];
    }

    /**
     * An issued credit note's PDF (the approved pdf-credit-note sheet), from
     * the credit note and its lines as they are about to be written, the
     * invoice it is on, and what it applies to that invoice. Made once, by
     * CreditNotes::issue(), and stored; never made again.
     *
     * @param  iterable<CreditNoteLine>  $lines
     *
     * @throws PdfException
     */
    public function creditNote(CreditNote $creditNote, iterable $lines, Invoice $invoice, int $appliedMinor): string
    {
        $printed = [];

        foreach ($lines as $line) {
            $printed[] = [
                'description' => $line->description,
                'quantity' => $line->quantity,
                'unit_price_minor' => $line->unit_price_minor,
                'amount_minor' => $line->amount_minor,
                'taxable' => (bool) $line->taxable,
            ];
        }

        $document = $this->document(
            draft: false,
            number: $creditNote->number,
            seller: Seller::keptBy($creditNote),
            billTo: ['name' => $creditNote->bill_to_name, 'address' => $creditNote->bill_to_address, 'email' => $creditNote->bill_to_email],
            issueDate: Dates::plain((string) $creditNote->credit_date),
            dueDate: null,
            termsDays: null,
            lines: $printed,
            subtotal: $creditNote->subtotal_minor,
            taxable: $creditNote->taxable_minor,
            tax: $creditNote->tax_minor,
            rateMillionths: $creditNote->tax_rate_millionths,
            exempt: (bool) $creditNote->tax_exempt,
            exemptNote: $creditNote->tax_exempt_note,
            total: $creditNote->total_minor,
            note: null,
        );

        $total = Money::ofMinor($creditNote->total_minor)->format();
        $rest = $creditNote->total_minor - $appliedMinor;

        $document['title'] = "Credit note {$creditNote->number}";
        $document['on_invoice'] = sprintf('%s, %s', $invoice->number, Dates::words(Dates::plain((string) $invoice->issue_date)));
        $document['reason'] = $creditNote->reason;
        $document['applied'] = match (true) {
            $rest === 0 => "Applied to invoice {$invoice->number}: what is owed on it is lowered by {$total}.",
            $appliedMinor === 0 => "Nothing was owed on invoice {$invoice->number} on this date, so the whole {$total} is kept as the customer's credit.",
            default => sprintf('Applied to invoice %s: what is owed on it is lowered by %s. The rest, %s, is kept as the customer\'s credit.', $invoice->number, Money::ofMinor($appliedMinor)->format(), Money::ofMinor($rest)->format()),
        };

        return $this->make($document, $creditNote->issued_at, 'invoicing.pdf.credit-note');
    }

    /**
     * An issued estimate's PDF (the approved pdf-estimate sheet), from the
     * estimate and its lines as they are about to be written. Made once, by
     * App\Estimates\Estimates::issue(), and stored; never made again.
     *
     * @param  iterable<EstimateLine>  $lines
     *
     * @throws PdfException
     */
    public function estimate(Estimate $estimate, iterable $lines): string
    {
        $printed = [];

        foreach ($lines as $line) {
            $printed[] = [
                'description' => $line->description,
                'quantity' => $line->quantity,
                'unit_price_minor' => $line->unit_price_minor,
                'amount_minor' => $line->amount_minor,
                'taxable' => (bool) $line->taxable,
            ];
        }

        return $this->make(self::estimateSheet($this->document(
            draft: false,
            number: $estimate->number,
            seller: Seller::keptBy($estimate),
            billTo: ['name' => $estimate->to_name, 'address' => $estimate->to_address, 'email' => $estimate->to_email],
            issueDate: Dates::plain((string) $estimate->estimate_date),
            dueDate: null,
            termsDays: null,
            lines: $printed,
            subtotal: $estimate->subtotal_minor,
            taxable: $estimate->taxable_minor,
            tax: $estimate->tax_minor,
            rateMillionths: $estimate->tax_rate_millionths,
            exempt: (bool) $estimate->tax_exempt,
            exemptNote: $estimate->tax_exempt_note,
            total: $estimate->total_minor,
            note: null,
        ), $estimate->good_until === null ? null : Dates::plain((string) $estimate->good_until), $estimate->introduction, $estimate->notes, $estimate->terms), $estimate->issued_at, 'estimates.pdf.estimate');
    }

    /**
     * An estimate draft's preview: what it would look like issued now, marked
     * as a draft, with no number. Never stored.
     *
     * @throws PdfException
     */
    public function estimatePreview(EstimateDraftView $view, CarbonInterface $at): string
    {
        $contact = $view->contact;
        $figures = $view->figures;

        return $this->make(self::estimateSheet($this->document(
            draft: true,
            number: null,
            seller: Seller::now(),
            billTo: ['name' => $contact?->name, 'address' => $contact?->address, 'email' => $contact?->email],
            issueDate: $view->estimateDate,
            dueDate: null,
            termsDays: null,
            lines: array_map(static fn (array $line): array => ['description' => (string) $line['description']] + $line, $view->lines),
            subtotal: $figures->subtotalMinor,
            taxable: $figures->taxableMinor,
            tax: $figures->taxMinor,
            rateMillionths: $view->rate === null ? null : (int) $view->rate->rate_millionths,
            exempt: (bool) $contact?->tax_exempt,
            exemptNote: $contact?->tax_exempt_note,
            total: $figures->totalMinor,
            note: null,
        ), $view->goodUntil, $view->draft->introduction, $view->draft->notes, $view->draft->terms), $at, 'estimates.pdf.estimate');
    }

    /**
     * What an estimate's sheet has that an invoice's has not.
     *
     * @param  array<string, mixed>  $document  as document() gives it
     * @return array<string, mixed>
     */
    private static function estimateSheet(array $document, ?string $goodUntil, ?string $introduction, ?string $notes, ?string $terms): array
    {
        $taxed = $document['tax'] !== null && $document['exempt_note'] === null;

        return [
            'title' => $document['draft'] ? 'Estimate draft preview' : "Estimate {$document['number']}",
            'good_until' => $goodUntil === null ? null : Dates::words($goodUntil),
            'introduction' => self::blankToNull($introduction),
            'notes' => self::blankToNull($notes),
            'terms' => self::blankToNull($terms),
            // Only when sales tax is shown: an exempt contact's estimate, and one with no taxable line, promise none.
            'tax_sentence' => $taxed ? self::ESTIMATE_TAX_SENTENCE : null,
        ] + $document;
    }

    /**
     * A customer's statement (the approved pdf-statement sheet), from what
     * Statements::for() gives, made when asked and never stored. Its lines
     * run over as many pages as they need: the table's heading is printed
     * again on each page, and no line is split between two. Since it is made
     * when asked, it names the business as it is now and carries the default
     * note of Settings › Invoicing as it is now (how to pay).
     *
     * @param  array<string, mixed>  $statement  as Statements::for() gives it
     *
     * @throws PdfException
     */
    public function statement(array $statement, CarbonInterface $at): string
    {
        $seller = Seller::now();
        $before = Dates::addDays($statement['from'], -1);
        $rows = [[
            'date' => self::short($before),
            'document' => 'Balance brought forward',
            'charges' => '',
            'credits' => '',
            'balance' => self::bracketed($statement['balance_before_minor']),
        ]];

        foreach ($statement['lines'] as $line) {
            $rows[] = [
                'date' => self::short($line['date']),
                'document' => "{$line['what']}: {$line['document']}",
                'charges' => $line['charges_minor'] === 0 ? '' : Money::ofMinor($line['charges_minor'])->plain(),
                'credits' => $line['credits_minor'] === 0 ? '' : Money::ofMinor($line['credits_minor'])->plain(),
                'balance' => self::bracketed($line['balance_minor']),
            ];
        }

        $after = $statement['balance_after_minor'];
        $logo = $this->branding->logoContents();
        $document = [
            'title' => sprintf('Statement, %s, %s to %s', $statement['customer']['name'], Dates::words($statement['from']), Dates::words($statement['to'])),
            'logo' => $logo === null ? null : 'data:image/png;base64,'.base64_encode($logo),
            'seller' => self::printedSeller($seller),
            'bill_to' => ['name' => $statement['customer']['name'], 'address' => $statement['customer']['address']],
            'from' => Dates::words($statement['from']),
            'to' => Dates::words($statement['to']),
            'balances' => [
                ['on' => Dates::words($before), 'amount' => self::bracketed($statement['balance_before_minor'])],
                ['on' => Dates::words($statement['to']), 'amount' => self::bracketed($after)],
            ],
            'rows' => $rows,
            'amount_due' => Money::ofMinor(max($after, 0))->format(),
            'credit_held' => $after < 0 ? Money::ofMinor(-$after)->format() : null,
            'open_heading' => 'Open invoices on '.Dates::words($statement['to']),
            'open' => array_map(static fn (array $invoice): array => [
                'invoice' => $invoice['carried_in'] ? "Invoice {$invoice['number']}" : $invoice['number'],
                'due' => self::short($invoice['due_date']),
                'days' => $invoice['days_past_due'] === 0 ? 'Not yet due' : (string) $invoice['days_past_due'],
                'open' => Money::ofMinor($invoice['open_minor'])->plain(),
            ], $statement['open_invoices']),
            'note' => self::blankToNull(app(InvoicingSettings::class)->note()),
            'made_on' => Dates::words(Clock::local($at)->format('Y-m-d')),
        ];

        return $this->make($document, $at, 'invoicing.pdf.statement');
    }

    /**
     * A payment's receipt (the approved pdf-receipt sheet), from what
     * PaymentReceipts::for() gives, made when asked and never stored. A void
     * payment's receipt says it is void, when, and why.
     *
     * @param  array<string, mixed>  $receipt  as PaymentReceipts::for() gives it
     *
     * @throws PdfException
     */
    public function receipt(array $receipt, CarbonInterface $at): string
    {
        $seller = Seller::now();
        $logo = $this->branding->logoContents();
        $document = [
            'title' => "Receipt, {$receipt['label']}",
            'label' => $receipt['label'],
            'logo' => $logo === null ? null : 'data:image/png;base64,'.base64_encode($logo),
            'seller' => ['name' => (string) $seller['name'], 'address' => self::blankToNull($seller['address'])],
            'from' => ['name' => $receipt['customer']['name'], 'address' => $receipt['customer']['address']],
            'date' => Dates::words($receipt['date']),
            'method' => $receipt['method_and_reference'],
            'amount' => Money::ofMinor($receipt['amount_minor'])->format(),
            'applied' => array_map(static fn (array $row): array => ['invoice' => $row['label'], 'amount' => Money::ofMinor($row['amount_minor'])->plain()], $receipt['applied']),
            'kept_as_credit' => $receipt['kept_as_credit_minor'] === 0 ? null : Money::ofMinor($receipt['kept_as_credit_minor'])->format(),
            'void' => $receipt['void'] === null ? null : sprintf('Void. This payment was voided on %s: %s', Dates::words($receipt['void']['date']), rtrim($receipt['void']['reason'], '.').'. It paid nothing and holds no credit from that date.'),
            'made_on' => Dates::words(Clock::local($at)->format('Y-m-d')),
        ];

        return $this->make($document, $at, 'invoicing.pdf.receipt');
    }

    /** "Feb 3, 2027": a date in a statement's column. */
    private static function short(string $date): string
    {
        return Dates::parse($date)->format('M j, Y');
    }

    /** "1,030.34", or "(600.00)" for a balance below zero (credit held). */
    private static function bracketed(int $minor): string
    {
        $plain = Money::ofMinor(abs($minor))->plain();

        return $minor < 0 ? "({$plain})" : $plain;
    }

    /**
     * The template made into a PDF.
     *
     * @param  array<string, mixed>  $document
     *
     * @throws PdfException
     */
    private function make(array $document, CarbonInterface $at, string $view = 'invoicing.pdf.invoice'): string
    {
        $html = view($view, ['doc' => $document])->render();
        $contact = ($document['seller']['phone'] ?? $document['seller']['email'] ?? null) !== null;
        $pdf = $this->render($html, self::styles(1, $contact), $at);
        $pages = self::pageCount($pdf);

        if ($pages > 1) {
            $pdf = $this->render($html, self::styles($pages, $contact), $at);
        }

        return PdfLanguage::add($pdf, self::LANGUAGE);
    }

    /**
     * One call of the shared renderer. A test replaces this to make a render fail.
     *
     * @throws PdfException
     */
    protected function render(string $html, string $css, CarbonInterface $at): string
    {
        $this->renders++;

        return (new PdfRenderer)->render($html, $css, PdfRenderer::DEFAULT_PAPER, PdfRenderer::DEFAULT_ORIENTATION, $at);
    }

    /** The print styles (resources/pdf/invoice.css), with the page count each page's footer gives; with those of the business's phone and email when one is printed. */
    private static function styles(int $pages, bool $contact): string
    {
        $styles = str_replace('{pages}', (string) $pages, (string) file_get_contents(resource_path('pdf/invoice.css')));

        return $contact ? $styles.(string) file_get_contents(resource_path('pdf/seller-contact.css')) : $styles;
    }

    /** How many pages a PDF has, counted from its page objects. */
    public static function pageCount(string $pdf): int
    {
        return max(1, (int) preg_match_all('~/Type\s*/Page(?![a-zA-Z])~', $pdf));
    }

    /** "1,284.57", or "−60.00" below zero: an amount in a column, with no symbol. */
    private static function amount(int $minor): string
    {
        $money = Money::ofMinor($minor);

        return ($money->isNegative() ? Money::MINUS : '').$money->plain();
    }

    /**
     * @param  array{name: string, address: string|null, phone: string|null, email: string|null}  $seller
     * @return array{name: string, address: string|null, phone: string|null, email: string|null}
     */
    private static function printedSeller(array $seller): array
    {
        return ['name' => $seller['name'], 'address' => self::blankToNull($seller['address']), 'phone' => self::blankToNull($seller['phone']), 'email' => self::blankToNull($seller['email'])];
    }

    private static function blankToNull(?string $text): ?string
    {
        return $text === null || trim($text) === '' ? null : trim($text);
    }
}
