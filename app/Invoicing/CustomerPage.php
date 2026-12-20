<?php

namespace App\Invoicing;

use App\Ledger\Dates;
use App\Ledger\Reasons;
use App\Ledger\Refusal;
use App\Models\Contact;
use App\Models\CreditNote;
use App\Models\CustomerPayment;
use App\Models\CustomerRefund;
use App\Models\DocumentVoid;
use App\Models\Invoice;
use App\Models\InvoiceApplication;

/**
 * The figures behind a customer's page (the approved customer sheets), on a
 * date, as plain values a page prints without arithmetic:
 *
 *  - owed: the open balances of the customer's invoices on the date (not
 *    less its credit; the aging's total is that);
 *  - overdue: the part of it on invoices past their due date (due today is
 *    not overdue), and how many;
 *  - credit: paid in (payments, credit notes, carried-in credits) and not yet
 *    applied or refunded;
 *  - oldest due: the earliest due date among the open invoices, or null
 *    ("Nothing open");
 *  - the lists: the open invoices; the latest invoices, payments, credit
 *    notes and refunds (LIST_LIMIT of each, newest first), each row with its
 *    figures on the date and the actions it allows;
 *  - the page's own actions: New invoice, Record a payment, Apply credit,
 *    Refund credit.
 *
 * An action is allowed when the service that does it would not refuse it on
 * the date (whatever the form still asks for: a reason, an amount, an
 * account); otherwise it carries that service's own refusals, sentences and
 * all. Nothing is written and nothing is locked to find out.
 *
 * Queries: the figures and the open invoices in a fixed number of queries
 * (Receivables and Settlements' grouped reads); each listed row's actions are
 * asked of their services, so the cost grows with the rows listed (at most
 * the open invoices and LIST_LIMIT of each list), never with the customer's
 * whole history. A page that does not draw the rows' actions (the customer's
 * own page: each row links to its document, whose page offers them) asks
 * on() without them, and then the whole page is a fixed number of queries.
 */
final class CustomerPage
{
    /** How many of each kind of document the page lists, newest first. */
    public const LIST_LIMIT = 20;

    /** Apply credit with no open invoice to apply it to: the page's own reason (no service is asked; there is nothing to ask it about). */
    public const NO_OPEN_INVOICE = Reasons::NO_OPEN_INVOICE;

    public function __construct(
        private readonly Receivables $receivables,
        private readonly Settlements $settlements,
        private readonly DocumentVoids $voids,
        private readonly CreditNotes $creditNotes,
        private readonly WriteOffs $writeOffs,
        private readonly SettlementForms $forms,
        private readonly CreditApplications $creditApplications,
        private readonly CustomerRefunds $refunds,
    ) {}

    /**
     * @return array{
     *     customer: array{contact_id: int, name: string, retired: bool, tax_exempt: bool, tax_exempt_note: string|null},
     *     date: string,
     *     owed_minor: int, overdue_minor: int, overdue_count: int, credit_minor: int, oldest_due: string|null,
     *     open_invoices: list<array<string, mixed>>,
     *     invoices: list<array<string, mixed>>,
     *     payments: list<array<string, mixed>>,
     *     credit_notes: list<array<string, mixed>>,
     *     refunds: list<array<string, mixed>>,
     *     actions: array<string, array{allowed: bool, refusals: list<Refusal>}>,
     * }
     */
    public function on(int $contactId, string $date, bool $rowActions = true): array
    {
        Dates::require($date);
        $contact = Contact::query()->findOrFail($contactId);
        $all = $this->receivables->invoicesOn($date, $contactId);
        $open = array_values(array_filter($all, static fn (array $invoice): bool => $invoice['open_minor'] !== 0));
        $overdue = array_values(array_filter($open, static fn (array $invoice): bool => $invoice['days_past_due'] > 0));
        $credit = $this->settlements->creditsOn($date, [$contactId])[$contactId] ?? 0;
        $dues = array_column($open, 'due_date');
        sort($dues);

        $latest = $all;
        usort($latest, static fn (array $a, array $b): int => [$b['issue_date'], $b['invoice_id']] <=> [$a['issue_date'], $a['invoice_id']]);
        $latest = array_slice($latest, 0, self::LIST_LIMIT);
        $withActions = fn (array $invoice): array => $invoice + ['label' => $invoice['carried_in'] ? "Invoice {$invoice['number']}" : $invoice['number'], 'actions' => $rowActions ? $this->invoiceActions($invoice, $date) : []];

        return [
            'customer' => ['contact_id' => $contact->id, 'name' => $contact->name, 'retired' => $contact->retired_at !== null, 'tax_exempt' => (bool) $contact->tax_exempt, 'tax_exempt_note' => $contact->tax_exempt_note],
            'date' => $date,
            'owed_minor' => array_sum(array_column($open, 'open_minor')),
            'overdue_minor' => array_sum(array_column($overdue, 'open_minor')),
            'overdue_count' => count($overdue),
            'credit_minor' => $credit,
            'oldest_due' => $dues[0] ?? null,
            'open_invoices' => array_map($withActions, $open),
            'invoices' => array_map($withActions, $latest),
            'payments' => $this->payments($contactId, $date, $rowActions),
            'credit_notes' => $this->creditNotesOf($contactId, $date, $rowActions),
            'refunds' => $this->refundsOf($contactId, $date, $rowActions),
            'actions' => $this->pageActions($contact, $date, $open, $credit),
        ];
    }

