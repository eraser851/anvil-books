<?php

namespace App\Http\Sales;

use App\Invoicing\DocumentVoids;
use App\Invoicing\Settlements;
use App\Ledger\Dates;
use App\Models\Contact;
use App\Models\CreditNote;
use App\Models\CustomerPayment;
use App\Models\CustomerRefund;
use App\Models\Invoice;
use App\Models\InvoiceApplication;
use App\Models\LedgerAccount;
use App\Models\WriteOff;

/**
 * The document a void form is about (mockups/books-0.7: invoice-void-form,
 * invoice-void-copy, payment-void-form; the void of a credit note or a refund
 * and the undo of a write-off are drawn the same way, NOTES.md section 5): its
 * words, its facts, its date and entry, where it lives, and what the void
 * would do to the customer's credit or balance on a date, read from
 * Settlements. The void itself is DocumentVoids'.
 */
final class VoidSubject
{
    /**
     * @param  list<array{0: string, 1: string, 2: string|null}>  $facts  term, words, date or null
     */
    private function __construct(
        public readonly string $type,
        public readonly int $id,
        public readonly string $name,
        public readonly string $title,
        public readonly string $button,
        public readonly string $eyebrow,
        public readonly string $lead,
        public readonly array $facts,
        public readonly string $date,
        public readonly int $entryId,
        public readonly int $contactId,
        public readonly string $customer,
        public readonly string $page,
        public readonly string $form,
        public readonly string $store,
        public readonly bool $copies,
        public readonly string $notDone,
        public readonly string $done,
        public readonly string $undo,
    ) {}

    public static function invoice(Invoice $invoice, int $open): self
    {
        $date = Dates::plain((string) $invoice->issue_date);

        return new self(
            DocumentVoids::INVOICE, $invoice->id, $invoice->number, "Void {$invoice->number}", "Void {$invoice->number}", "Invoice {$invoice->number}",
            "A void cancels an issued invoice as if it had not been issued, by an entry that turns its lines around. {$invoice->number} keeps its number and its PDF.",
            [['Customer', $invoice->bill_to_name, null], ['Issue date', Dates::words($date), $date], ['Total', Settling::words($invoice->total_minor), null], ['Open balance', Settling::words($open), null]],
            $date, (int) $invoice->entry_id, $invoice->contact_id, $invoice->bill_to_name,
            route('sales.invoice', $invoice), route('sales.invoice.void', $invoice), route('sales.invoice.void.store', $invoice),
            $invoice->kind === Invoice::KIND_INVOICE, "{$invoice->number} wasn't voided.", "{$invoice->number} was voided", 'void',
        );
    }

    public static function creditNote(CreditNote $note): self
    {
        $date = Dates::plain((string) $note->credit_date);
        $invoice = $note->invoice_id === null ? null : Invoice::query()->find($note->invoice_id, ['id', 'number']);

        return new self(
            DocumentVoids::CREDIT_NOTE, $note->id, $note->number, "Void {$note->number}", "Void {$note->number}", "Credit note {$note->number}",
            "A void cancels a credit note by an entry that turns its lines around, and takes its credit off the invoices it paid. {$note->number} keeps its number and its PDF.",
            array_values(array_filter([['Customer', $note->bill_to_name, null], $invoice === null ? null : ['On invoice', $invoice->number, null], ['Date', Dates::words($date), $date], ['Total credit', Settling::words($note->total_minor), null]])),
            $date, (int) $note->entry_id, $note->contact_id, $note->bill_to_name,
            route('sales.credit-note', $note), route('sales.credit-note.void', $note), route('sales.credit-note.void.store', $note),
            false, "{$note->number} wasn't voided.", "{$note->number} was voided", 'void',
        );
    }

    public static function payment(CustomerPayment $payment): self
    {
        $date = Dates::plain((string) $payment->payment_date);
        $customer = (string) Contact::query()->whereKey($payment->contact_id)->value('name');

        return new self(
            DocumentVoids::CUSTOMER_PAYMENT, $payment->id, "payment {$payment->id}", "Void payment {$payment->id}", "Void payment {$payment->id}", "Payment from {$customer}",
            'A void turns the payment\'s entry around on its own date and releases what it paid. The payment stays listed, marked void.',
            [['Customer', $customer, null], ['Date received', Dates::words($date), $date], ['Amount', Settling::words($payment->amount_minor), null], ['Method', Settling::method($payment->method, $payment->reference), null]],
            $date, $payment->entry_id, $payment->contact_id, $customer,
            route('sales.payment', $payment), route('sales.payment.void', $payment), route('sales.payment.void.store', $payment),
            false, "Payment {$payment->id} wasn't voided.", "Payment {$payment->id} was voided", 'void',
        );
    }

