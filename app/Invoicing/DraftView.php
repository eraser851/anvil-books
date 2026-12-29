<?php

namespace App\Invoicing;

use App\Ledger\Refusal;
use App\Models\Contact;
use App\Models\InvoiceDraft;
use App\Models\SalesTaxRate;

/**
 * An invoice draft as the server reads it (InvoiceDrafts::view()): its
 * customer, its lines, the terms and due date worked out from them, the sales
 * tax rate in force on its issue date, its figures (section E; never a figure
 * the browser computed) and every reason issuing it now would be refused.
 * Issuing reads the same view, inside its transaction.
 *
 * makesCustomer says that issuing it makes its contact a customer: the draft
 * was copied from an estimate of a contact who is not one yet. It is false for
 * every other draft.
 *
 * A line is ['line_no' => int, 'item_id' => ?int, 'description' => ?string,
 * 'quantity' => ?string ("2.2500"), 'unit_price_minor' => ?int,
 * 'account_id' => ?int, 'taxable' => bool, 'amount_minor' => ?int].
 */
final readonly class DraftView
{
    /**
     * @param  list<array{line_no: int, item_id: int|null, description: string|null, quantity: string|null, unit_price_minor: int|null, account_id: int|null, taxable: bool, amount_minor: int|null}>  $lines
     * @param  list<Refusal>  $refusals
     */
    public function __construct(
        public InvoiceDraft $draft,
        public ?Contact $contact,
        public array $lines,
        public ?string $issueDate,
        public ?int $termsDays,
        public ?string $dueDate,
        public ?SalesTaxRate $rate,
        public InvoiceFigures $figures,
        public array $refusals,
        public bool $makesCustomer = false,
    ) {}

    /** Whether issuing it now would go ahead. */
    public function canIssue(): bool
    {
        return $this->refusals === [];
    }
}