    /**
     * What an invoice row allows on the date: Void, Credit note, Write off.
     * A carried-in invoice is settled, never voided or credited, so its own
     * refusals say so.
     *
     * @param  array<string, mixed>  $invoice  as Receivables::invoicesOn() gives it
     * @return array<string, array{allowed: bool, refusals: list<Refusal>}>
     */
    private function invoiceActions(array $invoice, string $date): array
    {
        $model = Invoice::query()->findOrFail($invoice['invoice_id']);

        return [
            'void' => self::action($this->voids->refusals(DocumentVoids::INVOICE, $model->id, $date)),
            'credit_note' => self::action($this->creditNotes->refusalsOn($model, $date)),
            'write_off' => self::action($this->writeOffs->refusalsOn($model, $date)),
        ];
    }

    /** @return list<array<string, mixed>> the latest payments, newest first, each with what it paid and kept as credit, and its actions */
    private function payments(int $contactId, string $date, bool $rowActions): array
    {
        $payments = CustomerPayment::query()->where('contact_id', $contactId)->where('payment_date', '<=', $date)
            ->orderByDesc('payment_date')->orderByDesc('id')->limit(self::LIST_LIMIT)->get(['id', 'payment_date', 'amount_minor', 'method', 'reference']);
        $applied = $this->appliedOnTheirDates(InvoiceApplication::FROM_PAYMENT, $payments->mapWithKeys(static fn (CustomerPayment $payment): array => [$payment->id => Dates::plain((string) $payment->payment_date)])->all());
        $voids = $this->voidDates(DocumentVoids::CUSTOMER_PAYMENT, $payments->pluck('id')->all(), $date);

        return $payments->map(fn (CustomerPayment $payment): array => [
            'payment_id' => $payment->id,
            'label' => "Payment {$payment->id}",
            'date' => Dates::plain((string) $payment->payment_date),
            'method_and_reference' => substr(SettlementForms::methodAndReference($payment->method, $payment->reference), 2),
            'amount_minor' => $payment->amount_minor,
            'kept_as_credit' => $payment->amount_minor - ($applied[$payment->id] ?? 0) > 0,
            'void_date' => $voids[$payment->id] ?? null,
            'actions' => $rowActions ? [
                'receipt' => self::action([]),
                'void' => self::action($this->voids->refusals(DocumentVoids::CUSTOMER_PAYMENT, $payment->id, $date)),
            ] : [],
        ])->values()->all();
    }

    /** @return list<array<string, mixed>> the latest credit notes (issued and carried in), newest first, with their actions */
    private function creditNotesOf(int $contactId, string $date, bool $rowActions): array
    {
        $notes = CreditNote::query()->where('contact_id', $contactId)->where('credit_date', '<=', $date)
            ->orderByDesc('credit_date')->orderByDesc('id')->limit(self::LIST_LIMIT)->get(['id', 'kind', 'number', 'invoice_id', 'credit_date', 'total_minor']);
        $numbers = Invoice::query()->whereIn('id', $notes->pluck('invoice_id')->filter()->all() ?: [0])->pluck('number', 'id')->all();
        $voids = $this->voidDates(DocumentVoids::CREDIT_NOTE, $notes->pluck('id')->all(), $date);

        return $notes->map(fn (CreditNote $note): array => [
            'credit_note_id' => $note->id,
            'number' => $note->number,
            'carried_in' => $note->kind === CreditNote::KIND_CARRIED_IN,
            'invoice' => $note->invoice_id === null ? null : ($numbers[$note->invoice_id] ?? null),
            'date' => Dates::plain((string) $note->credit_date),
            'total_minor' => $note->total_minor,
            'void_date' => $voids[$note->id] ?? null,
            'actions' => $rowActions ? ['void' => self::action($this->voids->refusals(DocumentVoids::CREDIT_NOTE, $note->id, $date))] : [],
        ])->values()->all();
    }

