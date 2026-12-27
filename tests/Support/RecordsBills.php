<?php

namespace Tests\Support;

use App\Bills\BillPayments;
use App\Bills\Bills;
use App\Bills\BillSettlements;
use App\Bills\BillVoids;
use App\Bills\CarriedIn;
use App\Bills\CreditUses;
use App\Bills\PayablesSettings;
use App\Bills\VendorCreditRefunds;
use App\Bills\VendorCredits;
use App\Expenses\Vendors;
use App\Models\BillApplication;
use App\Models\BillPayment;
use App\Models\DocumentVoid;
use App\Models\VendorBill;
use App\Models\VendorCredit;
use App\Models\VendorCreditRefund;
use Illuminate\Support\Facades\DB;

/**
 * Small books for the bills tests: those of the expenses tests
 * (RecordsExpenses), bills started on May 1, 2027, the day May 10, 2027 and
 * Keyline's terms 30 days; and short ways to record a bill, to carry one in,
 * to record what settles one, to void any of them, and to read what is owed and
 * left. applied() writes a row of bill_applications straight into its table,
 * for a test that wants one without the document it names.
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

    /**
     * A payment's form: $50.00 to Keyline from checking, over these bills, unless said otherwise.
     *
     * @param  array<string, mixed>  $fields
     * @param  list<array{0: VendorBill, 1: int}>  $bills  each with what is paid of it
     * @return array<string, mixed>
     */
    protected function billPaymentForm(array $fields = [], array $bills = []): array
    {
        return $fields + [
            'contact_id' => $this->vendor()->id,
            'payment_date' => '2027-05-10',
            'account_id' => $this->accountId('1010'),
            'amount_minor' => 5000,
            'method' => 'check',
            'reference' => null,
            'memo' => null,
            'applications' => array_map(static fn (array $of): array => ['vendor_bill_id' => $of[0]->id, 'amount_minor' => $of[1]], $bills),
            'keep_credit' => false,
        ];
    }

    /** @param array<string, mixed> $form */
    protected function payBills(array $form, string $key): BillPayment
    {
        return app(BillPayments::class)->record($form, md5($key));
    }

    /**
     * A vendor credit's form: $20.00 from Keyline for no bill, all on 5010 Parts used, unless said otherwise.
     *
     * @param  array<string, mixed>  $fields
     * @param  list<array{0: string|null, 1: int|null, 2?: string|null}>|null  $lines  account code, amount, memo
     * @return array<string, mixed>
     */
    protected function creditForm(array $fields = [], ?array $lines = null): array
    {
        $total = $fields['total_minor'] ?? 2000;

        return $fields + [
            'contact_id' => $this->vendor()->id,
            'number' => null,
            'credit_date' => '2027-05-10',
            'vendor_bill_id' => null,
            'total_minor' => $total,
            'memo' => null,
            'lines' => $this->expenseForm([], $lines ?? [['5010', $total]])['lines'],
        ];
    }

    /** @param array<string, mixed> $form */
    protected function recordCredit(array $form, string $key): VendorCredit
    {
        return app(VendorCredits::class)->record($form, md5($key));
    }

    /** @return array{from_type: string, from_id: int, amount_minor: int} what a form takes from a payment or a credit */
    protected static function drawnFrom(BillPayment|VendorCredit $source, int $amount): array
    {
        return ['from_type' => BillSettlements::typeOf($source), 'from_id' => $source->id, 'amount_minor' => $amount];
    }

    /**
     * The form that uses what Keyline holds, on May 10 unless said otherwise.
     *
     * @param  list<array{0: BillPayment|VendorCredit, 1: VendorBill, 2: int}>  $uses
     * @param  array<string, mixed>  $fields
     * @return array<string, mixed>
     */
    protected function useForm(array $uses, array $fields = []): array
    {
        return $fields + ['contact_id' => $this->vendor()->id, 'applied_date' => '2027-05-10', 'uses' => array_map(static fn (array $of): array => self::drawnFrom($of[0], $of[2]) + ['vendor_bill_id' => $of[1]->id], $uses)];
    }

    /** One use of a payment's rest or of a credit, on May 10 unless said otherwise. */
    protected function useOn(BillPayment|VendorCredit $source, VendorBill $bill, int $amount, string $key, string $date = '2027-05-10'): BillApplication
    {
        return app(CreditUses::class)->record($this->useForm([[$source, $bill, $amount]], ['applied_date' => $date]), md5($key))[0];
    }

    protected function takeOff(BillApplication $application, ?string $date = '2027-05-10', string $reason = 'The wrong bill', ?string $key = null): BillApplication
    {
        return app(CreditUses::class)->takeOff($application, $date, $reason, md5($key ?? "take off {$application->id}"));
    }

    /**
     * A credit refund's form: what Keyline sends to checking, the draws added up, unless said otherwise.
     *
     * @param  list<array{0: BillPayment|VendorCredit, 1: int}>  $draws
     * @param  array<string, mixed>  $fields
     * @return array<string, mixed>
     */
    protected function creditRefundForm(array $draws, array $fields = []): array
    {
        return $fields + [
            'contact_id' => $this->vendor()->id,
            'refund_date' => '2027-05-10',
            'account_id' => $this->accountId('1010'),
            'amount_minor' => array_sum(array_column($draws, 1)),
            'method' => 'bank_transfer',
            'reference' => null,
            'memo' => null,
            'draws' => array_map(static fn (array $of): array => self::drawnFrom($of[0], $of[1]), $draws),
        ];
    }

    /** @param array<string, mixed> $form */
    protected function refundCredit(array $form, string $key): VendorCreditRefund
    {
        return app(VendorCreditRefunds::class)->record($form, md5($key));
    }

    /** Void any of the four documents of bills, dated May 10, 2027 unless said otherwise. */
    protected function voidIt(VendorBill|BillPayment|VendorCredit|VendorCreditRefund $document, ?string $date = '2027-05-10', string $reason = 'Entered twice', ?string $key = null): DocumentVoid
    {
        $voids = app(BillVoids::class);
        $key = md5($key ?? "void {$document->label()}");

        return match (true) {
            $document instanceof VendorBill => $voids->voidBill($document, $date, $reason, $key),
            $document instanceof BillPayment => $voids->voidPayment($document, $date, $reason, $key),
            $document instanceof VendorCredit => $voids->voidCredit($document, $date, $reason, $key),
            default => $voids->voidRefund($document, $date, $reason, $key),
        };
    }

    protected function owed(VendorBill $bill, string $date = '2027-05-10'): int
    {
        return app(BillSettlements::class)->owedOn($bill, $date);
    }

    protected function left(BillPayment|VendorCredit $source, string $date = '2027-05-10'): int
    {
        return app(BillSettlements::class)->leftOn($source, $date);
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

        foreach (['vendor_bills', 'vendor_bill_lines', 'vendor_credits', 'vendor_credit_lines', 'bill_payments', 'bill_applications', 'vendor_credit_refunds', 'vendor_credit_draws', 'payables_settings'] as $table) {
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
