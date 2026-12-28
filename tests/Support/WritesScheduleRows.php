<?php

namespace Tests\Support;

use Illuminate\Support\Facades\DB;

/**
 * Rows of the schedules' three tables as the recurring documents plan's section
 * N shapes them, written straight into the tables: a schedule of each kind, one
 * with a last date, one with a number of times and one retired; their lines,
 * one amount left empty; and an answer of each sort, one date answered twice.
 * What the answers name is not there, so these are for the tables, not for what
 * reads them. Used with WritesTheLarkspurLedger.
 */
trait WritesScheduleRows
{
    /** @return array<string, int> each table of schedules => how many rows were written */
    protected function writeScheduleRows(): array
    {
        $at = '2027-05-20 12:00:00';
        $account = static fn (string $code): int => (int) DB::table('ledger_accounts')->where('code', $code)->value('id');
        $customer = (int) DB::table('contacts')->where('is_customer', true)->orderBy('id')->value('id');
        $vendor = (int) DB::table('contacts')->where('is_vendor', true)->orderBy('id')->value('id');
        $item = DB::table('items')->insertGetId([
            'name' => 'Monthly visit', 'description' => 'Piano tuning', 'unit_price_minor' => 16500, 'account_id' => $account('4010'),
            'taxable' => false, 'retired_at' => null, 'created_at' => $at, 'updated_at' => $at,
        ]);

        $schedule = static fn (string $kind, string $name, array $row): int => (int) DB::table('schedules')->insertGetId($row + [
            'kind' => $kind, 'name' => $name, 'contact_id' => null, 'every' => 1, 'unit' => 'month', 'first_date' => '2027-01-31', 'last_date' => null, 'times' => null,
            'memo' => null, 'account_id' => null, 'method' => null, 'version' => 1, 'retired_at' => null, 'form_key' => null, 'created_by' => 1, 'created_at' => $at, 'updated_at' => $at,
        ]);
        $line = static fn (int $of, int $no, array $row): bool => DB::table('schedule_lines')->insert($row + [
            'schedule_id' => $of, 'line_no' => $no, 'item_id' => null, 'account_id' => null, 'contact_id' => null, 'description' => null,
            'quantity' => null, 'unit_price_minor' => null, 'amount_minor' => null, 'taxable' => false, 'memo' => null,
        ]);
        $answer = static fn (int $of, string $due, int $attempt, string $answer, ?string $type = null, ?int $document = null, ?string $reason = null): bool => DB::table('schedule_occurrences')->insert([
            'schedule_id' => $of, 'due_date' => $due, 'attempt' => $attempt, 'answer' => $answer, 'document_type' => $type, 'document_id' => $document,
            'reason' => $reason, 'recorded_at' => $at, 'recorded_by' => 1,
        ]);

        $rent = $schedule('bill', 'Rent', ['contact_id' => $vendor, 'memo' => 'Workshop rent', 'last_date' => '2028-01-31', 'form_key' => '0f0e0d0c-0b0a-4908-8706-050403020100']);
        $line($rent, 1, ['account_id' => $account('6010'), 'amount_minor' => 85000, 'memo' => 'Workshop rent']);
        $draw = $schedule('expense', "Owner's draw", ['account_id' => $account('1020'), 'method' => 'bank_transfer', 'every' => 2, 'unit' => 'week', 'version' => 3]);
        $line($draw, 1, ['account_id' => $account('3020')]);
        $used = $schedule('journal', 'Insurance used', ['times' => 12]);
        $line($used, 1, ['account_id' => $account('6020'), 'amount_minor' => 5350]);
        $line($used, 2, ['account_id' => $account('1300'), 'amount_minor' => -5350, 'contact_id' => $vendor]);
        $visit = $schedule('invoice', 'Monthly tuning', ['contact_id' => $customer, 'version' => 2, 'retired_at' => $at]);
        $line($visit, 1, ['item_id' => $item, 'account_id' => $account('4010'), 'description' => 'Piano tuning', 'quantity' => '1.2500', 'unit_price_minor' => 16500, 'taxable' => true]);

        $answer($rent, '2027-01-31', 1, 'made', 'vendor_bill', 1);
        $answer($rent, '2027-01-31', 2, 'made', 'vendor_bill', 2);
        $answer($draw, '2027-01-31', 1, 'linked', 'expense', 1);
        $answer($draw, '2027-02-14', 1, 'skipped', null, null, 'Nothing was taken.');
        $answer($used, '2027-01-31', 1, 'made', 'journal_draft', 1);
        $answer($visit, '2027-01-31', 1, 'made', 'invoice_draft', 1);

        return ['schedules' => 4, 'schedule_lines' => 5, 'schedule_occurrences' => 6];
    }
}
