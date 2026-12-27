<?php

namespace Tests\Support;

use App\Bills\Bills;
use App\Bills\BillVoids;
use App\Bills\CarriedIn;
use App\Bills\PayablesSettings;
use App\Expenses\Vendors;
use App\Models\BillApplication;
use App\Models\DocumentVoid;
use App\Models\VendorBill;
use App\Models\VendorCredit;
use Illuminate\Support\Facades\DB;

/**
 * Small books for the bills tests: those of the expenses tests
 * (RecordsExpenses), bills started on May 1, 2027, the day May 10, 2027 and
 * Keyline's terms 30 days; and short ways to record a bill, to carry one in,
 * and to void one. Nothing applies a payment or a credit to a bill yet, so
 * applied() writes such a row straight into its table.
 */
trait RecordsBills
{
    use RecordsExpenses {
        rowsWritten as private rowsOfExpenses;
    }

    protected function startBillBooks(): void
    {
        $this->startExpenseBooks();
        app(PayablesSettings::class)->setStartDate('2027-05-01');
        app(Vendors::class)->setTerms($this->vendor(), 30);
    }

    /**
     * A bill's form: $50.00 from Keyline, all on 5010 Parts used, unless said otherwise.
     *
     * @param  array<string, mixed>  $fields
     * @param  list<array{0: string|null, 1: int|null, 2?: string|null}>|null  $lines  account code, amount, memo
     * @return array<string, mixed>
     */
    protected function billForm(array $fields = [], ?array $lines = null): array
    {
        $total = $fields['total_minor'] ?? 5000;

        return $fields + [
            'contact_id' => $this->vendor()->id,
            'number' => null,
            'bill_date' => '2027-05-10',
            'due_date' => null,
            'total_minor' => $total,
            'memo' => null,
            'lines' => $this->expenseForm([], $lines ?? [['5010', $total]])['lines'],
        ];
    }

    /** @param array<string, mixed> $form */
    protected function recordBill(array $form, string $key): VendorBill
    {
        return app(Bills::class)->record($form, md5($key));
    }

    /** What Keyline was owed before May 1, 2027: $80.00, unless said otherwise. @param array<string, mixed> $fields */
    protected function carryInABill(array $fields = [], string $key = 'carried in'): VendorBill
    {
        return app(CarriedIn::class)->bill($fields + ['contact_id' => $this->vendor()->id, 'number' => 'K-1', 'bill_date' => '2027-04-20', 'due_date' => null, 'total_minor' => 8000, 'memo' => null], md5($key));
    }

    /** A credit of Keyline's from before May 1, 2027: $20.00, unless said otherwise. @param array<string, mixed> $fields */
    protected function carryInACredit(array $fields = [], string $key = 'carried in credit'): VendorCredit
    {
        return app(CarriedIn::class)->credit($fields + ['contact_id' => $this->vendor()->id, 'number' => 'KC-1', 'credit_date' => '2027-04-22', 'total_minor' => 2000, 'memo' => null], md5($key));
    }

    protected function voidBill(VendorBill $bill, ?string $date = '2027-05-10', string $reason = 'Entered twice', ?string $key = null): DocumentVoid
    {
        return app(BillVoids::class)->voidBill($bill, $date, $reason, md5($key ?? "void {$bill->label()}"));
    }

    /** A row of bill_applications, straight into the table: a payment or a credit put on a bill, or (below zero) taken off. */
    protected function applied(VendorBill $bill, string $from, int $fromId, int $amount, string $date, ?int $releases = null): int
    {
        return (int) BillApplication::query()->create([
            'vendor_bill_id' => $bill->id, 'from_type' => $from, 'from_id' => $fromId, 'amount_minor' => $amount, 'applied_date' => $date, 'reason' => null, 'releases_application_id' => $releases,
            'request_key' => md5("applied {$bill->id} {$from} {$fromId} {$amount} {$date}"), 'line_no' => 1, 'recorded_at' => '2027-05-10 12:00:00', 'recorded_by' => 1,
        ])->id;
    }

    /** @return array<string, int> as RecordsExpenses', with the tables of bills */
    protected function rowsWritten(): array
    {
        $counts = $this->rowsOfExpenses();

        foreach (['vendor_bills', 'vendor_bill_lines', 'vendor_credits', 'vendor_credit_lines', 'bill_applications', 'payables_settings'] as $table) {
            $counts[$table] = DB::table($table)->count();
        }

        return $counts;
    }

    /** anvil:documents:check and anvil:ledger:check both pass; the first one's output. */
    protected function assertTheBooksCheck(string $what = ''): string
    {
        [$exit, $output] = $this->artisanRun('anvil:ledger:check');
        $this->assertSame(0, $exit, "{$what}: {$output}");
        [$exit, $output] = $this->artisanRun('anvil:documents:check');
        $this->assertSame(0, $exit, "{$what}: {$output}");

        return $output;
    }
}
