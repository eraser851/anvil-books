<?php

namespace Tests\Support;

use Illuminate\Support\Facades\DB;

/**
 * Writes a few rows into every invoicing table, straight with DB::table(), on
 * top of the ledger fixture (WritesTheLarkspurLedger, called first): an item,
 * a sales tax rate, the invoicing settings, a customer's invoicing fields, a
 * carried-in invoice and an issued one with two lines, a draft issued as that
 * invoice and one still being written, a credit note with a line, a payment,
 * a refund and the credit it drew from, a write-off, an "Apply credit" form,
 * four applications (one of them a release) and a void. The documents'
 * entries are bare rows (no lines), dated in February 2027 after the
 * fixture's last entry.
 *
 * This is not the invoicing services: it is rows shaped as section K of the
 * invoicing plan says, so the insert-only, guard
 * pack, export, import and backup tests have something in every table.
 */
trait WritesInvoicingRows
{
    /** @return array<string, int> each invoicing table => how many rows were written */
    protected function writeInvoicingRows(): array
    {
        $at = '2027-02-03 12:00:00';
        $account = static fn (string $code): int => (int) DB::table('ledger_accounts')->where('code', $code)->value('id');
        $contact = (int) DB::table('contacts')->where('is_customer', true)->orderBy('id')->value('id');
        $entry = static function (string $number, string $date, string $kind, string $type, int $sourceId, string $event, ?int $reverses = null) use ($at): int {
            return DB::table('ledger_entries')->insertGetId([
                'number' => $number, 'entry_date' => $date, 'kind' => $kind, 'source_type' => $type, 'source_id' => $sourceId,
                'source_event' => $event, 'memo' => "A {$kind} for the tests", 'reverses_entry_id' => $reverses,
                'posted_at' => $at, 'posted_by' => 1, 'fingerprint' => str_repeat('d', 64),
            ]);
        };

        DB::table('contacts')->where('id', $contact)->update(['terms_days' => 15, 'tax_exempt' => true, 'tax_exempt_note' => 'Certificate on file']);
        DB::table('invoicing_settings')->insertOrIgnore(['id' => 1, 'terms_days' => 30, 'note' => 'Thank you.', 'start_date' => '2027-02-01', 'created_at' => $at, 'updated_at' => $at]);
        DB::table('sales_tax_rates')->insert(['name' => 'Sales tax', 'rate_millionths' => 80000, 'starts_on' => '2026-01-01', 'created_at' => $at, 'updated_at' => $at]);
        $item = DB::table('items')->insertGetId([
            'name' => 'Tuning', 'description' => 'Piano tuning', 'unit_price_minor' => 16500, 'account_id' => $account('4010'), 'taxable' => false,
            'retired_at' => null, 'created_at' => $at, 'updated_at' => $at,
        ]);

        $copies = [
            'contact_id' => $contact, 'bill_to_name' => 'Westbrook Community Choir', 'bill_to_address' => "12 Elm Street\nLarkspur", 'bill_to_email' => null,
            'seller_name' => 'Larkspur Piano Service', 'seller_address' => null, 'seller_phone' => '(555) 555-0142', 'seller_email' => 'office@example.com', 'tax_rate_name' => 'Sales tax', 'tax_rate_millionths' => 80000,
            'tax_exempt' => false, 'tax_exempt_note' => null,
        ];

        DB::table('invoices')->insert([
            'kind' => 'carried_in', 'number' => '1041', 'issue_date' => '2026-12-31', 'due_date' => '2027-01-30', 'terms_days' => null,
            'subtotal_minor' => 66000, 'taxable_minor' => 0, 'exempt_minor' => 0, 'tax_minor' => 0, 'total_minor' => 66000,
            'note' => null, 'memo' => null, 'entry_id' => null, 'pdf_sha256' => null, 'issued_at' => $at, 'issued_by' => 1,
        ] + array_merge($copies, ['seller_phone' => null, 'seller_email' => null, 'tax_rate_name' => null, 'tax_rate_millionths' => null]));

        $issued = $entry('J-9101', '2027-02-03', 'invoice', 'invoice', 2, 'issued');
        $invoice = DB::table('invoices')->insertGetId([
            'kind' => 'invoice', 'number' => 'INV-1045', 'issue_date' => '2027-02-03', 'due_date' => '2027-03-05', 'terms_days' => 30,
            'subtotal_minor' => 36735, 'taxable_minor' => 3735, 'exempt_minor' => 0, 'tax_minor' => 299, 'total_minor' => 37034,
            'note' => 'Thank you.', 'memo' => null, 'entry_id' => $issued, 'pdf_sha256' => str_repeat('a', 64), 'issued_at' => $at, 'issued_by' => 1,
        ] + $copies);
        DB::table('invoice_lines')->insert([
            ['invoice_id' => $invoice, 'line_no' => 1, 'item_id' => $item, 'description' => 'Piano tuning', 'quantity' => '2.0000', 'unit_price_minor' => 16500, 'amount_minor' => 33000, 'account_id' => $account('4010'), 'taxable' => false],
            ['invoice_id' => $invoice, 'line_no' => 2, 'item_id' => null, 'description' => 'Key bushings', 'quantity' => '2.2500', 'unit_price_minor' => 1660, 'amount_minor' => 3735, 'account_id' => $account('4030'), 'taxable' => true],
        ]);

        $draft = DB::table('invoice_drafts')->insertGetId([
            'contact_id' => $contact, 'issue_date' => '2027-02-03', 'due_date' => '2027-03-05', 'terms_days' => null, 'note' => 'Thank you.', 'memo' => null,
            'copied_from_invoice_id' => null, 'version' => 3, 'issued_invoice_id' => $invoice, 'form_key' => '6f1d2c3b-0000-4000-8000-000000000001', 'created_by' => 1,
            'created_at' => $at, 'updated_at' => $at,
        ]);
        DB::table('invoice_draft_lines')->insert(['draft_id' => $draft, 'line_no' => 1, 'item_id' => $item, 'description' => 'Piano tuning', 'quantity' => '2.0000', 'unit_price_minor' => 16500, 'account_id' => $account('4010'), 'taxable' => false]);
        $open = DB::table('invoice_drafts')->insertGetId([
            'contact_id' => null, 'issue_date' => null, 'due_date' => null, 'terms_days' => null, 'note' => null, 'memo' => 'Half written',
            'copied_from_invoice_id' => $invoice, 'version' => 1, 'issued_invoice_id' => null, 'form_key' => null, 'created_by' => 1, 'created_at' => $at, 'updated_at' => $at,
        ]);
        DB::table('invoice_draft_lines')->insert(['draft_id' => $open, 'line_no' => 1, 'item_id' => null, 'description' => null, 'quantity' => null, 'unit_price_minor' => null, 'account_id' => null, 'taxable' => false]);

        $credited = $entry('J-9102', '2027-02-04', 'credit_note', 'credit_note', 1, 'issued');
        $creditNote = DB::table('credit_notes')->insertGetId([
            'kind' => 'credit_note', 'number' => 'CN-0001', 'invoice_id' => $invoice, 'credit_date' => '2027-02-04', 'reason' => 'Part returned',
            'subtotal_minor' => 1660, 'taxable_minor' => 1660, 'exempt_minor' => 0, 'tax_minor' => 133, 'total_minor' => 1793,
            'entry_id' => $credited, 'pdf_sha256' => str_repeat('b', 64), 'request_key' => str_repeat('1', 32), 'issued_at' => $at, 'issued_by' => 1,
        ] + $copies);
        DB::table('credit_note_lines')->insert(['credit_note_id' => $creditNote, 'line_no' => 1, 'item_id' => null, 'description' => 'Key bushing, returned', 'quantity' => '1.0000', 'unit_price_minor' => 1660, 'amount_minor' => 1660, 'account_id' => $account('4030'), 'taxable' => true]);

        $received = $entry('J-9103', '2027-02-09', 'customer_payment', 'customer_payment', 1, 'received');
        $payment = DB::table('customer_payments')->insertGetId([
            'contact_id' => $contact, 'payment_date' => '2027-02-09', 'amount_minor' => 50000, 'method' => 'check', 'reference' => '2231',
            'account_id' => $account('1010'), 'memo' => null, 'entry_id' => $received, 'request_key' => str_repeat('2', 32), 'recorded_at' => $at, 'recorded_by' => 1,
        ]);

        $paid = $entry('J-9104', '2027-02-10', 'customer_refund', 'customer_refund', 1, 'paid');
        $refund = DB::table('customer_refunds')->insertGetId([
            'contact_id' => $contact, 'refund_date' => '2027-02-10', 'amount_minor' => 1000, 'account_id' => $account('1010'), 'method' => 'check',
            'reference' => '1302', 'memo' => null, 'entry_id' => $paid, 'request_key' => str_repeat('3', 32), 'recorded_at' => $at, 'recorded_by' => 1,
        ]);
        DB::table('refund_draws')->insert(['refund_id' => $refund, 'from_type' => 'payment', 'from_id' => $payment, 'amount_minor' => 1000]);

        $written = $entry('J-9105', '2027-02-11', 'write_off', 'write_off', 1, 'written_off');
        $writeOff = DB::table('write_offs')->insertGetId([
            'invoice_id' => $invoice, 'write_off_date' => '2027-02-11', 'amount_minor' => 1793, 'account_id' => $account('6010'), 'reason' => 'Moved away',
            'entry_id' => $written, 'request_key' => str_repeat('4', 32), 'recorded_at' => $at, 'recorded_by' => 1,
        ]);

        $applied = DB::table('applications')->insertGetId([
            'invoice_id' => $invoice, 'from_type' => 'payment', 'from_id' => $payment, 'amount_minor' => 33448, 'applied_date' => '2027-02-09',
            'reason' => null, 'releases_application_id' => null, 'request_key' => str_repeat('2', 32), 'recorded_at' => $at, 'recorded_by' => 1,
        ]);
        DB::table('applications')->insert([
            ['invoice_id' => $invoice, 'from_type' => 'credit_note', 'from_id' => $creditNote, 'amount_minor' => 1793, 'applied_date' => '2027-02-04', 'reason' => null, 'releases_application_id' => null, 'request_key' => str_repeat('1', 32), 'recorded_at' => $at, 'recorded_by' => 1],
            ['invoice_id' => $invoice, 'from_type' => 'write_off', 'from_id' => $writeOff, 'amount_minor' => 1793, 'applied_date' => '2027-02-11', 'reason' => null, 'releases_application_id' => null, 'request_key' => str_repeat('4', 32), 'recorded_at' => $at, 'recorded_by' => 1],
        ]);

        DB::table('credit_applications')->insert([
            'contact_id' => $contact, 'applied_date' => '2027-02-11', 'request_key' => str_repeat('6', 32), 'recorded_at' => $at, 'recorded_by' => 1,
        ]);

        $reversal = $entry('J-9106', '2027-02-12', 'reversal', 'ledger_entry', $received, 'reversed', $received);
        DB::table('voids')->insert([
            'document_type' => 'customer_payment', 'document_id' => $payment, 'void_date' => '2027-02-12', 'reason' => 'Recorded to the wrong customer',
            'reversal_entry_id' => $reversal, 'request_key' => str_repeat('5', 32), 'voided_at' => $at, 'voided_by' => 1,
        ]);
        DB::table('applications')->insert([
            'invoice_id' => $invoice, 'from_type' => 'payment', 'from_id' => $payment, 'amount_minor' => -33448, 'applied_date' => '2027-02-12',
            'reason' => 'payment voided', 'releases_application_id' => $applied, 'request_key' => str_repeat('5', 32), 'recorded_at' => $at, 'recorded_by' => 1,
        ]);

        return [
            'items' => 1, 'sales_tax_rates' => 1, 'invoicing_settings' => 1, 'invoices' => 2, 'invoice_lines' => 2, 'invoice_drafts' => 2,
            'invoice_draft_lines' => 2, 'credit_notes' => 1, 'credit_note_lines' => 1, 'customer_payments' => 1, 'customer_refunds' => 1,
            'write_offs' => 1, 'applications' => 4, 'voids' => 1, 'credit_applications' => 1, 'refund_draws' => 1,
        ];
    }
}
