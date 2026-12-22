<?php

namespace Tests\Support;

use App\Contacts\Contacts;
use App\Expenses\Expenses;
use App\Expenses\ExpenseVoids;
use App\Expenses\ReceiptStore;
use App\Expenses\SalesTaxPayments;
use App\Expenses\Transfers;
use App\Expenses\VendorRefunds;
use App\Ledger\EntryInput;
use App\Ledger\LineInput;
use App\Ledger\Posting;
use App\Ledger\Refused;
use App\Ledger\Source;
use App\Models\Contact;
use App\Models\DocumentVoid;
use App\Models\Expense;
use App\Models\LedgerEntry;
use App\Models\Transfer;
use Closure;
use Illuminate\Support\Facades\DB;

/**
 * Small books for the expenses tests: the ledger fixture written straight into
 * its tables, the owner signed in, the day May 10, 2027 (the books are closed
 * through December 31, 2026), and short ways to record an expense, a refund, a
 * sales tax payment or a transfer, to void one, and to read what was written.
 */
trait RecordsExpenses
{
    use SetsUpLarkspurInvoicing;

    protected function startExpenseBooks(): void
    {
        $this->signInTheInvoicingOwner();
        $this->writeTheLarkspurLedger();
        $this->travelTo('2027-05-10 12:00:00');
    }

    protected function vendor(string $name = 'Keyline Parts Supply'): Contact
    {
        return Contact::query()->where('name', $name)->firstOrFail();
    }

    /**
     * An expense's form: $50.00 on the card to Keyline, all on 5010 Parts used, unless said otherwise.
     *
     * @param  array<string, mixed>  $fields
     * @param  list<array{0: string|null, 1: int|null, 2?: string|null}>|null  $lines  account code, amount, memo
     * @return array<string, mixed>
     */
    protected function expenseForm(array $fields = [], ?array $lines = null): array
    {
        $amount = $fields['amount_minor'] ?? 5000;

        return $fields + [
            'expense_date' => '2027-05-10',
            'contact_id' => $this->vendor()->id,
            'account_id' => $this->accountId('2010'),
            'amount_minor' => $amount,
            'method' => 'card',
            'reference' => null,
            'memo' => null,
            'lines' => array_map(fn (array $line): array => [
                'account_id' => $line[0] === null ? null : $this->accountId($line[0]),
                'amount_minor' => $line[1],
                'memo' => $line[2] ?? null,
            ], $lines ?? [['5010', $amount]]),
        ];
    }

    /** @param array<string, mixed> $form */
    protected function recordExpense(array $form, string $key): Expense
    {
        return app(Expenses::class)->record($form, md5($key));
    }

    /** @param array<string, mixed> $form */
    protected function recordRefund(array $form, string $key): Expense
    {
        return app(VendorRefunds::class)->record($form, md5($key));
    }

    /** A new contact that is only a customer. */
    protected function customerOnly(): Contact
    {
        return app(Contacts::class)->create(['name' => 'Tamarack Lodge', 'is_customer' => true, 'is_vendor' => false]);
    }

    /** Void an expense, a refund, a tax payment or a transfer, dated May 10, 2027 unless said otherwise. */
    protected function voidOf(Expense|Transfer $document, ?string $date = '2027-05-10', string $reason = 'Entered twice', ?string $key = null): DocumentVoid
    {
        $key = md5($key ?? "void {$document->label()}");

        return $document instanceof Transfer
            ? app(ExpenseVoids::class)->voidTransfer($document, $date, $reason, $key)
            : app(ExpenseVoids::class)->voidExpense($document, $date, $reason, $key);
    }

    /**
     * A transfer's form: $100.00 from checking to the card, unless said otherwise.
     *
     * @param  array<string, mixed>  $fields
     * @return array<string, mixed>
     */
    protected function transferForm(array $fields = []): array
    {
        return $fields + [
            'transfer_date' => '2027-05-10',
            'from_account_id' => $this->accountId('1010'),
            'to_account_id' => $this->accountId('2010'),
            'amount_minor' => 10000,
            'reference' => null,
            'memo' => null,
        ];
    }

    /** @param array<string, mixed> $form */
    protected function recordTransfer(array $form, string $key): Transfer
    {
        return app(Transfers::class)->record($form, md5($key));
    }

    /**
     * A sales tax payment's form: $5.04 of tax collected, paid over from checking to Keyline standing in for the
     * agency, for January to March 2027, unless said otherwise.
     *
     * @param  array<string, mixed>  $fields
     * @param  list<array{0: string|null, 1: int|null, 2?: string|null}>  $others  account code, amount, memo
     * @return array<string, mixed>
     */
    protected function taxForm(array $fields = [], array $others = []): array
    {
        $form = $fields + ['account_id' => $this->accountId('1010'), 'method' => 'bank_transfer', 'tax_from' => '2027-01-01', 'tax_to' => '2027-03-31', 'tax_paid_over_minor' => 504];

        return array_diff_key($this->expenseForm($form, $others), ['amount_minor' => true]);
    }

    /** @param array<string, mixed> $form */
    protected function recordTaxPayment(array $form, string $key): Expense
    {
        return app(SalesTaxPayments::class)->record($form, md5($key));
    }

    /** Tax collected, by a plain entry: sales tax payable up, checking up. The books hold none on May 10, 2027. */
    protected function collectTax(int $amount, string $date, int $source): void
    {
        app(Posting::class)->post(new EntryInput(new Source('for_the_tests', $source, 'posted'), $date, 'Tax collected', 'journal', [
            new LineInput($this->accountId('1010'), $amount), new LineInput($this->accountId('2200'), -$amount),
        ]));
    }

    /**
     * An entry's lines: account code, amount (plus a debit, minus a credit), contact id, memo.
     *
     * @return list<array{0: string, 1: int, 2: int|null, 3: string|null}>
     */
    protected function postedLines(int $entryId): array
    {
        return DB::table('ledger_lines')->join('ledger_accounts', 'ledger_accounts.id', '=', 'ledger_lines.account_id')
            ->where('entry_id', $entryId)->orderBy('line_no')->get(['code', 'amount_minor', 'contact_id', 'memo'])
            ->map(static fn (object $line): array => [(string) $line->code, (int) $line->amount_minor, $line->contact_id === null ? null : (int) $line->contact_id, $line->memo])->all();
    }

    /** @return array<string, int> how many rows each table a document writes to holds, the receipts' stored files, and the next journal number */
    protected function rowsWritten(): array
    {
        $counts = ['next number' => (int) DB::table('sequences')->where('key', 'journal')->value('next_number')];
        $counts['stored receipts'] = count(ReceiptStore::store()->hashes());

        foreach (['expenses', 'expense_lines', 'transfers', 'voids', 'receipts', 'receipt_removals', 'contacts', 'ledger_entries', 'ledger_lines', 'activity_history'] as $table) {
            $counts[$table] = DB::table($table)->count();
        }

        return $counts;
    }

    /**
     * The write is refused for exactly these reasons, and nothing is written.
     *
     * @param  list<string>  $reasons
     */
    protected function assertRefusedFor(array $reasons, Closure $write, string $what = ''): Refused
    {
        $before = $this->rowsWritten();

        try {
            $write();
        } catch (Refused $refused) {
            $this->assertSame($reasons, $refused->reasons(), $what);
            $this->assertSame($before, $this->rowsWritten(), "{$what}: a refusal writes nothing");

            return $refused;
        }

        $this->fail("{$what}: it was not refused");
    }

    protected function entryOf(Expense|Transfer $document): LedgerEntry
    {
        return LedgerEntry::query()->findOrFail($document->entry_id);
    }
}
