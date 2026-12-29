<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * Migrations describe tables with Laravel's schema builder and nothing else, so
 * that the same files run on SQLite, MySQL and MariaDB. Raw SQL statements are
 * for database/guards/ only (see docs/databases.md).
 */
class MigrationsArePortableTest extends TestCase
{
    public function test_migrations_contain_no_raw_sql_statements(): void
    {
        $files = glob(database_path('migrations/*.php')) ?: [];

        $this->assertNotEmpty($files);

        foreach ($files as $file) {
            $code = (string) file_get_contents($file);

            $this->assertDoesNotMatchRegularExpression(
                '/::\s*(statement|unprepared)\s*\(|->\s*(statement|unprepared)\s*\(/i',
                $code,
                basename($file).' runs a raw SQL statement. Use the schema builder, or put engine-only SQL in database/guards/{mysql,mariadb}.'
            );
        }
    }

    public function test_migrations_do_not_branch_on_the_database_engine(): void
    {
        foreach (glob(database_path('migrations/*.php')) ?: [] as $file) {
            $this->assertDoesNotMatchRegularExpression(
                '/getDriverName\s*\(|DB_CONNECTION|config\(\s*[\'"]database\.default/',
                (string) file_get_contents($file),
                basename($file).' behaves differently per database engine. Migrations must be the same on all of them.'
            );
        }
    }

    public function test_the_tables_anvil_adds_are_the_fingerprint_table_the_ledger_invoicing_expenses_the_banks_side_bills_schedules_and_estimates(): void
    {
        $created = [];

        foreach (glob(database_path('migrations/*.php')) ?: [] as $file) {
            preg_match_all('/Schema::create\(\s*[\'"]([a-z0-9_]+)[\'"]/', (string) file_get_contents($file), $matches);

            if (! str_starts_with(basename($file), '0001_01_01_')) {
                array_push($created, ...$matches[1]);
            }
        }

        sort($created);

        $this->assertSame([
            'activity_history',
            'anvil_schema_fingerprint',
            'applications',
            'bank_accounts',
            'bank_import_removals',
            'bank_imports',
            'bank_lines',
            'bank_match_lines',
            'bank_match_removals',
            'bank_matches',
            'bank_rules',
            'bank_start_items',
            'bank_start_removals',
            'bank_starts',
            'bill_applications',
            'bill_payments',
            'contacts',
            'credit_applications',
            'credit_note_lines',
            'credit_notes',
            'customer_payments',
            'customer_refunds',
            'deposit_lines',
            'deposits',
            'estimate_answers',
            'estimate_draft_lines',
            'estimate_drafts',
            'estimate_invoicings',
            'estimate_lines',
            'estimates',
            'expense_lines',
            'expenses',
            'invoice_draft_lines',
            'invoice_drafts',
            'invoice_lines',
            'invoices',
            'invoicing_settings',
            'items',
            'journal_draft_lines',
            'journal_drafts',
            'ledger_accounts',
            'ledger_entries',
            'ledger_lines',
            'lock_changes',
            'payables_settings',
            'receipt_removals',
            'receipts',
            'reconciliation_undos',
            'reconciliations',
            'refund_draws',
            'sales_tax_rates',
            'schedule_lines',
            'schedule_occurrences',
            'schedules',
            'sequences',
            'transfers',
            'vendor_bill_lines',
            'vendor_bills',
            'vendor_credit_draws',
            'vendor_credit_lines',
            'vendor_credit_refunds',
            'vendor_credits',
            'voids',
            'write_offs',
        ], $created);
    }
}
