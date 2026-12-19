<?php

namespace App\Invoicing;

use Anvil\Core\Money;
use App\Ledger\Dates;
use App\Ledger\Reports\ByContact;
use App\Models\Contact;
use App\Models\CreditNote;
use App\Models\CustomerPayment;
use App\Models\CustomerRefund;
use App\Models\Invoice;
use App\Models\InvoiceApplication;
use App\Models\LedgerAccount;
use App\Models\WriteOff;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * A customer's statement for two dates (the invoicing plan's sections I and
 * L; the fixture's statements convention; the approved statement sheets):
 * the balance on the day before the first date, every document that moved
 * the customer's balance between the two dates (its line on receivables:
 * invoices, credit notes, payments, refunds, write-offs, and the voids and
 * undos of each), in date and then entry order with the balance after each,
 * and the balance on the last date. Applying credit moves no balance, so it
 * is not a line: the applications and releases dated in the period are
 * listed apart, for a page's note. Then the open invoices on the last date
 * with their ages, and the credit the customer holds.
 *
 * Every figure comes from the ledger (the customer's lines on the account
 * with the receivables role, ByContact for the balances) and from Settlements
 * and Receivables; the balance after is also checked against ByContact on the
 * last date. Money in whole cents: charges and credits as plain amounts, a
 * balance as signed (below zero is credit held, which a page writes in
 * brackets).
 *
 * Queries: the lines in one query, the documents behind them by type in one
 * query each, whatever the number of lines.
 */
final class Statements
{
    public function __construct(
        private readonly ByContact $byContact,
        private readonly Receivables $receivables,
        private readonly Settlements $settlements,
    ) {}

    /**
     * @return array{
     *     customer: array{contact_id: int, name: string, address: string|null, email: string|null},
     *     from: string, to: string,
     *     balance_before_minor: int,
     *     lines: list<array{date: string, what: string, document: string, document_type: string|null, document_id: int|null, entry_id: int, entry: string, charges_minor: int, credits_minor: int, balance_minor: int}>,
     *     balance_after_minor: int,
     *     receivables_after_minor: int,
     *     difference_minor: int,
     *     amount_due_minor: int,
     *     credit_minor: int,
     *     open_invoices: list<array<string, mixed>>,
     *     applications: list<array{date: string, invoice: string, from: string, amount_minor: int, reason: string|null}>,
     * }
     */
    public function for(int $contactId, string $from, string $to): array
    {
        Dates::require($from);
        Dates::require($to);

        if ($to < $from) {
            throw new InvalidArgumentException("The statement ends ({$to}) before it starts ({$from}).");
        }

        $contact = Contact::query()->findOrFail($contactId);
        $before = $this->receivablesOf($contactId, Dates::addDays($from, -1));
        $balance = $before;
        $lines = [];

        foreach ($this->moves($contactId, $from, $to) as $move) {
            $balance += $move['amount'];
            $lines[] = [
                'date' => $move['date'],
                'what' => $move['what'],
                'document' => $move['document'],
                'document_type' => $move['document_type'],
                'document_id' => $move['document_id'],
                'entry_id' => $move['entry_id'],
                'entry' => $move['entry'],
                'charges_minor' => max($move['amount'], 0),
                'credits_minor' => max(-$move['amount'], 0),
                'balance_minor' => $balance,
            ];
        }

        $after = $this->receivablesOf($contactId, $to);
        $open = array_values(array_filter($this->receivables->invoicesOn($to, $contactId), static fn (array $invoice): bool => $invoice['open_minor'] !== 0));

        return [
            'customer' => ['contact_id' => $contact->id, 'name' => $contact->name, 'address' => self::blankToNull($contact->address), 'email' => self::blankToNull($contact->email)],
            'from' => $from,
            'to' => $to,
            'balance_before_minor' => $before,
            'lines' => $lines,
            'balance_after_minor' => $balance,
            'receivables_after_minor' => $after,
            'difference_minor' => $balance - $after,
            'amount_due_minor' => max($balance, 0),
            'credit_minor' => $this->settlements->creditsOn($to, [$contactId])[$contactId] ?? 0,
            'open_invoices' => $open,
            'applications' => $this->applications($contactId, $from, $to),
        ];
    }

