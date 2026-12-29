<?php

namespace App\Ledger;

/**
 * The one list of insert-only tables: a row is added once and never changed
 * or deleted. Read by the model rule (App\Models\Concerns\InsertOnly refuses a
 * model whose table is not listed here), by scripts/check-ledger-writes.php
 * (which loads this file on its own, so it must stay plain PHP with no other
 * dependency), and by the guard pack's test (every table marked `guarded` has
 * its triggers in database/guards, and the pack has triggers for no other).
 *
 * A later version adds an insert-only table by adding a line here, giving its
 * model the InsertOnly trait and, when marked guarded, adding its triggers to
 * the pack.
 */
final class InsertOnlyTables
{
    /**
     * Table name => its model's class name (in App\Models) and whether the
     * MySQL and MariaDB guard pack holds triggers for it (the framework plan's
     * F14 puts the ledger's two tables in the pack; the invoicing plan's
     * section K puts its nine document tables there too, and its order step 9
     * the two settlement records that section D's apply-credit form and
     * refunds need; the expenses plan's section N its five; the bank import
     * plan's section M its thirteen; the bills plan's section I its
     * eight; the recurring documents plan's section N one; the plan
     * for 0.13 four).
     *
     * @var array<string, array{model: string, guarded: bool}>
     */
    public const TABLES = [
        'ledger_entries' => ['model' => 'LedgerEntry', 'guarded' => true],
        'ledger_lines' => ['model' => 'LedgerLine', 'guarded' => true],
        'lock_changes' => ['model' => 'LockChange', 'guarded' => false],
        'activity_history' => ['model' => 'HistoryEntry', 'guarded' => false],
        // Invoicing: issued documents, and everything that happens to them afterwards.
        'invoices' => ['model' => 'Invoice', 'guarded' => true],
        'invoice_lines' => ['model' => 'InvoiceLine', 'guarded' => true],
        'credit_notes' => ['model' => 'CreditNote', 'guarded' => true],
        'credit_note_lines' => ['model' => 'CreditNoteLine', 'guarded' => true],
        'customer_payments' => ['model' => 'CustomerPayment', 'guarded' => true],
        'customer_refunds' => ['model' => 'CustomerRefund', 'guarded' => true],
        'write_offs' => ['model' => 'WriteOff', 'guarded' => true],
        'applications' => ['model' => 'InvoiceApplication', 'guarded' => true],
        'voids' => ['model' => 'DocumentVoid', 'guarded' => true],
        'credit_applications' => ['model' => 'CreditApplication', 'guarded' => true],
        'refund_draws' => ['model' => 'RefundDraw', 'guarded' => true],
        // Expenses: money paid out and moved between accounts, and the receipts kept with it.
        'expenses' => ['model' => 'Expense', 'guarded' => true],
        'expense_lines' => ['model' => 'ExpenseLine', 'guarded' => true],
        'transfers' => ['model' => 'Transfer', 'guarded' => true],
        'receipts' => ['model' => 'Receipt', 'guarded' => true],
        'receipt_removals' => ['model' => 'ReceiptRemoval', 'guarded' => true],
        // The bank's side: where each account's bank lines start, the lines, what they are matched to, finished statements, and deposits.
        'bank_starts' => ['model' => 'BankStart', 'guarded' => true],
        'bank_start_items' => ['model' => 'BankStartItem', 'guarded' => true],
        'bank_start_removals' => ['model' => 'BankStartRemoval', 'guarded' => true],
        'bank_imports' => ['model' => 'BankImport', 'guarded' => true],
        'bank_import_removals' => ['model' => 'BankImportRemoval', 'guarded' => true],
        'bank_lines' => ['model' => 'BankLine', 'guarded' => true],
        'bank_matches' => ['model' => 'BankMatch', 'guarded' => true],
        'bank_match_lines' => ['model' => 'BankMatchLine', 'guarded' => true],
        'bank_match_removals' => ['model' => 'BankMatchRemoval', 'guarded' => true],
        'reconciliations' => ['model' => 'Reconciliation', 'guarded' => true],
        'reconciliation_undos' => ['model' => 'ReconciliationUndo', 'guarded' => true],
        'deposits' => ['model' => 'Deposit', 'guarded' => true],
        'deposit_lines' => ['model' => 'DepositLine', 'guarded' => true],
        // Bills: what vendors are owed, what paid it, their credits, and what they paid back.
        'vendor_bills' => ['model' => 'VendorBill', 'guarded' => true],
        'vendor_bill_lines' => ['model' => 'VendorBillLine', 'guarded' => true],
        'vendor_credits' => ['model' => 'VendorCredit', 'guarded' => true],
        'vendor_credit_lines' => ['model' => 'VendorCreditLine', 'guarded' => true],
        'bill_payments' => ['model' => 'BillPayment', 'guarded' => true],
        'bill_applications' => ['model' => 'BillApplication', 'guarded' => true],
        'vendor_credit_refunds' => ['model' => 'VendorCreditRefund', 'guarded' => true],
        'vendor_credit_draws' => ['model' => 'VendorCreditDraw', 'guarded' => true],
        // Schedules: the answers to their dates. The schedules themselves may change.
        'schedule_occurrences' => ['model' => 'ScheduleOccurrence', 'guarded' => true],
        // Estimates: issued offers, the answers to them, and their lines copied to invoice drafts. Their drafts may change.
        'estimates' => ['model' => 'Estimate', 'guarded' => true],
        'estimate_lines' => ['model' => 'EstimateLine', 'guarded' => true],
        'estimate_answers' => ['model' => 'EstimateAnswer', 'guarded' => true],
        'estimate_invoicings' => ['model' => 'EstimateInvoicing', 'guarded' => true],
    ];

    /** @return list<string> */
    public static function names(): array
    {
        return array_keys(self::TABLES);
    }

    /** @return list<string> the models' class names, without their namespace */
    public static function models(): array
    {
        return array_values(array_map(static fn (array $table): string => $table['model'], self::TABLES));
    }

    /** @return list<string> */
    public static function guarded(): array
    {
        return array_keys(array_filter(self::TABLES, static fn (array $table): bool => $table['guarded']));
    }

    public static function contains(string $table): bool
    {
        return isset(self::TABLES[$table]);
    }
}
