<?php

namespace App\Search;

use App\Banking\Deposits;
use App\Bills\BillPayments;
use App\Bills\Bills;
use App\Bills\VendorCreditRefunds;
use App\Bills\VendorCredits;
use App\Expenses\Expenses;
use App\Expenses\SalesTaxPayments;
use App\Expenses\Transfers;
use App\Expenses\VendorRefunds;
use App\Invoicing\CreditNotes;
use App\Invoicing\CustomerPayments;
use App\Invoicing\CustomerRefunds;
use App\Invoicing\Invoices;
use App\Invoicing\WriteOffs;
use App\Models\Deposit;
use App\Models\Expense;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Each kind of thing the search finds: which group it stands in, where its rows
 * are, what it is called, and where it opens. The cases are in the order the
 * results are shown in.
 *
 * rows() gives every kind's rows the same columns, so the search reads them all
 * one way: id, entry_id, on_date (the document's own date), total_minor,
 * contact_id and words (the one text a person typed on it: a memo, a reason, an
 * estimate's introduction), and where the kind has them number, reference, kind
 * and other_contact_id.
 */
enum Kind: string
{
    case Invoice = 'invoice';
    case Estimate = 'estimate';
    case CreditNote = 'credit_note';
    case Payment = 'customer_payment';
    case Refund = 'customer_refund';
    case WriteOff = 'write_off';
    case Expense = 'expense';
    case Bill = 'vendor_bill';
    case VendorCredit = 'vendor_credit';
    case CreditRefund = 'vendor_credit_refund';
    case BillPayment = 'bill_payment';
    case Transfer = 'transfer';
    case Deposit = 'deposit';
    case Entry = 'entry';

    /** The source types of the entries these documents post: an entry of any other is a result of its own. */
    public const POSTED_BY_DOCUMENTS = [
        Invoices::SOURCE_TYPE, CreditNotes::SOURCE_TYPE, CustomerPayments::SOURCE_TYPE, CustomerRefunds::SOURCE_TYPE, WriteOffs::SOURCE_TYPE,
        Expenses::SOURCE_TYPE, VendorRefunds::SOURCE_TYPE, SalesTaxPayments::SOURCE_TYPE, Transfers::SOURCE_TYPE, Deposits::SOURCE_TYPE,
        Bills::SOURCE_TYPE, VendorCredits::SOURCE_TYPE, VendorCreditRefunds::SOURCE_TYPE, BillPayments::SOURCE_TYPE,
    ];

    /** The heading the kind stands under. A vendor's credits and the refunds of them share one. */
    public function group(): string
    {
        return match ($this) {
            self::Invoice => 'Invoices',
            self::Estimate => 'Estimates',
            self::CreditNote => 'Credit notes',
            self::Payment => 'Money received',
            self::Refund => 'Refunds',
            self::WriteOff => 'Write-offs',
            self::Expense => 'Expenses',
            self::Bill => 'Bills',
            self::VendorCredit, self::CreditRefund => 'Vendor credits',
            self::BillPayment => 'Bill payments',
            self::Transfer => 'Transfers',
            self::Deposit => 'Deposits',
            self::Entry => 'Journal entries',
        };
    }

    /** Every document of the kind, or every entry that no document posted and that reverses none; only those dated from and to the days given. */
    public function rows(?string $from = null, ?string $to = null): Builder
    {
        [$table, $columns] = match ($this) {
            self::Invoice => ['invoices', ['issue_date', 'total_minor', 'contact_id', 'memo', 'number']],
            self::Estimate => ['estimates', ['estimate_date', 'total_minor', 'contact_id', 'introduction', 'number']],
            self::CreditNote => ['credit_notes', ['credit_date', 'total_minor', 'contact_id', 'reason', 'number']],
            self::Payment => ['customer_payments', ['payment_date', 'amount_minor', 'contact_id', 'memo', 'reference']],
            self::Refund => ['customer_refunds', ['refund_date', 'amount_minor', 'contact_id', 'memo', 'reference']],
            self::WriteOff => ['write_offs', ['write_off_date', 'amount_minor', null, 'reason']],
            self::Expense => ['expenses', ['expense_date', 'amount_minor', 'contact_id', 'memo', 'reference', 'kind']],
            self::Bill => ['vendor_bills', ['bill_date', 'total_minor', 'contact_id', 'memo', 'number']],
            self::VendorCredit => ['vendor_credits', ['credit_date', 'total_minor', 'contact_id', 'memo', 'number']],
            self::CreditRefund => ['vendor_credit_refunds', ['refund_date', 'amount_minor', 'contact_id', 'memo', 'reference']],
            self::BillPayment => ['bill_payments', ['payment_date', 'amount_minor', 'contact_id', 'memo', 'reference']],
            self::Transfer => ['transfers', ['transfer_date', 'amount_minor', null, 'memo', 'reference']],
            self::Deposit => ['deposits', ['deposit_date', 'amount_minor', null, 'memo', 'kind']],
            self::Entry => ['ledger_entries', ['entry_date', null, null, 'memo', 'number']],
        };

        [$date, $total, $contact, $words] = $columns;
        $select = ['d.id', "d.{$date} as on_date", "d.{$words} as words", ...array_map(static fn (string $column): string => "d.{$column}", array_slice($columns, 4))];

        if ($total !== null) {
            $select[] = "d.{$total} as total_minor";
        }

        if ($contact !== null) {
            $select[] = "d.{$contact}";
        }

        if ($this !== self::Estimate) {
            $select[] = $this === self::Entry ? 'd.id as entry_id' : 'd.entry_id';
        }

        $rows = DB::table("{$table} as d")->select($select)
            ->when($from !== null, static fn (Builder $rows): Builder => $rows->where("d.{$date}", '>=', $from))
            ->when($to !== null, static fn (Builder $rows): Builder => $rows->where("d.{$date}", '<=', $to));

        return match ($this) {
            self::WriteOff => $rows->join('invoices as i', 'i.id', '=', 'd.invoice_id')->addSelect(['i.number', 'i.contact_id']),
            // What the bank took back is found under the customer whose payment it was.
            self::Deposit => $rows->leftJoin('customer_payments as p', 'p.id', '=', 'd.returned_payment_id')->addSelect('p.contact_id as other_contact_id'),
            self::Entry => $rows->whereNotIn('d.source_type', self::POSTED_BY_DOCUMENTS)->whereNull('d.reverses_entry_id'),
            default => $rows,
        };
    }

    /**
     * The table of the document's own lines and what names the document there, or null for a kind with none.
     *
     * @return array{string, string}|null
     */
    public function lines(): ?array
    {
        return match ($this) {
            self::Invoice => ['invoice_lines', 'invoice_id'],
            self::Estimate => ['estimate_lines', 'estimate_id'],
            self::CreditNote => ['credit_note_lines', 'credit_note_id'],
            self::Expense => ['expense_lines', 'expense_id'],
            self::Bill => ['vendor_bill_lines', 'vendor_bill_id'],
            self::VendorCredit => ['vendor_credit_lines', 'vendor_credit_id'],
            self::Deposit => ['deposit_lines', 'deposit_id'],
            default => null,
        };
    }

    /** Whether a line has a description of its own. Any other line's memo is on the line of the entry too, and is read there. */
    public function describesItsLines(): bool
    {
        return in_array($this, [self::Invoice, self::Estimate, self::CreditNote], true);
    }

    /** What the document is called, as its own page does, from a row of rows(). */
    public function name(object $row): string
    {
        return match ($this) {
            self::Invoice, self::Estimate, self::CreditNote, self::Entry => (string) $row->number,
            self::Payment => "Payment {$row->id}",
            self::Refund => "Refund {$row->id}",
            self::WriteOff => "Write-off of {$row->number}",
            self::Expense => match ($row->kind) {
                Expense::KIND_VENDOR_REFUND => "Refund {$row->id}",
                Expense::KIND_SALES_TAX_PAYMENT => "Tax payment {$row->id}",
                default => "Expense {$row->id}",
            },
            self::Bill => "Bill {$row->id}",
            self::VendorCredit => "Vendor credit {$row->id}",
            self::CreditRefund => "Credit refund {$row->id}",
            self::BillPayment => "Bill payment {$row->id}",
            self::Transfer => "Transfer {$row->id}",
            self::Deposit => ($row->kind === Deposit::KIND_RETURN ? 'Return' : 'Deposit')." {$row->id}",
        };
    }

    /** The vendor's own number on a bill or a credit. */
    public function theirNumber(object $row): ?string
    {
        return in_array($this, [self::Bill, self::VendorCredit], true) && ($row->number ?? '') !== '' ? (string) $row->number : null;
    }

    /** The name of the route of its page. */
    public function route(): string
    {
        return match ($this) {
            self::Invoice => 'sales.invoice',
            self::Estimate => 'sales.estimates.show',
            self::CreditNote => 'sales.credit-note',
            self::Payment => 'sales.payment',
            self::Refund => 'sales.refund',
            self::WriteOff => 'sales.write-off',
            self::Expense => 'expenses.show',
            self::Bill => 'expenses.bills.show',
            self::VendorCredit => 'expenses.bills.credits.show',
            self::CreditRefund => 'expenses.bills.refunds.show',
            self::BillPayment => 'expenses.bills.payments.show',
            self::Transfer => 'expenses.transfers.show',
            self::Deposit => 'bank.deposits.show',
            self::Entry => 'journal.entry',
        };
    }
}