    /** What the ledger's receivables hold for the customer on a date. */
    private function receivablesOf(int $contactId, string $date): int
    {
        foreach ($this->byContact->on($date)->receivables['rows'] as $row) {
            if ($row['contact_id'] === $contactId) {
                return $row['amount']->minor();
            }
        }

        return 0;
    }

    /**
     * The customer's lines on receivables between the dates, one per entry,
     * each named by the document behind it.
     *
     * @return list<array{date: string, entry_id: int, entry: string, amount: int, what: string, document: string, document_type: string|null, document_id: int|null}>
     */
    private function moves(int $contactId, string $from, string $to): array
    {
        $account = LedgerAccount::query()->where('role', 'receivables')->value('id');

        if ($account === null) {
            return [];
        }

        $rows = DB::table('ledger_lines')
            ->join('ledger_entries', 'ledger_entries.id', '=', 'ledger_lines.entry_id')
            ->where('ledger_lines.account_id', $account)
            ->where('ledger_lines.contact_id', $contactId)
            ->where('ledger_lines.entry_date', '>=', $from)
            ->where('ledger_lines.entry_date', '<=', $to)
            ->groupBy('ledger_lines.entry_id', 'ledger_lines.entry_date', 'ledger_entries.number', 'ledger_entries.kind', 'ledger_entries.source_type', 'ledger_entries.source_id', 'ledger_entries.memo')
            ->orderBy('ledger_lines.entry_date')
            ->orderBy('ledger_lines.entry_id')
            ->get([
                'ledger_lines.entry_id', 'ledger_lines.entry_date', 'ledger_entries.number', 'ledger_entries.kind', 'ledger_entries.source_type', 'ledger_entries.source_id', 'ledger_entries.memo',
                DB::raw('SUM(ledger_lines.amount_minor) AS amount'),
            ]);

        // What each reversal reverses, read at once.
        $reversed = DB::table('ledger_entries')->whereIn('id', $rows->where('source_type', 'ledger_entry')->pluck('source_id')->all() ?: [0])
            ->get(['id', 'number', 'source_type', 'source_id'])->keyBy('id');
        $wanted = [];

        foreach ($rows as $row) {
            $wanted[(string) $row->source_type][] = (int) $row->source_id;
        }

        foreach ($reversed as $entry) {
            $wanted[(string) $entry->source_type][] = (int) $entry->source_id;
        }

        $documents = $this->documents($wanted);
        $moves = [];

        foreach ($rows as $row) {
            $base = [
                'date' => Dates::plain((string) $row->entry_date),
                'entry_id' => (int) $row->entry_id,
                'entry' => (string) $row->number,
                'amount' => Money::ofMinor((string) $row->amount)->minor(),
            ];

            if ($row->source_type === 'ledger_entry') {
                $original = $reversed->get((int) $row->source_id);
                $moves[] = $base + $this->reversalOf($original === null ? null : (string) $original->source_type, $original === null ? null : (int) $original->source_id, $original === null ? '' : (string) $original->number, $documents);

                continue;
            }

            $moves[] = $base + $this->named((string) $row->source_type, (int) $row->source_id, (string) $row->kind, (string) $row->memo, $documents);
        }

        return $moves;
    }

