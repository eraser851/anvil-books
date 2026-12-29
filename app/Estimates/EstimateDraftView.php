<?php

namespace App\Estimates;

use App\Invoicing\InvoiceFigures;
use App\Ledger\Refusal;
use App\Models\Contact;
use App\Models\EstimateDraft;
use App\Models\SalesTaxRate;

/**
 * An estimate draft as the server reads it (EstimateDrafts::view()): its
 * contact, its lines, the sales tax rate in force on the estimate's own date,
 * its figures (App\Invoicing\InvoiceArithmetic; never a figure the browser
 * computed) and every reason issuing it now would be refused. Issuing reads
 * the same view, inside its transaction.
 *
 * A line is as App\Invoicing\DraftView's.
 */
final readonly class EstimateDraftView
{
    /**
     * @param  list<array{line_no: int, item_id: int|null, description: string|null, quantity: string|null, unit_price_minor: int|null, account_id: int|null, taxable: bool, amount_minor: int|null}>  $lines
     * @param  list<Refusal>  $refusals
     */
    public function __construct(
        public EstimateDraft $draft,
        public ?Contact $contact,
        public array $lines,
        public ?string $estimateDate,
        public ?string $goodUntil,
        public ?SalesTaxRate $rate,
        public InvoiceFigures $figures,
        public array $refusals,
    ) {}

    /** Whether issuing it now would go ahead. */
    public function canIssue(): bool
    {
        return $this->refusals === [];
    }
}