    public static function refund(CustomerRefund $refund): self
    {
        $date = Dates::plain((string) $refund->refund_date);
        $customer = (string) Contact::query()->whereKey($refund->contact_id)->value('name');

        return new self(
            DocumentVoids::CUSTOMER_REFUND, $refund->id, "refund {$refund->id}", "Void refund {$refund->id}", "Void refund {$refund->id}", "Refund to {$customer}",
            'A void turns the refund\'s entry around: from the void\'s date the credit it paid back is the customer\'s again. The refund stays listed, marked void.',
            [['Customer', $customer, null], ['Date', Dates::words($date), $date], ['Amount', Settling::words($refund->amount_minor), null], ['Method', Settling::method($refund->method, $refund->reference), null]],
            $date, $refund->entry_id, $refund->contact_id, $customer,
            route('sales.refund', $refund), route('sales.refund.void', $refund), route('sales.refund.void.store', $refund),
            false, "Refund {$refund->id} wasn't voided.", "Refund {$refund->id} was voided", 'void',
        );
    }

    public static function writeOff(WriteOff $writeOff): self
    {
        $date = Dates::plain((string) $writeOff->write_off_date);
        $invoice = Invoice::query()->findOrFail($writeOff->invoice_id);
        $account = LedgerAccount::query()->find($writeOff->account_id);

        return new self(
            DocumentVoids::WRITE_OFF, $writeOff->id, "the write-off of {$invoice->number}", "Undo the write-off of {$invoice->number}", 'Undo the write-off', "Invoice {$invoice->number}",
            "Undoing a write-off turns its entry around, so {$invoice->number} is owed again from the undo's date and takes payments, credit, a credit note or a void.",
            array_values(array_filter([['Customer', $invoice->bill_to_name, null], ['Written off', Dates::words($date), $date], ['Amount', Settling::words($writeOff->amount_minor), null], $account === null ? null : ['To', "{$account->code} {$account->name}", null]])),
            $date, $writeOff->entry_id, $invoice->contact_id, $invoice->bill_to_name,
            route('sales.invoice', $invoice), route('sales.write-off.undo', $writeOff), route('sales.write-off.undo.store', $writeOff),
            false, 'The write-off wasn\'t undone.', "The write-off of {$invoice->number} was undone", 'undo',
        );
    }

    /**
     * What the void does to the customer's credit or balance, on a date: the
     * figures under the form (mockups/books-0.7, invoice-void-form and
     * payment-void-form).
     *
     * @return list<array{0: string, 1: int, 2: bool}> term, cents, whether it is the total
     */
    public function figures(Settlements $settlements, string $date): array
    {
        $now = $settlements->creditOn($this->contactId, $date);
        $credit = "{$this->customer}'s credit";

        switch ($this->type) {
            case DocumentVoids::INVOICE:
                $rows = [];
                $released = 0;
                $paid = [];

                foreach ($settlements->applicationsTo($this->id) as $application) {
                    if ($application->from_type !== InvoiceApplication::FROM_WRITE_OFF && Dates::plain((string) $application->applied_date) <= $date) {
                        $key = $application->from_type.' '.$application->from_id;
                        $paid[$key] = ($paid[$key] ?? 0) + $application->amount_minor;
                    }
                }

                foreach ($paid as $key => $amount) {
                    if ($amount > 0) {
                        [$fromType, $fromId] = explode(' ', $key);
                        $rows[] = [self::sourceName($fromType, (int) $fromId).' paid on it', $amount, false];
                        $released += $amount;
                    }
                }

                if ($rows === []) {
                    return [["{$credit} now", $now, false], ["{$credit} after the void (nothing paid on it is released)", $now, true]];
                }

                return [...$rows, ["Released as {$credit}", $released, false], ['Their credit after the void', $now + $released, true]];
            case DocumentVoids::CREDIT_NOTE:
                $note = CreditNote::query()->findOrFail($this->id);
                $applied = $settlements->appliedFrom(InvoiceApplication::FROM_CREDIT_NOTE, $this->id, $date);

                return [["{$credit} now", $now, false], ['Taken off the invoice, owed again', $applied, false], ['Their credit after the void', $now - ($note->total_minor - $applied), true]];
            case DocumentVoids::CUSTOMER_PAYMENT:
                $payment = CustomerPayment::query()->findOrFail($this->id);
                $applied = $settlements->appliedFrom(InvoiceApplication::FROM_PAYMENT, $this->id, $date);

                return [["{$credit} now", $now, false], ['Released from invoices, owed again', $applied, false], ['Their credit after the void', $now - ($payment->amount_minor - $applied), true]];
            case DocumentVoids::CUSTOMER_REFUND:
                $refund = CustomerRefund::query()->findOrFail($this->id);

                return [["{$credit} now", $now, false], ['Their credit after the void', $now + $refund->amount_minor, true]];
            default:
                $writeOff = WriteOff::query()->findOrFail($this->id);

                return [['Owed again on the invoice after the undo', $writeOff->amount_minor, true]];
        }
    }

    /** "Payment 3", "Credit note CN-0001", "Carried-in credit CI-0001". */
    public static function sourceName(string $fromType, int $fromId): string
    {
        if ($fromType === InvoiceApplication::FROM_PAYMENT) {
            return "Payment {$fromId}";
        }

        $note = CreditNote::query()->find($fromId, ['kind', 'number']);

        return ($note?->kind === CreditNote::KIND_CARRIED_IN ? 'Carried-in credit ' : 'Credit note ').(string) $note?->number;
    }
}