    /**
     * The documents behind the lines, by source type and id, each with the
     * words a statement names it by.
     *
     * @param  array<string, list<int>>  $wanted
     * @return array<string, array<int, array{label: string, customer: string, invoice_number?: string}>>
     */
    private function documents(array $wanted): array
    {
        $documents = [];
        $names = fn (array $contactIds): array => Contact::query()->whereIn('id', $contactIds ?: [0])->pluck('name', 'id')->all();

        if (isset($wanted[Invoices::SOURCE_TYPE])) {
            foreach (Invoice::query()->whereIn('id', array_unique($wanted[Invoices::SOURCE_TYPE]))->get(['id', 'number']) as $invoice) {
                $documents[Invoices::SOURCE_TYPE][$invoice->id] = ['label' => $invoice->number, 'customer' => ''];
            }
        }

        if (isset($wanted[CreditNotes::SOURCE_TYPE])) {
            $notes = CreditNote::query()->whereIn('id', array_unique($wanted[CreditNotes::SOURCE_TYPE]))->get(['id', 'number', 'invoice_id']);
            $numbers = Invoice::query()->whereIn('id', $notes->pluck('invoice_id')->filter()->all() ?: [0])->pluck('number', 'id')->all();

            foreach ($notes as $note) {
                $documents[CreditNotes::SOURCE_TYPE][$note->id] = ['label' => $note->number, 'customer' => '', 'invoice_number' => (string) ($numbers[$note->invoice_id] ?? '')];
            }
        }

        if (isset($wanted[CustomerPayments::SOURCE_TYPE])) {
            $payments = CustomerPayment::query()->whereIn('id', array_unique($wanted[CustomerPayments::SOURCE_TYPE]))->get(['id', 'contact_id', 'method', 'reference']);
            $customers = $names($payments->pluck('contact_id')->all());

            foreach ($payments as $payment) {
                $documents[CustomerPayments::SOURCE_TYPE][$payment->id] = ['label' => "Payment {$payment->id}".SettlementForms::methodAndReference($payment->method, $payment->reference), 'customer' => (string) ($customers[$payment->contact_id] ?? '')];
            }
        }

        if (isset($wanted[CustomerRefunds::SOURCE_TYPE])) {
            $refunds = CustomerRefund::query()->whereIn('id', array_unique($wanted[CustomerRefunds::SOURCE_TYPE]))->get(['id', 'contact_id', 'method', 'reference']);
            $customers = $names($refunds->pluck('contact_id')->all());

            foreach ($refunds as $refund) {
                $documents[CustomerRefunds::SOURCE_TYPE][$refund->id] = ['label' => "Refund {$refund->id}".SettlementForms::methodAndReference($refund->method, $refund->reference), 'customer' => (string) ($customers[$refund->contact_id] ?? '')];
            }
        }

        if (isset($wanted[WriteOffs::SOURCE_TYPE])) {
            $writeOffs = WriteOff::query()->whereIn('id', array_unique($wanted[WriteOffs::SOURCE_TYPE]))->get(['id', 'invoice_id']);
            $numbers = Invoice::query()->whereIn('id', $writeOffs->pluck('invoice_id')->all() ?: [0])->pluck('number', 'id')->all();

            foreach ($writeOffs as $writeOff) {
                $documents[WriteOffs::SOURCE_TYPE][$writeOff->id] = ['label' => '', 'customer' => '', 'invoice_number' => (string) ($numbers[$writeOff->invoice_id] ?? '')];
            }
        }

        return $documents;
    }

    /**
     * What a statement calls an entry that is not a reversal.
     *
     * @param  array<string, array<int, array<string, string>>>  $documents
     * @return array{what: string, document: string, document_type: string|null, document_id: int|null}
     */
    private function named(string $sourceType, int $sourceId, string $kind, string $memo, array $documents): array
    {
        $document = $documents[$sourceType][$sourceId] ?? null;

        return match (true) {
            $document !== null && $sourceType === Invoices::SOURCE_TYPE => ['what' => 'Invoice', 'document' => $document['label'], 'document_type' => 'invoice', 'document_id' => $sourceId],
            $document !== null && $sourceType === CreditNotes::SOURCE_TYPE => ['what' => 'Credit note', 'document' => "{$document['label']} on {$document['invoice_number']}", 'document_type' => 'credit_note', 'document_id' => $sourceId],
            $document !== null && $sourceType === CustomerPayments::SOURCE_TYPE => ['what' => 'Payment', 'document' => $document['label'], 'document_type' => 'customer_payment', 'document_id' => $sourceId],
            $document !== null && $sourceType === CustomerRefunds::SOURCE_TYPE => ['what' => 'Refund', 'document' => $document['label'], 'document_type' => 'customer_refund', 'document_id' => $sourceId],
            $document !== null && $sourceType === WriteOffs::SOURCE_TYPE => ['what' => 'Write-off', 'document' => "Write-off of {$document['invoice_number']}", 'document_type' => 'write_off', 'document_id' => $sourceId],
            $kind === 'opening' => ['what' => 'Opening balance', 'document' => $memo, 'document_type' => null, 'document_id' => null],
            default => ['what' => 'Journal entry', 'document' => $memo, 'document_type' => null, 'document_id' => null],
        };
    }

