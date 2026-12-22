<?php

namespace Tests\Support;

use App\Contacts\Contacts;
use App\Expenses\Expenses;
use App\Expenses\ExpenseVoids;
use App\Expenses\Receipts;
use App\Expenses\SalesTaxPayments;
use App\Expenses\Transfers;
use App\Expenses\VendorRefunds;
use App\Expenses\Vendors;
use App\Ledger\ChartOfAccounts;
use App\Ledger\Lock;
use App\Models\DocumentVoid;
use App\Models\Expense;
use App\Models\Receipt;
use App\Models\Transfer;
use Closure;
use LogicException;

/**
 * The expenses fixture (tests/Support/LarkspurExpenses) replayed through the
 * services on top of the invoicing fixture: its setup (six accounts, four
 * vendors, five default accounts), then its events in order with its three
 * closes.
 *
 * A receipt's file is made as the fixture describes it (receiptFile()). A void whose
 * expense is copied is made with "Void and copy", and the copy is recorded from
 * the form that gave, with the fixture's corrections.
 */
trait ReplaysLarkspurExpenses
{
    use MakesReceiptFiles;
    use ReplaysLarkspurInvoicing;

    /** @var array<string, int> expense, refund or tax payment event key => expenses id */
    protected array $replayedExpenses = [];

    /** @var array<string, int> transfer event key => transfers id */
    protected array $replayedTransfers = [];

    /** @var array<string, int> void event key => voids id */
    protected array $replayedVoids = [];

    /** @var array<string, array<string, mixed>> the voided expense's event key => the form "Void and copy" filled */
    protected array $copyForms = [];

    /** @var array<string, int> receipt event key => receipts id */
    protected array $replayedReceipts = [];

    /** @return array<string, mixed> */
    protected static function expensesFixture(): array
    {
        return json_decode((string) file_get_contents(base_path('tests/Support/LarkspurExpenses/expenses.json')), true, 512, JSON_THROW_ON_ERROR);
    }

    /** @return array<string, mixed> */
    protected static function expensesExpected(): array
    {
        return json_decode((string) file_get_contents(base_path('tests/Support/LarkspurExpenses/expected.json')), true, 512, JSON_THROW_ON_ERROR);
    }

    /** What Odile enters on May 1, 2027, on top of the invoicing fixture. */
    protected function setUpLarkspurExpenses(): void
    {
        $this->replayLarkspurInvoicing();
        $setup = self::expensesFixture()['setup'];
        $this->travelTo("{$setup['date']} 12:00:00");

        foreach ($setup['new_accounts'] as $account) {
            app(ChartOfAccounts::class)->create(array_intersect_key($account, array_flip(['code', 'name', 'type', 'subtype', 'contra', 'role'])));
        }

        foreach ($setup['new_vendors'] as $vendor) {
            $this->customerIds[$vendor['key']] = app(Contacts::class)->create(array_diff_key($vendor, ['key' => true]))->id;
        }

        foreach ($setup['default_accounts'] as $default) {
            app(Vendors::class)->setDefaultAccount($this->customerIds[$default['vendor']], $this->accountId($default['account']));
        }
    }

    /** @param (Closure(string): void)|null $after called with each event's key, and then with each close's */
    protected function replayLarkspurExpenses(?Closure $after = null): void
    {
        $this->setUpLarkspurExpenses();
        $fixture = self::expensesFixture();
        $drafts = [];

        foreach ($fixture['events'] as $event) {
            match (true) {
                $event['type'] === 'receipt' => $this->replayReceipt($event),
                in_array($event['type'], [Expense::KIND_EXPENSE, Expense::KIND_VENDOR_REFUND, Expense::KIND_SALES_TAX_PAYMENT], true) => $this->replayMoneyOut($event),
                $event['type'] === Transfer::DOCUMENT_TYPE => $this->replayTransfer($event),
                $event['type'] === 'void' => $this->replayVoid($event, array_column($fixture['events'], 'copied_from')),
                in_array($event['type'], ['invoice', 'payment', 'journal'], true) => $this->replayEvent($event, $drafts),
                default => throw new LogicException("An event of type {$event['type']} is not replayed."),
            };

            if ($after !== null) {
                $after($event['key']);
            }

            foreach ($fixture['lock_changes'] as $change) {
                if ($change['after_event'] === $event['key']) {
                    $this->travelTo("{$change['changed_on']} 12:00:00");
                    app(Lock::class)->close($change['closed_through']);

                    if ($after !== null) {
                        $after($change['key']);
                    }
                }
            }
        }
    }

    /** @param array<string, mixed> $event */
    private function replayMoneyOut(array $event): void
    {
        $this->travelTo("{$event['done_on']} 12:00:00");
        $this->replayedExpenses[$event['key']] = $this->recordFromTheFixture($event['type'], $event, $event['key'])->id;
    }

