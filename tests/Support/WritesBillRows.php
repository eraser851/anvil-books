<?php

namespace Tests\Support;

use App\Models\BillPayment;
use App\Models\VendorBill;
use App\Models\VendorCredit;
use App\Models\VendorCreditRefund;
use Illuminate\Support\Facades\DB;

/**
 * Writes a few rows into every table of bills, straight with DB::table(), on
 * top of the ledger fixture (WritesTheLarkspurLedger, called first): the
 * payables start date, May 1, 2027, and one vendor's terms; for that vendor a
 * carried-in bill and credit, a bill, a credit for it, a credit recorded
 * wrongly and its corrected copy, a payment of both bills that left something
 * over, and two refunds, one of them void; for a second vendor a bill and a
 * payment recorded wrongly, void, and their corrected copies. Every document
 * has its entry with its lines, and every void its reversal, all dated in May
 * 2027 after the fixture's last entry, so BillsCheck finds nothing wrong here.
 *
 * This is not a bills service: it is rows shaped as section I of the bills
 * plan says, so the insert-only, guard pack, check, export, import and backup
 * tests have something in every table.
 */
trait WritesBillRows
{
    /** @return array<string, int> each table of bills => how many rows were written */
    protected function writeBillRows(): array
    {
        $at = '2027-05-20 12:00:00';
        $account = static fn (string $code): int => (int) DB::table('ledger_accounts')->where('code', $code)->value('id');
        [$checking, $payables, $parts, $office] = [$account('1010'), $account('2100'), $account('5010'), $account('6050')];
        [$vendor, $other] = DB::table('contacts')->where('is_vendor', true)->orderBy('id')->limit(2)->pluck('id')->map(static fn (mixed $id): int => (int) $id)->all();
        $number = 9700;

        DB::table('payables_settings')->insert(['id' => 1, 'start_date' => '2027-05-01', 'created_at' => $at, 'updated_at' => $at]);
        DB::table('contacts')->where('id', $vendor)->update(['vendor_terms_days' => 30]);

        // An entry with its lines, each [account, amount], all of one vendor.
        $entry = static function (string $date, string $kind, string $type, int $source, string $event, int $contact, array $lines, ?int $reverses = null) use ($at, &$number): int {
            $id = DB::table('ledger_entries')->insertGetId([
                'number' => 'J-'.++$number, 'entry_date' => $date, 'kind' => $kind, 'source_type' => $type, 'source_id' => $source, 'source_event' => $event,
                'memo' => "A {$kind} for the tests", 'reverses_entry_id' => $reverses, 'posted_at' => $at, 'posted_by' => 1, 'fingerprint' => str_repeat('d', 64),
            ]);

            foreach ($lines as $index => [$on, $amount]) {
                DB::table('ledger_lines')->insert(['entry_id' => $id, 'line_no' => $index + 1, 'account_id' => $on, 'amount_minor' => $amount, 'contact_id' => $contact, 'memo' => null, 'entry_date' => $date]);
            }

            return $id;
        };
        $kept = static fn (string $key): array => ['request_key' => md5("bill rows {$key}"), 'recorded_at' => $at, 'recorded_by' => 1];

        // A bill or a credit, its lines (each [account, amount]) and its entry; none of the last two when carried in.
        $document = static function (string $type, int $id, int $contact, string $date, array $lines, array $row) use ($entry, $kept, $payables): void {
            $isBill = $type === VendorBill::DOCUMENT_TYPE;
            $way = $isBill ? 1 : -1;
            $total = $row['total_minor'] ?? array_sum(array_column($lines, 1));
            DB::table($isBill ? 'vendor_bills' : 'vendor_credits')->insert($row + [
                'id' => $id, 'kind' => $isBill ? VendorBill::KIND_BILL : VendorCredit::KIND_VENDOR_CREDIT, 'contact_id' => $contact, 'number' => null, 'total_minor' => $total, 'memo' => null,
                'entry_id' => $lines === [] ? null : $entry($date, $type, $type, $id, 'recorded', $contact, [[$payables, -$way * $total], ...array_map(static fn (array $line): array => [$line[0], $way * $line[1]], $lines)]),
            ] + ($isBill ? ['bill_date' => $date, 'copied_from_vendor_bill_id' => null] : ['credit_date' => $date, 'vendor_bill_id' => null, 'copied_from_vendor_credit_id' => null]) + $kept("{$type} {$id}"));

            foreach ($lines as $index => [$on, $amount]) {
                DB::table($isBill ? 'vendor_bill_lines' : 'vendor_credit_lines')->insert([$isBill ? 'vendor_bill_id' : 'vendor_credit_id' => $id, 'line_no' => $index + 1, 'account_id' => $on, 'amount_minor' => $amount, 'memo' => null]);
            }
        };
        $void = static function (string $type, int $id, string $table, string $date) use ($entry, $at): void {
            $was = DB::table('ledger_entries')->find((int) DB::table($table)->where('id', $id)->value('entry_id'));
            $lines = DB::table('ledger_lines')->where('entry_id', $was->id)->orderBy('line_no')->get();
            DB::table('voids')->insert([
                'document_type' => $type, 'document_id' => $id, 'void_date' => $date, 'reason' => 'The wrong amount', 'request_key' => md5("bill rows void {$type}"), 'voided_at' => $at, 'voided_by' => 1,
                'reversal_entry_id' => $entry($date, 'reversal', 'ledger_entry', $was->id, 'reversed', (int) $lines[0]->contact_id, $lines->map(static fn (object $line): array => [(int) $line->account_id, -(int) $line->amount_minor])->all(), $was->id),
            ]);
        };

        $document('vendor_bill', 1, $vendor, '2027-04-20', [], ['kind' => 'carried_in', 'number' => 'K-1', 'due_date' => '2027-05-20', 'total_minor' => 5000]);
        // A line below zero is a discount on the same bill.
        $document('vendor_bill', 2, $vendor, '2027-05-04', [[$parts, 32000], [$parts, -760]], ['number' => 'K-2', 'due_date' => '2027-06-03', 'memo' => 'Strings']);
        $document('vendor_bill', 3, $other, '2027-05-05', [[$office, 10000]], ['number' => '77', 'due_date' => '2027-05-05']);
        $void('vendor_bill', 3, 'vendor_bills', '2027-05-06');
        $document('vendor_bill', 4, $other, '2027-05-05', [[$office, 12000]], ['number' => '77', 'due_date' => '2027-05-05', 'copied_from_vendor_bill_id' => 3]);

        $document('vendor_credit', 1, $vendor, '2027-05-07', [[$parts, 4680]], ['number' => 'KC-1', 'vendor_bill_id' => 2]);
        $document('vendor_credit', 2, $vendor, '2027-04-25', [], ['kind' => 'carried_in', 'total_minor' => 3000]);
        $document('vendor_credit', 3, $vendor, '2027-05-08', [[$parts, 2000]], []);
        $void('vendor_credit', 3, 'vendor_credits', '2027-05-08');
        $document('vendor_credit', 4, $vendor, '2027-05-08', [[$parts, 2500]], ['copied_from_vendor_credit_id' => 3]);

        $payment = static function (int $id, int $contact, string $date, int $amount, array $row = []) use ($entry, $kept, $checking, $payables): void {
            DB::table('bill_payments')->insert($row + [
                'id' => $id, 'contact_id' => $contact, 'payment_date' => $date, 'account_id' => $checking, 'amount_minor' => $amount, 'method' => 'check', 'reference' => (string) (1300 + $id), 'memo' => null,
                'copied_from_bill_payment_id' => null, 'entry_id' => $entry($date, 'bill_payment', BillPayment::DOCUMENT_TYPE, $id, 'paid', $contact, [[$checking, -$amount], [$payables, $amount]]),
            ] + $kept("payment {$id}"));
        };
        $payment(1, $vendor, '2027-05-10', 30000);
        $payment(2, $other, '2027-05-11', 10000);
        $void('bill_payment', 2, 'bill_payments', '2027-05-12');
        $payment(3, $other, '2027-05-12', 12000, ['copied_from_bill_payment_id' => 2]);

        // What settled what. The payment of two bills wrote two rows with its key; the void's release has the void's.
        $applied = static fn (int $id, int $bill, string $from, int $fromId, int $amount, string $date, string $key, int $line = 1, array $row = []): bool => DB::table('bill_applications')->insert($row + [
            'id' => $id, 'vendor_bill_id' => $bill, 'from_type' => $from, 'from_id' => $fromId, 'amount_minor' => $amount, 'applied_date' => $date, 'reason' => null, 'releases_application_id' => null,
            'line_no' => $line,
        ] + $kept($key));
        $applied(1, 1, 'payment', 1, 5000, '2027-05-10', 'payment 1');
        $applied(2, 2, 'payment', 1, 20000, '2027-05-10', 'payment 1', 2);
        $applied(3, 2, 'credit', 1, 4680, '2027-05-07', 'vendor_credit 1');
        $applied(4, 4, 'payment', 2, 10000, '2027-05-11', 'payment 2');
        $applied(5, 4, 'payment', 2, -10000, '2027-05-12', 'void bill_payment', 1, ['reason' => 'The wrong amount', 'releases_application_id' => 4]);
        $applied(6, 4, 'payment', 3, 12000, '2027-05-12', 'payment 3');

        $refund = static function (int $id, string $date, array $draws) use ($entry, $kept, $vendor, $checking, $payables): void {
            $amount = array_sum(array_column($draws, 2));
            DB::table('vendor_credit_refunds')->insert([
                'id' => $id, 'contact_id' => $vendor, 'refund_date' => $date, 'account_id' => $checking, 'amount_minor' => $amount, 'method' => 'bank_transfer', 'reference' => null, 'memo' => null,
                'entry_id' => $entry($date, 'vendor_credit_refund', VendorCreditRefund::DOCUMENT_TYPE, $id, 'refunded', $vendor, [[$checking, $amount], [$payables, -$amount]]),
            ] + $kept("refund {$id}"));

            foreach ($draws as [$from, $fromId, $drawn]) {
                DB::table('vendor_credit_draws')->insert(['refund_id' => $id, 'from_type' => $from, 'from_id' => $fromId, 'amount_minor' => $drawn]);
            }
        };
        // One draws on a carried-in credit and on what a payment left over.
        $refund(1, '2027-05-14', [['credit', 2, 3000], ['payment', 1, 2500]]);
        $refund(2, '2027-05-15', [['credit', 4, 2500]]);
        $void('vendor_credit_refund', 2, 'vendor_credit_refunds', '2027-05-17');

        return [
            'vendor_bills' => 4, 'vendor_bill_lines' => 4, 'vendor_credits' => 4, 'vendor_credit_lines' => 3, 'bill_payments' => 3, 'bill_applications' => 6,
            'vendor_credit_refunds' => 2, 'vendor_credit_draws' => 3, 'payables_settings' => 1,
        ];
    }
}