    /**
     * What a statement calls a reversal: the void of the document behind the
     * entry it reverses ("Void of INV-1049", "Void of payment 9 from the
     * customer", as the void's own entry memo names it), an undone write-off,
     * or the reversal of a journal entry.
     *
     * @param  array<string, array<int, array<string, string>>>  $documents
     * @return array{what: string, document: string, document_type: string|null, document_id: int|null}
     */
    private function reversalOf(?string $sourceType, ?int $sourceId, string $number, array $documents): array
    {
        $document = $sourceType === null || $sourceId === null ? null : ($documents[$sourceType][$sourceId] ?? null);

        return match (true) {
            $document !== null && in_array($sourceType, [Invoices::SOURCE_TYPE, CreditNotes::SOURCE_TYPE], true) => ['what' => 'Void', 'document' => "Void of {$document['label']}", 'document_type' => $sourceType, 'document_id' => $sourceId],
            $document !== null && $sourceType === CustomerPayments::SOURCE_TYPE => ['what' => 'Void', 'document' => "Void of payment {$sourceId} from {$document['customer']}", 'document_type' => 'customer_payment', 'document_id' => $sourceId],
            $document !== null && $sourceType === CustomerRefunds::SOURCE_TYPE => ['what' => 'Void', 'document' => "Void of refund {$sourceId} to {$document['customer']}", 'document_type' => 'customer_refund', 'document_id' => $sourceId],
            $document !== null && $sourceType === WriteOffs::SOURCE_TYPE => ['what' => 'Write-off undone', 'document' => "Write-off of {$document['invoice_number']} undone", 'document_type' => 'write_off', 'document_id' => $sourceId],
            default => ['what' => 'Reversal', 'document' => "Reversal of {$number}", 'document_type' => null, 'document_id' => null],
        };
    }

    /**
     * The applications and releases to the customer's invoices dated between
     * the dates: what paid what, which moves no balance.
     *
     * @return list<array{date: string, invoice: string, from: string, amount_minor: int, reason: string|null}>
     */
    private function applications(int $contactId, string $from, string $to): array
    {
        $rows = InvoiceApplication::query()
            ->join('invoices', 'invoices.id', '=', 'applications.invoice_id')
            ->where('invoices.contact_id', $contactId)
            ->where('applications.applied_date', '>=', $from)
            ->where('applications.applied_date', '<=', $to)
            ->orderBy('applications.applied_date')
            ->orderBy('applications.id')
            ->get(['applications.applied_date', 'applications.from_type', 'applications.from_id', 'applications.amount_minor', 'applications.reason', 'invoices.number']);
        $notes = CreditNote::query()->whereIn('id', $rows->where('from_type', InvoiceApplication::FROM_CREDIT_NOTE)->pluck('from_id')->all() ?: [0])->pluck('number', 'id')->all();
        $writtenOff = WriteOff::query()->whereIn('id', $rows->where('from_type', InvoiceApplication::FROM_WRITE_OFF)->pluck('from_id')->all() ?: [0])->pluck('invoice_id', 'id')->all();

        return $rows->map(static fn (InvoiceApplication $row): array => [
            'date' => Dates::plain((string) $row->applied_date),
            'invoice' => (string) $row->getAttribute('number'),
            'from' => match ($row->from_type) {
                InvoiceApplication::FROM_PAYMENT => "Payment {$row->from_id}",
                InvoiceApplication::FROM_CREDIT_NOTE => (string) ($notes[$row->from_id] ?? ''),
                default => isset($writtenOff[$row->from_id]) ? 'Write-off' : '',
            },
            'amount_minor' => $row->amount_minor,
            'reason' => $row->reason,
        ])->values()->all();
    }

    private static function blankToNull(?string $text): ?string
    {
        return $text === null || trim($text) === '' ? null : trim($text);
    }
}