    /** @param array<string, mixed> $event */
    private function replayReceipt(array $event): void
    {
        $this->travelTo("{$event['done_on']} 12:00:00");
        $this->replayedReceipts[$event['key']] = $this->receiptFromTheFixture($event, $event['key'])->id;
    }

    /**
     * Add a receipt as the fixture writes it, an event or an attempt.
     *
     * @param  array<string, mixed>  $receipt
     */
    protected function receiptFromTheFixture(array $receipt, string $key): Receipt
    {
        $file = $this->receiptFile($receipt['file']);

        return app(Receipts::class)->attach(Expense::query()->findOrFail($this->replayedExpenses[$receipt['document']]), $file['name'], $file['bytes'], md5($key));
    }

    /** @return array{name: string, bytes: string} one of the fixture's files: its name, its size to the byte and its kind; a photo with the place it was taken in it */
    protected function receiptFile(string $key): array
    {
        $file = collect(self::expensesFixture()['files'])->firstWhere('key', $key);

        return ['name' => $file['name'], 'bytes' => match ($file['kind_in_bytes']) {
            'pdf' => $this->receiptPdf($key, $file['size_bytes']),
            'jpeg' => $this->receiptPhoto($file['size_bytes']),
            'text' => str_pad('Paid, thank you. ', $file['size_bytes'], 'Paid. '),
        }];
    }

    /** @param array<string, mixed> $event */
    private function replayTransfer(array $event): void
    {
        $this->travelTo("{$event['done_on']} 12:00:00");
        $this->replayedTransfers[$event['key']] = $this->transferFromTheFixture($event, $event['key'])->id;
    }

    /**
     * @param  array<string, mixed>  $event
     * @param  list<string>  $copied  the keys of the expenses the fixture copies
     */
    private function replayVoid(array $event, array $copied): void
    {
        $this->travelTo("{$event['done_on']} 12:00:00");

        if (! in_array($event['document'], $copied, true)) {
            $this->replayedVoids[$event['key']] = $this->voidFromTheFixture($event, $event['key'])->id;

            return;
        }

        $made = app(ExpenseVoids::class)->voidAndCopy($this->replayedExpenses[$event['document']], $event['date'], $event['reason'], md5($event['key']));
        $this->replayedVoids[$event['key']] = $made->void->id;
        $this->copyForms[$event['document']] = $made->form;
    }

    /**
     * Void an expense as the fixture writes it, an event or an attempt.
     *
     * @param  array<string, mixed>  $void
     */
    protected function voidFromTheFixture(array $void, string $key): DocumentVoid
    {
        return app(ExpenseVoids::class)->voidExpense($this->replayedExpenses[$void['document']], $void['date'], $void['reason'], md5($key));
    }

    /** @param array<string, mixed> $transfer */
    protected function transferFromTheFixture(array $transfer, string $key): Transfer
    {
        return app(Transfers::class)->record([
            'transfer_date' => $transfer['date'],
            'from_account_id' => $this->accountId($transfer['from']),
            'to_account_id' => $this->accountId($transfer['to']),
            'amount_minor' => $transfer['amount'],
            'reference' => $transfer['reference'],
            'memo' => $transfer['memo'],
        ], md5($key));
    }

    /**
     * Record an expense, a refund or a sales tax payment as the fixture writes it, an event or an attempt.
     *
     * @param  array<string, mixed>  $document
     */
    protected function recordFromTheFixture(string $kind, array $document, string $key): Expense
    {
        $fields = [
            'expense_date' => $document['date'],
            'contact_id' => $document['vendor'] === null ? null : $this->customerIds[$document['vendor']],
            'account_id' => $this->accountId($document[$kind === Expense::KIND_VENDOR_REFUND ? 'paid_into' : 'paid_from']),
            'amount_minor' => $document['amount'],
            'method' => $document['method'],
            'reference' => $document['reference'],
            'memo' => $document['memo'],
            'lines' => array_map(fn (array $line): array => ['account_id' => $this->accountId($line['account']), 'amount_minor' => $line['amount'], 'memo' => $line['memo']], $document['lines']),
            'receipts' => array_map($this->receiptFile(...), $document['receipts'] ?? []),
        ];

        return match ($kind) {
            Expense::KIND_VENDOR_REFUND => app(VendorRefunds::class)->record($fields + ['refunds_expense_id' => $document['refunds'] === null ? null : $this->replayedExpenses[$document['refunds']]], md5($key)),
            // The total is worked out by the service, so the form leaves it out.
            Expense::KIND_SALES_TAX_PAYMENT => app(SalesTaxPayments::class)->record(array_diff_key($fields, ['amount_minor' => true]) + ['tax_from' => $document['tax_from'], 'tax_to' => $document['tax_to'], 'tax_paid_over_minor' => $document['tax_paid_over']], md5($key)),
            default => app(Expenses::class)->record($fields + (isset($document['copied_from']) ? $this->copyForms[$document['copied_from']] : []), md5($key)),
        };
    }
}
