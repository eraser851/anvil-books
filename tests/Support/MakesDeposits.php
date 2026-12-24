<?php

namespace Tests\Support;

use App\Banking\Deposits;
use App\Invoicing\CustomerPayments;
use App\Invoicing\DocumentVoids;
use App\Invoicing\InvoicingSettings;
use App\Ledger\EntryInput;
use App\Ledger\LineInput;
use App\Ledger\Posting;
use App\Ledger\Source;
use App\Ledger\VoidChecks;
use App\Models\Contact;
use App\Models\CustomerPayment;
use App\Models\Deposit;
use App\Models\DocumentVoid;
use Illuminate\Support\Facades\DB;

/**
 * Short ways to receive payments into undeposited funds, to pay them in and to
 * void either, on the small books of RecordsExpenses (May 10, 2027) with
 * invoicing begun; and the return of a payment, which no service writes yet,
 * written straight into its tables.
 */
trait MakesDeposits
{
    use MatchesBankLines;

    protected function startDepositBooks(): void
    {
        $this->startExpenseBooks();
        app(InvoicingSettings::class)->change(['start_date' => '2027-02-01']);
    }

    /**
     * A payment's form: $100.00 by check from Westbrook Community Choir into undeposited funds, kept as credit, unless said otherwise.
     *
     * @param  array<string, mixed>  $fields
     * @return array<string, mixed>
     */
    protected function paymentForm(array $fields = []): array
    {
        return $fields + [
            'contact_id' => (int) Contact::query()->where('name', 'Westbrook Community Choir')->value('id'), 'payment_date' => '2027-05-03', 'amount_minor' => 10000,
            'method' => 'check', 'reference' => null, 'account_id' => $this->accountId('1050'), 'memo' => null, 'applications' => [], 'keep_credit' => true,
        ];
    }

    protected function payment(int $amount = 10000, string $date = '2027-05-03', string $code = '1050'): CustomerPayment
    {
        return app(CustomerPayments::class)->record($this->paymentForm(['amount_minor' => $amount, 'payment_date' => $date, 'account_id' => $this->accountId($code)]), md5('payment '.random_int(0, PHP_INT_MAX)));
    }

    protected function voidPayment(CustomerPayment $payment, string $date = '2027-05-10', string $reason = 'Entered twice', ?string $key = null): DocumentVoid
    {
        return app(DocumentVoids::class)->voidPayment($payment, $date, $reason, md5($key ?? "void payment {$payment->id}"));
    }

    /**
     * A deposit's form: into checking on May 5, 2027, unless said otherwise.
     *
     * @param  list<CustomerPayment|int|string|null>  $payments
     * @param  list<array{0: string|null, 1: int|null, 2?: string|null}>  $lines  account code, amount, memo
     * @param  array<string, mixed>  $fields
     * @return array<string, mixed>
     */
    protected function depositForm(array $payments, array $lines = [], array $fields = []): array
    {
        return $fields + [
            'deposit_date' => '2027-05-05',
            'account_id' => $this->accountId('1010'),
            'payments' => array_map(static fn (mixed $payment): mixed => $payment instanceof CustomerPayment ? $payment->id : $payment, $payments),
            'lines' => array_map(fn (array $line): array => ['account_id' => $line[0] === null ? null : $this->accountId($line[0]), 'amount_minor' => $line[1], 'memo' => $line[2] ?? null], $lines),
            'memo' => null,
        ];
    }

    /** @param array<string, mixed> $form */
    protected function deposit(array $form, ?string $key = null): Deposit
    {
        return app(Deposits::class)->record($form, md5($key ?? 'deposit '.random_int(0, PHP_INT_MAX)));
    }

    protected function voidDeposit(Deposit $deposit, ?string $date = '2027-05-10', string $reason = 'Entered twice', ?string $key = null): DocumentVoid
    {
        return app(Deposits::class)->void($deposit, $date, $reason, md5($key ?? "void deposit {$deposit->id}"));
    }

    /**
     * A stand-in for the bank import plan's order step 10: the return's own
     * entry and rows (R14), as the bank took a payment back. The payment's
     * void, which goes with it, is not written here.
     */
    protected function returnRow(CustomerPayment $payment, string $date, string $code = '1010', ?string $memo = null): Deposit
    {
        $id = (int) DB::table('deposits')->max('id') + 1;
        $entry = app(Posting::class)->post(new EntryInput(new Source('deposit', $id, 'returned'), $date, $memo ?? "Return {$id}", 'deposit', [
            new LineInput($this->accountId($code), -$payment->amount_minor), new LineInput($payment->account_id, $payment->amount_minor),
        ]));
        DB::table('deposits')->insert([
            'id' => $id, 'kind' => 'return', 'account_id' => $this->accountId($code), 'deposit_date' => $date, 'amount_minor' => $payment->amount_minor, 'memo' => null,
            'returned_payment_id' => $payment->id, 'entry_id' => $entry->id, 'request_key' => md5("return {$id}"), 'recorded_at' => "{$date} 12:00:00", 'recorded_by' => 1,
        ]);
        DB::table('deposit_lines')->insert(['deposit_id' => $id, 'line_no' => 1, 'customer_payment_id' => null, 'account_id' => $payment->account_id, 'amount_minor' => $payment->amount_minor, 'memo' => null]);

        return Deposit::query()->findOrFail($id);
    }

    /**
     * The same stand-in for the void of a payment in a deposit that stands,
     * which only a returned payment may have: the payment's own void, asked
     * with no registered rule. The app has no way to do this yet.
     */
    protected function voidPastItsDeposit(CustomerPayment|int $payment, string $date, string $reason, string $key): DocumentVoid
    {
        $checks = app(VoidChecks::class);
        app()->instance(VoidChecks::class, new VoidChecks);

        try {
            return app(DocumentVoids::class)->voidPayment($payment, $date, $reason, $key);
        } finally {
            app()->instance(VoidChecks::class, $checks);
        }
    }

    protected function assertTheBooksHold(): string
    {
        [$exit, $output] = $this->artisanRun('anvil:ledger:check');
        $this->assertSame(0, $exit, $output);

        return $output;
    }
}
