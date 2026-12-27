<?php

namespace Tests\Support;

use App\Banking\BankMatches;
use App\Banking\BankRecordings;
use App\Banking\RecordAs;
use App\Invoicing\CarriedIn;
use App\Invoicing\DocumentVoids;
use App\Models\BankLine;
use App\Models\BankMatch;
use App\Models\Contact;
use App\Models\CustomerPayment;
use App\Models\CustomerRefund;
use App\Models\Deposit;
use App\Models\DocumentVoid;
use App\Models\Expense;
use App\Models\Invoice;
use App\Models\LedgerLine;
use App\Models\Transfer;

/**
 * Short ways to record each of the seven kinds that have a page from a bank line
 * (App\Banking\BankRecordings; the two of bills are BillsAtTheBankTest's), on the small books of MakesDeposits, with what
 * each needs to be there first; and to void what was recorded.
 */
trait RecordsFromBankLines
{
    use MakesDeposits;

    /** @return array<string, array{RecordAs, int}> each kind, and a bank line's amount it fits */
    public static function kinds(): array
    {
        return [
            'an expense' => [RecordAs::Expense, -4200],
            'a vendor\'s refund' => [RecordAs::VendorRefund, 4200],
            'a transfer out' => [RecordAs::Transfer, -4200],
            'a transfer in' => [RecordAs::Transfer, 4200],
            'a sales tax payment' => [RecordAs::SalesTaxPayment, -4200],
            'a customer\'s payment' => [RecordAs::CustomerPayment, 4200],
            'a refund to a customer' => [RecordAs::CustomerRefund, -4200],
            'a deposit' => [RecordAs::Deposit, 4200],
        ];
    }

    protected function choir(): Contact
    {
        return Contact::query()->where('name', 'Westbrook Community Choir')->firstOrFail();
    }

    /** An invoice of the choir's carried in, still owed whole. */
    protected function owed(int $amount): Invoice
    {
        return app(CarriedIn::class)->invoice([
            'contact_id' => $this->choir()->id, 'old_number' => 'OLD-'.random_int(1, PHP_INT_MAX), 'issue_date' => '2027-01-15', 'due_date' => '2027-02-14', 'amount_minor' => $amount,
        ]);
    }

    /**
     * What a person says of a kind beside what the bank says already (the amount, the account and the date), with what it
     * needs written first: tax collected, an invoice, a customer's credit, a payment that waits.
     *
     * @return array<string, mixed>
     */
    protected function fieldsOf(RecordAs $kind, int $amount): array
    {
        $cents = abs($amount);

        return match ($kind) {
            RecordAs::Expense, RecordAs::VendorRefund => ['contact_id' => $this->vendor()->id, 'method' => 'other', 'memo' => 'LINE', 'lines' => [['account_id' => $this->accountId('5010'), 'amount_minor' => $cents]]],
            RecordAs::Transfer => [$amount < 0 ? 'to_account_id' : 'from_account_id' => $this->accountId('1020'), 'memo' => 'LINE'],
            RecordAs::SalesTaxPayment => $this->taxHeld($cents) + ['contact_id' => $this->vendor()->id, 'method' => 'bank_transfer', 'tax_from' => '2027-01-01', 'tax_to' => '2027-03-31', 'tax_paid_over_minor' => $cents, 'lines' => []],
            RecordAs::CustomerPayment => ['contact_id' => $this->choir()->id, 'method' => 'other', 'applications' => [['invoice_id' => $this->owed($cents)->id, 'amount_minor' => $cents]], 'keep_credit' => false],
            RecordAs::CustomerRefund => ['contact_id' => $this->payment($cents)->contact_id, 'method' => 'other'],
            RecordAs::Deposit => ['payments' => [$this->payment($cents)->id], 'lines' => []],
        };
    }

    /** @return array{} */
    private function taxHeld(int $cents): array
    {
        $this->collectTax($cents, '2027-05-01', random_int(1, PHP_INT_MAX));

        return [];
    }

    /** @param array<string, mixed>|null $fields */
    protected function recordFrom(BankLine $line, RecordAs $kind, ?array $fields = null, int $attempt = 0): BankMatch
    {
        return app(BankRecordings::class)->record($line, $kind, $fields ?? $this->fieldsOf($kind, $line->amount_minor), $attempt);
    }

    protected function documentOf(BankMatch $match): Expense|Transfer|CustomerPayment|CustomerRefund|Deposit
    {
        $class = ['expense' => Expense::class, 'transfer' => Transfer::class, 'customer_payment' => CustomerPayment::class, 'customer_refund' => CustomerRefund::class, 'deposit' => Deposit::class][$match->document_type];

        return $class::query()->findOrFail($match->document_id);
    }

    /** Void any of them, dated May 10, 2027 unless said otherwise. */
    protected function voidAny(Expense|Transfer|CustomerPayment|CustomerRefund|Deposit $document, string $date = '2027-05-10'): DocumentVoid
    {
        return match (true) {
            $document instanceof CustomerPayment => $this->voidPayment($document, $date),
            $document instanceof CustomerRefund => app(DocumentVoids::class)->voidRefund($document, $date, 'Entered twice', md5("void refund {$document->id}")),
            $document instanceof Deposit => $this->voidDeposit($document, $date),
            default => $this->voidOf($document, $date),
        };
    }

    /** The money line of an entry on an account. */
    protected function lineOn(int $entryId, string $code = '1010'): LedgerLine
    {
        return LedgerLine::query()->where('entry_id', $entryId)->where('account_id', $this->accountId($code))->sole();
    }

    protected function takeOff(BankMatch $match, ?string $reason = 'A wrong line'): void
    {
        app(BankMatches::class)->takeOff($match, $reason);
    }
}
