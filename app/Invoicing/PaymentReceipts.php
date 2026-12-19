<?php

namespace App\Invoicing;

use App\Ledger\Dates;
use App\Models\Contact;
use App\Models\CustomerPayment;
use App\Models\Invoice;
use App\Models\InvoiceApplication;
use App\Models\LedgerEntry;

/**
 * A payment's receipt (the invoicing plan's sections H and I; the approved
 * pdf-receipt sheet), as plain figures: "Payment N", who paid, the date, the
 * method and reference as one phrase ("check 2231"), the amount, each invoice
 * the payment paid when it was recorded and how much, and what was kept as
 * credit. A void payment's receipt says so, with the void's date, its reason
 * and its entry.
 *
 * What the payment paid "when it was recorded" is what it applied on its own
 * date, net of any release dated that day; credit the payment left and that
 * was applied later is a credit application of its own, not part of this
 * receipt. Its void releases what it applied, on the void's date, so the
 * applied rows a void receipt shows are still the ones the payment made.
 *
 * Made when asked and never stored; it reads the payment, its applications
 * and its void in a few queries.
 */
final class PaymentReceipts
{
    public function __construct(private readonly Settlements $settlements) {}

    /**
     * @return array{
     *     payment_id: int, label: string, customer: array{contact_id: int, name: string, address: string|null},
     *     date: string, amount_minor: int, method: string, reference: string|null, method_and_reference: string,
     *     applied: list<array{invoice_id: int, number: string, label: string, carried_in: bool, amount_minor: int}>,
     *     applied_minor: int, kept_as_credit_minor: int,
     *     void: array{date: string, reason: string, entry: string|null}|null,
     * }
     */
    public function for(int $paymentId): array
    {
        $payment = CustomerPayment::query()->findOrFail($paymentId);
        $contact = Contact::query()->findOrFail($payment->contact_id);
        $date = Dates::plain((string) $payment->payment_date);
        $sums = InvoiceApplication::query()->toBase()
            ->where('from_type', InvoiceApplication::FROM_PAYMENT)
            ->where('from_id', $payment->id)
            ->where('applied_date', $date)
            ->groupBy('invoice_id')
            ->select('invoice_id')
            ->selectRaw('SUM(amount_minor) AS amount')
            ->get();
        $amounts = [];

        foreach ($sums as $row) {
            if ((int) $row->amount !== 0) {
                $amounts[(int) $row->invoice_id] = (int) $row->amount;
            }
        }

        $applied = [];

        foreach (Invoice::query()->whereIn('id', array_keys($amounts) ?: [0])->orderBy('issue_date')->orderBy('id')->get(['id', 'kind', 'number']) as $invoice) {
            $applied[] = [
                'invoice_id' => $invoice->id,
                'number' => $invoice->number,
                'label' => self::invoiceLabel($invoice),
                'carried_in' => $invoice->kind === Invoice::KIND_CARRIED_IN,
                'amount_minor' => $amounts[$invoice->id],
            ];
        }

        $void = $this->settlements->voidOf(DocumentVoids::CUSTOMER_PAYMENT, $payment->id);
        $appliedMinor = array_sum(array_column($applied, 'amount_minor'));

        return [
            'payment_id' => $payment->id,
            'label' => "Payment {$payment->id}",
            'customer' => ['contact_id' => $contact->id, 'name' => $contact->name, 'address' => $contact->address === null || trim($contact->address) === '' ? null : trim($contact->address)],
            'date' => $date,
            'amount_minor' => $payment->amount_minor,
            'method' => $payment->method,
            'reference' => $payment->reference,
            'method_and_reference' => substr(SettlementForms::methodAndReference($payment->method, $payment->reference), 2),
            'applied' => $applied,
            'applied_minor' => $appliedMinor,
            'kept_as_credit_minor' => $payment->amount_minor - $appliedMinor,
            'void' => $void === null ? null : [
                'date' => Dates::plain((string) $void->void_date),
                'reason' => $void->reason,
                'entry' => LedgerEntry::query()->whereKey($void->reversal_entry_id)->value('number'),
            ],
        ];
    }

    /** How a receipt or a list names an invoice: its number, and "Invoice 1041" for one carried in under its old number. */
    public static function invoiceLabel(Invoice $invoice): string
    {
        return $invoice->kind === Invoice::KIND_CARRIED_IN ? "Invoice {$invoice->number}" : $invoice->number;
    }
}
