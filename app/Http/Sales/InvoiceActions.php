<?php

namespace App\Http\Sales;

use App\Invoicing\CreditApplications;
use App\Invoicing\CreditNotes;
use App\Invoicing\DocumentVoids;
use App\Invoicing\SettlementForms;
use App\Invoicing\Settlements;
use App\Invoicing\WriteOffs;
use App\Ledger\Dates;
use App\Ledger\Refusal;
use App\Models\Contact;
use App\Models\Invoice;

/**
 * What an issued invoice's page offers next (mockups/books-0.7, invoice-issued:
 * "Paying, crediting, correcting"): Record a payment and Apply credit, Credit
 * note, Void and Void and copy, Write off, each allowed or refused on the date
 * with the services' own sentences (DocumentVoids::refusals,
 * CreditNotes::refusalsOn, WriteOffs::refusalsOn,
 * CreditApplications::overCredit, SettlementForms). Reads only.
 */
final class InvoiceActions
{
    public function __construct(
        private readonly Settlements $settlements,
        private readonly SettlementForms $forms,
        private readonly CreditApplications $credit,
        private readonly CreditNotes $creditNotes,
        private readonly WriteOffs $writeOffs,
        private readonly DocumentVoids $voids,
    ) {}

    /**
     * @return array<string, list<Refusal>> pay, apply, credit_note, void, write_off: the refusals, empty when allowed
     */
    public function on(Invoice $invoice, string $date): array
    {
        $contact = Contact::query()->find($invoice->contact_id);
        $settling = [...$this->forms->customer($contact), ...$this->forms->dates($date, 'a payment')];
        $standing = [];
        $void = $this->settlements->voidOf(DocumentVoids::INVOICE, $invoice->id);
        $writeOff = $this->settlements->standingWriteOff($invoice->id);

        if ($void !== null) {
            $standing[] = Refusal::of('invoice_void', sprintf('%s was voided on %s, so it takes no payment or credit.', $invoice->number, Dates::words(Dates::plain((string) $void->void_date))));
        } elseif ($writeOff !== null) {
            $standing[] = Refusal::of('write_off_stands', sprintf('A write-off of %s stands (%s), so it takes no payment or credit. Undo the write-off first.', $invoice->number, Dates::words(Dates::plain((string) $writeOff->write_off_date))));
        }

        $open = $this->settlements->lowestOpenBalanceFrom($invoice, $date);
        $nothingOpen = $standing === [] && $open <= 0 ? [Refusal::of('nothing_open', sprintf('%s has nothing open on %s: it is paid.', $invoice->number, Dates::words($date)))] : [];
        $apply = [...$standing, ...$nothingOpen];

        if ($apply === [] && $contact !== null) {
            $credit = $this->settlements->lowestCreditFrom($contact->id, $date);

            if ($credit <= 0) {
                // No credit at all: said as the Apply credit page says it, not as "$0.01 is $0.01 more".
                $apply[] = Refusal::of('no_credit', sprintf('%s has no credit on %s.', $contact->name, Dates::words($date)));
            } else {
                [$over] = $this->credit->overCredit($contact, $date, [[$invoice->id, min($credit, $open)]]);

                if ($over !== null) {
                    $apply[] = $over;
                }
            }
        }

        return [
            'pay' => [...$standing, ...$nothingOpen, ...$settling],
            'apply' => [...$apply, ...($contact === null ? [] : $this->forms->dates($date, 'credit'))],
            'credit_note' => $this->creditNotes->refusalsOn($invoice, $date),
            'void' => $this->voids->refusals(DocumentVoids::INVOICE, $invoice->id, $date),
            'write_off' => $this->writeOffs->refusalsOn($invoice, $date),
        ];
    }
}
