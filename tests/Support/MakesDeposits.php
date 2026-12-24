<?php

namespace Tests\Support;

use App\Banking\BankStartReading;
use App\Banking\Deposits;
use App\Banking\ReturnedPayments;
use App\Invoicing\CustomerPayments;
use App\Invoicing\DocumentVoids;
use App\Invoicing\InvoicingSettings;
use App\Models\BankMatch;
use App\Models\Contact;
use App\Models\CustomerPayment;
use App\Models\Deposit;
use App\Models\DocumentVoid;

/**
 * Short ways to receive payments into undeposited funds, to pay them in and to
 * void either, on the small books of RecordsExpenses (May 10, 2027) with
 * invoicing begun; and to have the bank return one, from its own line.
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
     * The bank takes a payment back on a date, from its own line of an account, which gets a bank start of April 30, 2027
     * when it has none (App\Banking\ReturnedPayments).
     */
    protected function returned(CustomerPayment $payment, string $date, string $code = '1010'): BankMatch
    {
        app(BankStartReading::class)->standing($this->accountId($code)) ?? $this->giveStart($this->startForm(code: $code), "start {$code}");
        [$line] = $this->bankLines([[$date, -$payment->amount_minor, "RETURNED CHECK {$payment->id}"]], $code);

        return app(ReturnedPayments::class)->record($line, $payment, 0);
    }

    /** The return's row a match was made with. */
    protected function returnOf(BankMatch $match): Deposit
    {
        $this->assertSame(['returned', 'deposit'], [$match->made, $match->document_type]);

        return Deposit::query()->findOrFail($match->document_id);
    }

    protected function assertTheBooksHold(): string
    {
        [$exit, $output] = $this->artisanRun('anvil:ledger:check');
        $this->assertSame(0, $exit, $output);

        return $output;
    }
}