    /** @return list<array<string, mixed>> the latest refunds, newest first, with their actions */
    private function refundsOf(int $contactId, string $date, bool $rowActions): array
    {
        $refunds = CustomerRefund::query()->where('contact_id', $contactId)->where('refund_date', '<=', $date)
            ->orderByDesc('refund_date')->orderByDesc('id')->limit(self::LIST_LIMIT)->get(['id', 'refund_date', 'amount_minor', 'method', 'reference']);
        $voids = $this->voidDates(DocumentVoids::CUSTOMER_REFUND, $refunds->pluck('id')->all(), $date);

        return $refunds->map(fn (CustomerRefund $refund): array => [
            'refund_id' => $refund->id,
            'label' => "Refund {$refund->id}",
            'date' => Dates::plain((string) $refund->refund_date),
            'method_and_reference' => substr(SettlementForms::methodAndReference($refund->method, $refund->reference), 2),
            'amount_minor' => $refund->amount_minor,
            'void_date' => $voids[$refund->id] ?? null,
            'actions' => $rowActions ? ['void' => self::action($this->voids->refusals(DocumentVoids::CUSTOMER_REFUND, $refund->id, $date))] : [],
        ])->values()->all();
    }

    /**
     * The page's own actions on the date. Apply credit needs an open invoice
     * and credit; Refund credit needs credit. Both are asked of their
     * services with the most the form could ask (all the credit, or a cent
     * when there is none), so the sentence is the service's.
     *
     * @param  list<array<string, mixed>>  $open
     * @return array<string, array{allowed: bool, refusals: list<Refusal>}>
     */
    private function pageActions(Contact $contact, string $date, array $open, int $credit): array
    {
        $settling = [...$this->forms->customer($contact)];
        $apply = [...$settling, ...$this->forms->dates($date, 'credit')];

        if ($open === []) {
            $apply[] = Refusal::of(Reasons::NO_OPEN_INVOICE, "Apply credit needs an open invoice: {$contact->name} has none.");
        } else {
            $first = $open[0];
            [$over] = $this->creditApplications->overCredit($contact, $date, [[$first['invoice_id'], max(1, min($credit, $first['open_minor']))]], asked: false);

            if ($over !== null) {
                $apply[] = $over;
            }
        }

        $refund = [...$settling, ...$this->forms->dates($date, 'a refund')];
        [$over] = $this->refunds->overCredit($contact, $date, max(1, $credit));

        if ($over !== null) {
            $refund[] = $over;
        }

        return [
            'new_invoice' => self::action(InvoiceDrafts::customerRefusals($contact)),
            'record_payment' => self::action([...$settling, ...$this->forms->dates($date, 'a payment')]),
            'apply_credit' => self::action($apply),
            'refund_credit' => self::action($refund),
            'statement' => self::action([]),
        ];
    }

    /**
     * What each document applied on its own date, net, by id.
     *
     * @param  array<int, string>  $dates  id => its date
     * @return array<int, int>
     */
    private function appliedOnTheirDates(string $fromType, array $dates): array
    {
        $applied = [];

        if ($dates === []) {
            return $applied;
        }

        foreach (InvoiceApplication::query()->where('from_type', $fromType)->whereIn('from_id', array_keys($dates))->get(['from_id', 'applied_date', 'amount_minor']) as $row) {
            if (Dates::plain((string) $row->applied_date) === $dates[$row->from_id]) {
                $applied[$row->from_id] = ($applied[$row->from_id] ?? 0) + $row->amount_minor;
            }
        }

        return $applied;
    }

    /**
     * @param  list<int>  $ids
     * @return array<int, string> the void dates on or before the date, by document id
     */
    private function voidDates(string $documentType, array $ids, string $date): array
    {
        $dates = [];

        foreach (DocumentVoid::query()->where('document_type', $documentType)->whereIn('document_id', $ids ?: [0])->where('void_date', '<=', $date)->get(['document_id', 'void_date']) as $void) {
            $dates[$void->document_id] = Dates::plain((string) $void->void_date);
        }

        return $dates;
    }

    /**
     * @param  list<Refusal>  $refusals
     * @return array{allowed: bool, refusals: list<Refusal>}
     */
    private static function action(array $refusals): array
    {
        return ['allowed' => $refusals === [], 'refusals' => $refusals];
    }
}
