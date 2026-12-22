<?php

namespace Tests\Support;

use Illuminate\Support\Facades\DB;

/**
 * Writes a few rows into every table of expenses, straight with DB::table(),
 * on top of the ledger fixture (WritesTheLarkspurLedger, called first): a
 * card charge split over two accounts, a vendor's refund of part of it, a
 * sales tax payment, an owner's draw with no vendor that was voided and its
 * corrected copy, a transfer that pays the card, three receipts (one taken
 * off again), the draw's void in invoicing's voids table, and a vendor's
 * default account. The documents' entries are bare rows (no lines), dated in
 * May 2027 after the fixture's last entry.
 *
 * This is not the expenses services: it is rows shaped as section N of the
 * expenses plan says, so the insert-only, guard pack, export, import and
 * backup tests have something in every table.
 */
trait WritesExpenseRows
{
    /** @return array<string, int> each table of expenses => how many rows were written */
    protected function writeExpenseRows(): array
    {
        $at = '2027-05-20 12:00:00';
        $account = static fn (string $code): int => (int) DB::table('ledger_accounts')->where('code', $code)->value('id');
        $vendor = (int) DB::table('contacts')->where('is_vendor', true)->orderBy('id')->value('id');
        $entry = static function (string $number, string $date, string $kind, string $type, int $sourceId, string $event, ?int $reverses = null) use ($at): int {
            return DB::table('ledger_entries')->insertGetId([
                'number' => $number, 'entry_date' => $date, 'kind' => $kind, 'source_type' => $type, 'source_id' => $sourceId,
                'source_event' => $event, 'memo' => "A {$kind} for the tests", 'reverses_entry_id' => $reverses,
                'posted_at' => $at, 'posted_by' => 1, 'fingerprint' => str_repeat('d', 64),
            ]);
        };
        $expense = static function (int $id, int $entry, array $row) use ($at): int {
            DB::table('expenses')->insert($row + [
                'id' => $id, 'method' => null, 'reference' => null, 'memo' => null, 'refunds_expense_id' => null, 'tax_from' => null, 'tax_to' => null,
                'copied_from_expense_id' => null, 'entry_id' => $entry, 'request_key' => str_repeat('a', 31).$id, 'recorded_at' => $at, 'recorded_by' => 1,
            ]);

            return $id;
        };

        DB::table('contacts')->where('id', $vendor)->update(['default_account_id' => $account('5010')]);

        $charge = $expense(1, $entry('J-9501', '2027-05-10', 'expense', 'expense', 1, 'paid'), [
            'kind' => 'expense', 'contact_id' => $vendor, 'expense_date' => '2027-05-10', 'account_id' => $account('2010'), 'amount_minor' => 41860,
            'method' => 'card', 'memo' => 'Tool and parts',
        ]);
        $refund = $expense(2, $entry('J-9502', '2027-05-14', 'vendor_refund', 'vendor_refund', 2, 'refunded'), [
            'kind' => 'vendor_refund', 'contact_id' => $vendor, 'expense_date' => '2027-05-14', 'account_id' => $account('2010'), 'amount_minor' => 6960,
            'method' => 'card', 'refunds_expense_id' => $charge,
        ]);
        $tax = $expense(3, $entry('J-9503', '2027-05-15', 'sales_tax_payment', 'sales_tax_payment', 3, 'paid'), [
            'kind' => 'sales_tax_payment', 'contact_id' => $vendor, 'expense_date' => '2027-05-15', 'account_id' => $account('1010'), 'amount_minor' => 421,
            'method' => 'bank_transfer', 'reference' => 'Q1', 'tax_from' => '2027-01-01', 'tax_to' => '2027-03-31',
        ]);
        $paid = $entry('J-9504', '2027-05-16', 'expense', 'expense', 4, 'paid');
        $draw = $expense(4, $paid, [
            'kind' => 'expense', 'contact_id' => null, 'expense_date' => '2027-05-16', 'account_id' => $account('1010'), 'amount_minor' => 200000,
            'method' => 'check', 'reference' => '1204',
        ]);
        $reversal = $entry('J-9505', '2027-05-17', 'reversal', 'ledger_entry', $paid, 'reversed', $paid);
        DB::table('voids')->insert([
            'document_type' => 'expense', 'document_id' => $draw, 'void_date' => '2027-05-17', 'reason' => 'The wrong amount',
            'reversal_entry_id' => $reversal, 'request_key' => str_repeat('b', 32), 'voided_at' => $at, 'voided_by' => 1,
        ]);
        $copy = $expense(5, $entry('J-9506', '2027-05-16', 'expense', 'expense', 5, 'paid'), [
            'kind' => 'expense', 'contact_id' => null, 'expense_date' => '2027-05-16', 'account_id' => $account('1010'), 'amount_minor' => 150000,
            'method' => 'check', 'reference' => '1204', 'copied_from_expense_id' => $draw,
        ]);

        // A line below zero is a credit on the same payment.
        DB::table('expense_lines')->insert([
            ['expense_id' => $charge, 'line_no' => 1, 'account_id' => $account('1500'), 'amount_minor' => 34900, 'memo' => 'Key-leveling tool'],
            ['expense_id' => $charge, 'line_no' => 2, 'account_id' => $account('5010'), 'amount_minor' => 8460, 'memo' => null],
            ['expense_id' => $charge, 'line_no' => 3, 'account_id' => $account('5010'), 'amount_minor' => -1500, 'memo' => 'Returned core'],
            ['expense_id' => $refund, 'line_no' => 1, 'account_id' => $account('5010'), 'amount_minor' => 6960, 'memo' => null],
            ['expense_id' => $tax, 'line_no' => 1, 'account_id' => $account('2200'), 'amount_minor' => 256, 'memo' => null],
            ['expense_id' => $tax, 'line_no' => 2, 'account_id' => $account('6010'), 'amount_minor' => 165, 'memo' => 'Tax not collected'],
            ['expense_id' => $draw, 'line_no' => 1, 'account_id' => $account('3020'), 'amount_minor' => 200000, 'memo' => null],
            ['expense_id' => $copy, 'line_no' => 1, 'account_id' => $account('3020'), 'amount_minor' => 150000, 'memo' => null],
        ]);

        $transfer = DB::table('transfers')->insertGetId([
            'transfer_date' => '2027-05-18', 'from_account_id' => $account('1010'), 'to_account_id' => $account('2010'), 'amount_minor' => 23929,
            'reference' => null, 'memo' => 'April\'s card balance', 'entry_id' => $entry('J-9507', '2027-05-18', 'transfer', 'transfer', 1, 'made'),
            'request_key' => str_repeat('c', 32), 'recorded_at' => $at, 'recorded_by' => 1,
        ]);

        $receipt = static fn (string $type, int $document, string $sha256, string $name, string $key): int => DB::table('receipts')->insertGetId([
            'document_type' => $type, 'document_id' => $document, 'sha256' => $sha256, 'name' => $name, 'media_type' => 'application/pdf',
            'size_bytes' => 38, 'request_key' => str_repeat($key, 32), 'attached_at' => $at, 'attached_by' => 1,
        ]);
        $receipt('expense', $charge, str_repeat('a', 64), 'parts receipt.pdf', 'd');
        $wrong = $receipt('expense', $charge, str_repeat('b', 64), 'another shop.pdf', 'e');
        // The same file may be kept with two documents.
        $receipt('transfer', $transfer, str_repeat('a', 64), 'card payment.pdf', 'f');
        DB::table('receipt_removals')->insert([
            'receipt_id' => $wrong, 'reason' => 'Another purchase', 'request_key' => str_repeat('0', 32), 'removed_at' => $at, 'removed_by' => 1,
        ]);

        return ['expenses' => 5, 'expense_lines' => 8, 'transfers' => 1, 'receipts' => 3, 'receipt_removals' => 1];
    }
}
