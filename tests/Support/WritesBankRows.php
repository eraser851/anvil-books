<?php

namespace Tests\Support;

use App\Banking\IncomingLine;
use Illuminate\Support\Facades\DB;

/**
 * Writes a few rows into every table of the bank's side, straight with
 * DB::table(), on top of the ledger fixture and invoicing's rows
 * (WritesTheLarkspurLedger and WritesInvoicingRows, called first): what is
 * remembered of checking, a start of it with one ticked line and one old
 * item, a start of the card taken off again, an import of three lines and one
 * taken off, a rule, a match of a bank line to the start's old item and one
 * of money lines alone taken off again, a statement and one undone, a payment
 * received into undeposited funds, a deposit of it less a fee, and its return.
 *
 * This is not the bank's services: it is rows shaped as section M of the bank
 * import plan says, so the insert-only, guard pack, export, import and backup
 * tests have something in every table. The start's figures do agree, so
 * App\Banking\BankCheck finds nothing wrong with it, nor with the imports, the
 * match, the statement and the deposits.
 */
trait WritesBankRows
{
    /** @return array<string, int> each table of the bank's side => how many rows were written */
    protected function writeBankRows(): array
    {
        $at = '2027-05-20 12:00:00';
        $account = static fn (string $code): int => (int) DB::table('ledger_accounts')->where('code', $code)->value('id');
        [$checking, $card] = [$account('1010'), $account('2010')];
        $last = (int) DB::table('ledger_entries')->max('id');
        $balance = static fn (int $id): int => (int) DB::table('ledger_lines')->where('account_id', $id)->where('entry_date', '<=', '2027-01-31')->where('entry_id', '<=', $last)->sum('amount_minor');
        $line = DB::table('ledger_lines')->where('account_id', $checking)->where('entry_date', '<=', '2027-01-31')->orderByDesc('id')->first();

        DB::table('bank_accounts')->insert([
            'account_id' => $checking, 'file_key' => str_repeat('1', 64), 'last_four' => '4410', 'csv_answers' => '{"date_order":"month_first","date":"Date"}',
            'sign_answer' => 'minus', 'created_at' => $at, 'updated_at' => $at,
        ]);

        $start = DB::table('bank_starts')->insertGetId([
            'account_id' => $checking, 'start_date' => '2027-01-31', 'bank_minor' => $balance($checking) - (int) $line->amount_minor + 4000, 'book_minor' => $balance($checking),
            'last_entry_id' => $last, 'request_key' => str_repeat('1', 32), 'started_at' => $at, 'started_by' => 1,
        ]);
        DB::table('bank_start_items')->insert(['bank_start_id' => $start, 'ledger_line_id' => $line->id, 'old_date' => null, 'old_number' => null, 'amount_minor' => $line->amount_minor]);
        $old = DB::table('bank_start_items')->insertGetId(['bank_start_id' => $start, 'ledger_line_id' => null, 'old_date' => '2025-12-22', 'old_number' => '988', 'amount_minor' => -4000]);
        $wrong = DB::table('bank_starts')->insertGetId([
            'account_id' => $card, 'start_date' => '2027-01-31', 'bank_minor' => $balance($card), 'book_minor' => $balance($card),
            'last_entry_id' => $last, 'request_key' => str_repeat('2', 32), 'started_at' => $at, 'started_by' => 1,
        ]);
        DB::table('bank_start_removals')->insert(['bank_start_id' => $wrong, 'reason' => 'The wrong month', 'removed_at' => $at, 'removed_by' => 1]);

        $import = static fn (string $key, array $row): int => DB::table('bank_imports')->insertGetId($row + [
            'account_id' => $checking, 'format' => 'csv', 'file_name' => 'checking.csv', 'size_bytes' => 412, 'sha256' => str_repeat($key, 64),
            'first_date' => '2027-01-29', 'last_date' => '2027-02-12', 'bank_balance_minor' => 1234567, 'bank_balance_date' => '2027-02-12',
            'file_lines' => 9, 'new_count' => 3, 'already_here_count' => 2, 'looks_alike_count' => 1, 'before_start_count' => 1, 'reconciled_count' => 1, 'left_out_count' => 1,
            'request_key' => str_repeat($key, 32), 'imported_at' => $at, 'imported_by' => 1,
        ]);
        $file = $import('3', []);
        $typed = $import('4', [
            'format' => 'typed', 'file_name' => null, 'size_bytes' => null, 'sha256' => null, 'bank_balance_minor' => null, 'bank_balance_date' => null,
            'file_lines' => 1, 'new_count' => 1, 'already_here_count' => 0, 'looks_alike_count' => 0, 'before_start_count' => 0, 'reconciled_count' => 0, 'left_out_count' => 0,
        ]);
        DB::table('bank_import_removals')->insert(['bank_import_id' => $typed, 'reason' => 'Another account\'s line', 'removed_at' => $at, 'removed_by' => 1]);

        $bankLine = static fn (int $import, string $date, int $amount, string $description, int $ordinal, ?string $check = null, ?string $fitid = null): int => DB::table('bank_lines')->insertGetId([
            'bank_import_id' => $import, 'account_id' => $checking, 'line_date' => $date, 'amount_minor' => $amount, 'description' => $description, 'memo' => null,
            'check_number' => $check, 'fitid' => $fitid, 'identity' => IncomingLine::identityOf($fitid, $date, $amount, $description, $check), 'ordinal' => $ordinal, 'flag' => null,
        ]);
        $cashed = $bankLine($file, '2027-02-02', -4000, 'CHECK 988', 1, '988', '20270202-1');
        $bankLine($file, '2027-02-03', -600, 'CITY PARKING', 1);
        $bankLine($file, '2027-02-03', -600, 'CITY PARKING', 2);
        $bankLine($typed, '2027-02-04', 114, 'Interest', 1);

        $rule = DB::table('bank_rules')->insertGetId([
            'sort_order' => 1, 'account_id' => $checking, 'how' => 'contains', 'text' => 'city parking', 'direction' => 'out', 'amount_minor' => null, 'kind' => 'expense',
            'contact_id' => null, 'to_account_id' => $account('6030'), 'memo' => 'Parking', 'retired_at' => null, 'created_at' => $at, 'updated_at' => $at,
        ]);

        $match = static fn (string $key, array $row): int => DB::table('bank_matches')->insertGetId($row + [
            'account_id' => $checking, 'made' => 'matched', 'rule_id' => null, 'document_type' => null, 'document_id' => null, 'reason' => null,
            'request_key' => str_repeat($key, 32), 'matched_at' => $at, 'matched_by' => 1,
        ]);
        $toOld = $match('5', []);
        $alone = $match('6', ['made' => 'recorded', 'rule_id' => $rule, 'document_type' => 'expense', 'document_id' => 1, 'reason' => 'Never went to the bank']);
        DB::table('bank_match_lines')->insert([
            ['bank_match_id' => $toOld, 'bank_line_id' => $cashed, 'ledger_line_id' => null, 'start_item_id' => null, 'amount_minor' => -4000],
            ['bank_match_id' => $toOld, 'bank_line_id' => null, 'ledger_line_id' => null, 'start_item_id' => $old, 'amount_minor' => -4000],
            ['bank_match_id' => $alone, 'bank_line_id' => null, 'ledger_line_id' => $line->id, 'start_item_id' => null, 'amount_minor' => $line->amount_minor],
        ]);
        DB::table('bank_match_removals')->insert(['bank_match_id' => $alone, 'reason' => 'It did', 'removed_at' => $at, 'removed_by' => 1]);

        // Finished before the two parking lines came: the check cashed on its last day is its one bank line, and the line ticked at the start is still outstanding.
        $since = DB::table('ledger_lines')->where('account_id', $checking)->where('entry_date', '>', '2027-01-31')->where('entry_date', '<=', '2027-02-02')->where('entry_id', '<=', $last)->pluck('amount_minor')->map(static fn (mixed $minor): int => (int) $minor);
        $statement = static fn (string $key, string $end, array $row): int => DB::table('reconciliations')->insertGetId($row + [
            'account_id' => $checking, 'end_date' => $end, 'straddling_minor' => 0, 'straddling_count' => 0, 'bank_line_count' => 1, 'last_entry_id' => $last, 'last_match_id' => $toOld,
            'request_key' => str_repeat($key, 32), 'finished_at' => $at, 'finished_by' => 1,
        ]);
        $statement('7', '2027-02-02', [
            'closing_minor' => $balance($checking) - (int) $line->amount_minor, 'book_minor' => $balance($checking) + $since->sum(),
            'outstanding_minor' => (int) $line->amount_minor + $since->sum(), 'outstanding_count' => 1 + $since->count(),
        ]);
        $undone = $statement('8', '2027-03-31', ['closing_minor' => 100500, 'book_minor' => 90000, 'outstanding_minor' => -10000, 'outstanding_count' => 1, 'straddling_minor' => 500, 'straddling_count' => 1]);
        DB::table('reconciliation_undos')->insert(['reconciliation_id' => $undone, 'reason' => 'A wrong match', 'undone_at' => $at, 'undone_by' => 1]);

        // A payment received into undeposited funds, paid in less a fee, then returned by the bank and voided the same day.
        [$waiting, $receivables, $fees] = [$account('1050'), (int) DB::table('ledger_accounts')->where('role', 'receivables')->value('id'), $account('6030')];
        $contact = (int) DB::table('contacts')->where('is_customer', true)->orderBy('id')->value('id');
        $entry = static function (string $number, string $date, string $kind, string $type, int $source, string $event, array $lines, ?int $reverses = null) use ($at): int {
            $id = DB::table('ledger_entries')->insertGetId([
                'number' => $number, 'entry_date' => $date, 'kind' => $kind, 'source_type' => $type, 'source_id' => $source, 'source_event' => $event,
                'memo' => 'A deposit for the tests', 'reverses_entry_id' => $reverses, 'posted_at' => $at, 'posted_by' => 1, 'fingerprint' => str_repeat('d', 64),
            ]);

            foreach ($lines as $index => [$account, $amount, $contact]) {
                DB::table('ledger_lines')->insert(['entry_id' => $id, 'line_no' => $index + 1, 'account_id' => $account, 'amount_minor' => $amount, 'contact_id' => $contact, 'memo' => null, 'entry_date' => $date]);
            }

            return $id;
        };
        $payment = (int) DB::table('customer_payments')->max('id') + 1;
        $received = $entry('J-9607', '2027-05-18', 'customer_payment', 'customer_payment', $payment, 'received', [[$waiting, 10000, null], [$receivables, -10000, $contact]]);
        DB::table('customer_payments')->insert([
            'id' => $payment, 'contact_id' => $contact, 'payment_date' => '2027-05-18', 'amount_minor' => 10000, 'method' => 'check', 'reference' => '3107',
            'account_id' => $waiting, 'memo' => null, 'entry_id' => $received, 'request_key' => str_repeat('9', 32), 'recorded_at' => $at, 'recorded_by' => 1,
        ]);
        $deposit = static fn (string $key, int $entryId, array $row): int => DB::table('deposits')->insertGetId($row + [
            'kind' => 'deposit', 'account_id' => $checking, 'deposit_date' => '2027-05-19', 'amount_minor' => 9700, 'memo' => null, 'returned_payment_id' => null,
            'entry_id' => $entryId, 'request_key' => str_repeat($key, 32), 'recorded_at' => $at, 'recorded_by' => 1,
        ]);
        $made = $deposit('8', $entry('J-9608', '2027-05-19', 'deposit', 'deposit', 1, 'made', [[$checking, 9700, null], [$waiting, -10000, null], [$fees, 300, null]]), []);
        $undone = $entry('J-9609', '2027-05-20', 'reversal', 'ledger_entry', $received, 'reversed', [[$waiting, -10000, null], [$receivables, 10000, $contact]], $received);
        DB::table('voids')->insert([
            'document_type' => 'customer_payment', 'document_id' => $payment, 'void_date' => '2027-05-20', 'reason' => 'Returned by the bank',
            'reversal_entry_id' => $undone, 'request_key' => str_repeat('9', 32), 'voided_at' => $at, 'voided_by' => 1,
        ]);
        $returned = $deposit('9', $entry('J-9610', '2027-05-20', 'deposit', 'deposit', 2, 'returned', [[$checking, -10000, null], [$waiting, 10000, null]]), [
            'kind' => 'return', 'deposit_date' => '2027-05-20', 'amount_minor' => 10000, 'returned_payment_id' => $payment,
        ]);
        DB::table('deposit_lines')->insert([
            ['deposit_id' => $made, 'line_no' => 1, 'customer_payment_id' => $payment, 'account_id' => $waiting, 'amount_minor' => 10000, 'memo' => null],
            ['deposit_id' => $made, 'line_no' => 2, 'customer_payment_id' => null, 'account_id' => $fees, 'amount_minor' => -300, 'memo' => 'Fee'],
            ['deposit_id' => $returned, 'line_no' => 1, 'customer_payment_id' => null, 'account_id' => $waiting, 'amount_minor' => 10000, 'memo' => null],
        ]);

        // The match the return was made with, taken off since: its bank line is not among these.
        $gone = $match('9', ['made' => 'returned', 'document_type' => 'deposit', 'document_id' => $returned]);
        DB::table('bank_match_removals')->insert(['bank_match_id' => $gone, 'reason' => 'Another line', 'removed_at' => $at, 'removed_by' => 1]);

        return [
            'bank_accounts' => 1, 'bank_starts' => 2, 'bank_start_items' => 2, 'bank_start_removals' => 1, 'bank_imports' => 2, 'bank_import_removals' => 1, 'bank_lines' => 4,
            'bank_rules' => 1, 'bank_matches' => 3, 'bank_match_lines' => 3, 'bank_match_removals' => 2, 'reconciliations' => 2, 'reconciliation_undos' => 1, 'deposits' => 2, 'deposit_lines' => 3,
        ];
    }
}
