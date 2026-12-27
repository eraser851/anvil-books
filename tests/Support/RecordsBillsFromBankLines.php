<?php

namespace Tests\Support;

use App\Banking\RecordAs;
use App\Banking\ReturnedPayments;
use App\Invoicing\InvoicingSettings;
use App\Models\BankLine;
use App\Models\BankMatch;
use App\Models\BillPayment;
use App\Models\VendorBill;
use App\Models\VendorCreditRefund;
use Illuminate\Support\Facades\DB;

/**
 * Bills and the bank together: the small books of RecordsBills with invoicing
 * begun and a bank start on checking, and short ways to record the two kinds of
 * bills from a bank line, and to have the bank return a payment of bills.
 */
trait RecordsBillsFromBankLines
{
    use RecordsBills, RecordsFromBankLines {
        RecordsBills::rowsWritten insteadof RecordsFromBankLines;
        RecordsBills::owed insteadof RecordsFromBankLines;
        RecordsFromBankLines::takeOff insteadof RecordsBills;
        RecordsFromBankLines::digestOfTheBank as private digestWithoutBills;
    }

    protected function startBillsAtTheBank(): void
    {
        $this->startBillBooks();
        app(InvoicingSettings::class)->change(['start_date' => '2027-02-01']);
        $this->giveStart($this->startForm());
    }

    /** @return array<string, array{RecordAs, int}> each of the two, and a bank line's amount it fits */
    public static function kindsOfBills(): array
    {
        return ['a bill payment' => [RecordAs::BillPayment, -5000], 'a vendor\'s refund of a credit' => [RecordAs::VendorCreditRefund, 2000]];
    }

    /** A bill of May 5 from Keyline, unless said otherwise. */
    protected function billOf(int $amount = 5000, string $date = '2027-05-05'): VendorBill
    {
        return $this->recordBill($this->billForm(['bill_date' => $date, 'total_minor' => $amount]), 'bill '.random_int(0, PHP_INT_MAX));
    }

    /**
     * What a person says of either kind beside what the bank says, with the bill or the credit it needs written first.
     *
     * @return array<string, mixed>
     */
    protected function fieldsOfBills(RecordAs $kind, int $amount): array
    {
        $cents = abs($amount);

        return ['contact_id' => $this->vendor()->id, 'method' => 'other', 'memo' => 'LINE'] + ($kind === RecordAs::BillPayment
            ? ['applications' => [['vendor_bill_id' => $this->billOf($cents)->id, 'amount_minor' => $cents]], 'keep_credit' => false]
            : ['draws' => [self::drawnFrom($this->recordCredit($this->creditForm(['credit_date' => '2027-05-05', 'total_minor' => $cents]), 'credit '.random_int(0, PHP_INT_MAX)), $cents)]]);
    }

    protected function madeOf(BankMatch $match): BillPayment|VendorCreditRefund
    {
        $class = [BillPayment::DOCUMENT_TYPE => BillPayment::class, VendorCreditRefund::DOCUMENT_TYPE => VendorCreditRefund::class][$match->document_type];

        return $class::query()->findOrFail($match->document_id);
    }

    /** A payment of $50.00 to Keyline from checking on May 5, over a bill of that much, unless said otherwise. */
    protected function paidBills(int $amount = 5000, string $date = '2027-05-05', string $code = '1010'): BillPayment
    {
        $form = $this->billPaymentForm(['payment_date' => $date, 'amount_minor' => $amount, 'account_id' => $this->accountId($code), 'method' => 'other'], [[$this->billOf($amount, max('2027-05-01', min($date, '2027-05-05'))), $amount]]);

        return $this->payBills($form, 'payment '.random_int(0, PHP_INT_MAX));
    }

    protected function bankReturns(BankLine $line, BillPayment $payment, int $attempt = 0): BankMatch
    {
        return app(ReturnedPayments::class)->record($line, $payment, $attempt);
    }

    /** One digest of every row the bank or bills may write. */
    protected function digestOfTheBank(): string
    {
        $rows = [$this->digestWithoutBills()];

        foreach (['vendor_bills', 'vendor_bill_lines', 'vendor_credits', 'vendor_credit_lines', 'bill_payments', 'bill_applications', 'vendor_credit_refunds', 'vendor_credit_draws'] as $table) {
            $rows[$table] = DB::table($table)->orderBy('id')->get()->all();
        }

        return hash('sha256', (string) json_encode($rows, JSON_THROW_ON_ERROR));
    }
}
