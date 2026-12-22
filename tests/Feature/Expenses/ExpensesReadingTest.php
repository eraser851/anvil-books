<?php

namespace Tests\Feature\Expenses;

use Anvil\Core\Money;
use App\Contacts\Contacts;
use App\Expenses\CardAccounts;
use App\Expenses\DocumentReading;
use App\Expenses\ExpenseFilter;
use App\Expenses\ExpenseList;
use App\Expenses\ExpenseListReport;
use App\Expenses\MoneyOut;
use App\Expenses\PaidToVendors;
use App\Expenses\Receipts;
use App\Expenses\TransferList;
use App\Expenses\VendorReading;
use App\Expenses\Vendors;
use App\Ledger\ChartOfAccounts;
use App\Ledger\EntryInput;
use App\Ledger\LineInput;
use App\Ledger\Posting;
use App\Ledger\Source;
use App\Models\Expense;
use App\Models\LedgerAccount;
use App\Models\Receipt;
use App\Models\Transfer;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\MakesReceiptFiles;
use Tests\Support\RecordsExpenses;
use Tests\TestCase;

/**
 * Expenses read back, on small books: the list, each filter alone and two
 * together, its totals, pages and CSV; one document; the vendors; transfers
 * and cards; Home's figures; and what was paid to vendors in a year. The
 * fixture's figures are compared in ExpensesFixtureReplayTest.
 */
class ExpensesReadingTest extends TestCase
{
    use MakesReceiptFiles;
    use RecordsExpenses;
    use RunsOnEngines;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startExpenseBooks();
    }

    private function receipt(Expense|Transfer $document, string $words): Receipt
    {
        return app(Receipts::class)->attach($document, "{$words}.pdf", $this->receiptPdf($words), md5("receipt {$words}"));
    }

    private function account(string $code): LedgerAccount
    {
        return LedgerAccount::query()->findOrFail($this->accountId($code));
    }

    /**
     * Seven documents, whose ids are 1 to 7 on new tables: a split charge with a receipt and a refund of part of it, a
     * check, a payment with no vendor whose receipt was taken off, a void charge, a tax payment, and a rebate.
     *
     * @return array<string, Expense>
     */
    private function sevenDocuments(): array
    {
        $this->collectTax(504, '2027-04-30', 1);
        $other = $this->vendor('Cedar Lane Properties');

        $documents = [
            'split' => $this->recordExpense($this->expenseForm(['expense_date' => '2027-05-02', 'amount_minor' => 40000, 'reference' => 'K-1'], [['1500', 34000, 'A tool'], ['5010', 7000, '=1+1'], ['5010', -1000, 'Discount, "core"']]), 'split'),
            'check' => $this->recordExpense($this->expenseForm(['expense_date' => '2027-05-03', 'contact_id' => $other->id, 'account_id' => $this->accountId('1010'), 'amount_minor' => 85000, 'method' => 'check', 'reference' => '1201'], [['6010', 85000]]), 'check'),
        ];
        $documents['draw'] = $this->recordExpense($this->expenseForm(['expense_date' => '2027-05-03', 'contact_id' => null, 'account_id' => $this->accountId('1010'), 'amount_minor' => 2500], [['3020', 2500]]), 'draw');
        $documents['refund'] = $this->recordRefund($this->expenseForm(['expense_date' => '2027-05-04', 'amount_minor' => 1500, 'refunds_expense_id' => $documents['split']->id], [['5010', 1500, 'Returned']]), 'refund');
        $documents['void'] = $this->recordExpense($this->expenseForm(['expense_date' => '2027-05-05', 'amount_minor' => 900]), 'void');
        $documents['tax'] = $this->recordTaxPayment($this->taxForm(['expense_date' => '2027-05-06', 'contact_id' => $other->id, 'tax_paid_over_minor' => 504], [['6050', 96]]), 'tax');
        $documents['rebate'] = $this->recordRefund($this->expenseForm(['expense_date' => '2027-05-07', 'amount_minor' => 300]), 'rebate');

        $this->voidOf($documents['void'], '2027-05-10');
        $this->receipt($documents['split'], 'one');
        $this->receipt($documents['split'], 'two');
        app(Receipts::class)->remove($this->receipt($documents['split'], 'three'), null, md5('off three'));
        app(Receipts::class)->remove($this->receipt($documents['draw'], 'four'), 'Not this one', md5('off four'));

        return $documents;
    }

    private function listOf(mixed ...$filter): ExpenseListReport
    {
        return app(ExpenseList::class)->read(new ExpenseFilter(...$filter));
    }

    /** @return array{0: list<string>, 1: int} which documents are listed, and what they come to */
    private function listed(mixed ...$filter): array
    {
        $report = $this->listOf(...$filter);
        $this->assertSame(count($report->rows), $report->count);

        foreach ([$report->byVendor, $report->byAccount, $report->byMoneyAccount] as $parts) {
            $this->assertTrue(Money::sum(array_column($parts, 'amount'))->equals($report->total), 'each way of adding gives the total');
        }

        return [array_column($report->rows, 'label'), $report->total->minor()];
    }

    public function test_the_list_shows_what_stands_newest_first(): void
    {
        $this->assertSame([[], 0, 0, 1, 1], [$this->listOf()->rows, $this->listOf()->count, $this->listOf()->total->minor(), $this->listOf()->page, $this->listOf()->lastPage]);
        $this->sevenDocuments();
        $before = $this->rowsWritten();
        $report = $this->listOf();

        $this->assertSame([
            ['Refund 7', '2027-05-07', 'Keyline Parts Supply', '2010', '5010 Parts used', -300, 0],
            ['Tax payment 6', '2027-05-06', 'Cedar Lane Properties', '1010', 'Split, 2 lines', 600, 0],
            ['Refund 4', '2027-05-04', 'Keyline Parts Supply', '2010', '5010 Parts used', -1500, 0],
            ['Expense 3', '2027-05-03', null, '1010', "3020 Owner's draws", 2500, 0],
            ['Expense 2', '2027-05-03', 'Cedar Lane Properties', '1010', '6010 Workshop rent', 85000, 0],
            ['Expense 1', '2027-05-02', 'Keyline Parts Supply', '2010', 'Split, 3 lines', 40000, 2],
        ], array_map(static fn (array $row): array => [$row['label'], $row['date'], $row['vendor'], $row['money_account']->code, $row['account_words'], $row['amount']->minor(), $row['receipts']], $report->rows));

        $this->assertSame(['check', '1201', null], [$report->rows[4]['method'], $report->rows[4]['reference'], $report->rows[4]['void_date']]);
        $this->assertSame([6, 1, 126300, null], [$report->count, $report->voids, $report->total->minor(), $report->onAccount]);
        $this->assertSame([['Cedar Lane Properties', 85600], ['Keyline Parts Supply', 38200], [null, 2500]], array_map(static fn (array $row): array => [$row['vendor'], $row['amount']->minor()], $report->byVendor));
        $this->assertSame([['1010', 88100], ['2010', 38200]], array_map(static fn (array $row): array => [$row['account']->code, $row['amount']->minor()], $report->byMoneyAccount));
        $this->assertSame([['1500', 34000], ['2200', 504], ['3020', 2500], ['5010', 4200], ['6010', 85000], ['6050', 96]], array_map(static fn (array $row): array => [$row['account']->code, $row['amount']->minor()], $report->byAccount));
        $this->assertSame($before, $this->rowsWritten(), 'reading writes nothing');
    }

    public function test_each_filter_alone_and_two_together(): void
    {
        $this->sevenDocuments();
        $keyline = $this->vendor()->id;
        $parts = $this->accountId('5010');

        foreach ([
            'both days are in the range' => [['from' => '2027-05-03', 'to' => '2027-05-04'], ['Refund 4', 'Expense 3', 'Expense 2'], 86000],
            'from' => [['from' => '2027-05-06'], ['Refund 7', 'Tax payment 6'], 300],
            'to' => [['to' => '2027-05-02'], ['Expense 1'], 40000],
            'vendor' => [['contactId' => $keyline], ['Refund 7', 'Refund 4', 'Expense 1'], 38200],
            'account, whichever line it is on' => [['lineAccountId' => $parts], ['Refund 7', 'Refund 4', 'Expense 1'], 38200],
            'account of one line of two' => [['lineAccountId' => $this->accountId('6050')], ['Tax payment 6'], 600],
            'paid from or into' => [['moneyAccountId' => $this->accountId('1010')], ['Tax payment 6', 'Expense 3', 'Expense 2'], 88100],
            'expenses' => [['kind' => Expense::KIND_EXPENSE], ['Expense 3', 'Expense 2', 'Expense 1'], 127500],
            'refunds' => [['kind' => Expense::KIND_VENDOR_REFUND], ['Refund 7', 'Refund 4'], -1800],
            'tax payments' => [['kind' => Expense::KIND_SALES_TAX_PAYMENT], ['Tax payment 6'], 600],
            'one taken off is no receipt' => [['noReceipt' => true], ['Refund 7', 'Tax payment 6', 'Refund 4', 'Expense 3', 'Expense 2'], 86300],
            'voids shown and not counted' => [['showVoids' => true], ['Refund 7', 'Tax payment 6', 'Expense 5', 'Refund 4', 'Expense 3', 'Expense 2', 'Expense 1'], 126300],
            'vendor and kind' => [['contactId' => $keyline, 'kind' => Expense::KIND_EXPENSE], ['Expense 1'], 40000],
            'account and dates' => [['lineAccountId' => $parts, 'from' => '2027-05-03'], ['Refund 7', 'Refund 4'], -1800],
            'no receipt and paid from' => [['noReceipt' => true, 'moneyAccountId' => $this->accountId('2010')], ['Refund 7', 'Refund 4'], -1800],
            'voids shown and kind' => [['showVoids' => true, 'kind' => Expense::KIND_EXPENSE, 'contactId' => $keyline], ['Expense 5', 'Expense 1'], 40000],
            'nothing is both' => [['contactId' => $keyline, 'moneyAccountId' => $this->accountId('1010')], [], 0],
        ] as $what => [$filter, $labels, $total]) {
            $this->assertSame([$labels, $total], $this->listed(...$filter), $what);
        }

        $void = $this->listOf(showVoids: true, from: '2027-05-05', to: '2027-05-05');
        $this->assertSame([1, 1, '2027-05-10', 900, 0], [$void->count, $void->voids, $void->rows[0]['void_date'], $void->rows[0]['amount']->minor(), $void->total->minor()]);

        // The documents count whole, their lines on the account apart.
        $this->assertSame([38200, 4200], [$this->listOf(lineAccountId: $parts)->total->minor(), $this->listOf(lineAccountId: $parts)->onAccount?->minor()]);
        $this->assertSame(0, $this->listOf(lineAccountId: $this->accountId('6040'))->onAccount?->minor());
    }

    public function test_a_filter_that_makes_no_sense_is_a_mistake_in_the_code(): void
    {
        foreach ([['from' => '2027-02-30'], ['from' => '2027-05-02', 'to' => '2027-05-01'], ['kind' => 'bill']] as $filter) {
            try {
                new ExpenseFilter(...$filter);
                $this->fail(json_encode($filter).' was taken');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_the_list_pages_and_its_totals_do_not(): void
    {
        for ($number = 1; $number <= ExpenseList::PER_PAGE + 2; $number++) {
            $this->recordExpense($this->expenseForm(['amount_minor' => 100]), "number {$number}");
        }

        $first = $this->listOf();
        $second = app(ExpenseList::class)->read(new ExpenseFilter, 2);

        $this->assertSame([50, 52, 5200, 1, 2], [count($first->rows), $first->count, $first->total->minor(), $first->page, $first->lastPage]);
        $this->assertSame([['Expense 2', 'Expense 1'], 52, 5200, 2], [array_column($second->rows, 'label'), $second->count, $second->total->minor(), $second->page]);
        $this->assertSame([1, 2], [app(ExpenseList::class)->read(new ExpenseFilter, 0)->page, app(ExpenseList::class)->read(new ExpenseFilter, 9)->page]);
        $this->assertCount(52, app(ExpenseList::class)->documents(new ExpenseFilter));
        $this->assertSame(53, substr_count(app(ExpenseList::class)->csv(new ExpenseFilter), "\r\n"), 'the CSV holds every page');
    }

    public function test_the_csv_byte_for_byte(): void
    {
        $this->sevenDocuments();

        $csv = app(ExpenseList::class)->csv(new ExpenseFilter('2027-05-02', '2027-05-05', $this->vendor()->id, showVoids: true));
        $lines = [
            'Date,Id,Kind,Reference,Vendor,Paid from,Account code,Account name,Line amount,Line memo,Receipt count,Void date',
            '2027-05-02,Expense 1,expense,K-1,Keyline Parts Supply,2010 Credit card,1500,Tools and equipment,340.00,A tool,2,',
            "2027-05-02,Expense 1,expense,K-1,Keyline Parts Supply,2010 Credit card,5010,Parts used,70.00,'=1+1,2,",
            '2027-05-02,Expense 1,expense,K-1,Keyline Parts Supply,2010 Credit card,5010,Parts used,-10.00,"Discount, ""core""",2,',
            '2027-05-04,Refund 4,vendor_refund,,Keyline Parts Supply,2010 Credit card,5010,Parts used,-15.00,Returned,0,',
            '2027-05-05,Expense 5,expense,,Keyline Parts Supply,2010 Credit card,5010,Parts used,9.00,,0,2027-05-10',
        ];
        $this->assertSame("\xEF\xBB\xBF".implode("\r\n", $lines)."\r\n", $csv);

        // Voids left out; and by an account, every line of each document listed.
        array_pop($lines);
        $this->assertSame("\xEF\xBB\xBF".implode("\r\n", $lines)."\r\n", app(ExpenseList::class)->csv(new ExpenseFilter('2027-05-02', '2027-05-05', lineAccountId: $this->accountId('5010'))));
        $this->assertSame("\xEF\xBB\xBF{$lines[0]}\r\n", app(ExpenseList::class)->csv(new ExpenseFilter('2027-01-01', '2027-01-31')));
    }

    public function test_a_document_is_read_with_all_that_it_names_and_that_names_it(): void
    {
        $documents = $this->sevenDocuments();
        $late = $this->recordRefund($this->expenseForm(['expense_date' => '2027-05-08', 'amount_minor' => 2000, 'refunds_expense_id' => $documents['split']->id]), 'late refund');
        $this->voidOf($late);
        $read = app(DocumentReading::class)->expense($documents['split']);

        $this->assertSame(['Expense 1', $this->entryOf($documents['split'])->number, null, 38500], [$read['document']->label(), $read['entry']->number, $read['void'], $read['left_to_refund']?->minor()]);
        $this->assertSame([['1500', 34000], ['5010', 7000], ['5010', -1000]], $read['document']->lines->map(static fn ($line): array => [$line->account->code, $line->amount_minor])->all());
        $this->assertSame([['one.pdf', 'two.pdf'], ['three.pdf']], [array_column($read['receipts'], 'name'), array_column($read['receipts_taken_off'], 'name')]);
        $this->assertSame([['Refund 4', '2027-05-04', null], [$late->label(), '2027-05-08', '2027-05-10']], array_map(static fn (array $refund): array => [$refund['document']->label(), $refund['date'], $refund['void_date']], $read['refunds']));
        $this->assertSame([null, null, []], [$read['refunded'], $read['copied_from'], $read['copies']]);

        $refund = app(DocumentReading::class)->expense($documents['refund']->id);
        $this->assertSame(['Expense 1', null, 1500], [$refund['refunded']['document']->label() ?? null, $refund['left_to_refund'], $refund['document']->amount_minor]);
        $this->assertSame('Not this one', app(DocumentReading::class)->expense($documents['draw'])['receipts_taken_off'][0]->removal?->reason);
        $this->assertNull(app(DocumentReading::class)->expense($documents['tax'])['left_to_refund']);

        $copy = $this->recordExpense($this->expenseForm(['amount_minor' => 900, 'copied_from_expense_id' => $documents['void']->id]), 'copy');
        $voided = app(DocumentReading::class)->expense($documents['void']);
        $this->assertSame(['2027-05-10', 'Entered twice', true], [$voided['void']['date'] ?? null, $voided['void']['reason'] ?? null, $voided['void']['entry']->reverses_entry_id === $documents['void']->entry_id]);
        $this->assertSame([null, [$copy->label()]], [$voided['left_to_refund'], array_map(static fn (array $one): string => $one['document']->label(), $voided['copies'])]);
        $from = app(DocumentReading::class)->expense($copy)['copied_from'];
        $this->assertSame(['Expense 5', '2027-05-10'], [$from['document']->label() ?? null, $from['void_date'] ?? null]);
    }

    public function test_the_vendors_and_what_each_was_paid_and_is_owed(): void
    {
        $documents = $this->sevenDocuments();
        $customer = $this->customerOnly();
        $retired = app(Contacts::class)->create(['name' => 'aldgate Tools', 'is_customer' => false, 'is_vendor' => true]);
        app(Contacts::class)->retire($retired);
        app(Vendors::class)->setDefaultAccount($this->vendor(), $this->accountId('5010'));
        app(Posting::class)->post(new EntryInput(new Source('for_the_tests', 9, 'posted'), '2027-05-09', 'A bill', 'journal', [
            new LineInput($this->accountId('6050'), 1200), new LineInput($this->accountId('2100'), -1200, $customer->id),
        ]));

        $rows = static fn (string $on): array => array_map(static fn (array $row): array => [
            $row['contact']->name, $row['default_account']?->code, $row['paid_this_year']->minor(), $row['paid_last_year']->minor(), $row['payables']->minor(),
        ], app(VendorReading::class)->all($on));
        $may = collect($rows('2027-05-10'))->keyBy(0);

        $this->assertSame('aldgate Tools', $may->keys()->first(), 'a small letter sorts as a large one, and a retired vendor stays');
        $this->assertSame([['aldgate Tools', null, 0, 0, 0], ['Keyline Parts Supply', '5010', 38200, 0], ['Tamarack Lodge', null, 0, 0, 1200]], [$may['aldgate Tools'], array_slice($may['Keyline Parts Supply'], 0, 4), $may['Tamarack Lodge']]);
        $this->assertSame([85600, 0], array_slice($may['Cedar Lane Properties'], 2, 2));
        $this->assertFalse(collect($rows('2027-05-08'))->contains(static fn (array $row): bool => $row[0] === 'Tamarack Lodge'), 'a customer with nothing paid or owed is no vendor');
        $this->assertSame([0, 38200], array_slice(collect($rows('2028-01-01'))->keyBy(0)['Keyline Parts Supply'], 2, 2));

        // The dates choose the documents and the totals; the year's figures and payables are the day's.
        $this->recordExpense($this->expenseForm(['expense_date' => '2027-05-09', 'amount_minor' => 700], [['2100', 700]]), 'a bill paid');
        $page = app(VendorReading::class)->page($this->vendor(), '2027-05-04', '2027-05-09', '2027-05-10');
        $this->assertSame([['Refund 4', null], ['Expense 5', '2027-05-10'], ['Refund 7', null], ['Expense 8', null]], array_map(static fn (array $row): array => [$row['label'], $row['void_date']], $page['documents']));
        $this->assertSame([['2100', 700], ['5010', -1800]], array_map(static fn (array $row): array => [$row['account']->code, $row['amount']->minor()], $page['by_account']));
        $this->assertSame([-1100, 38900, 0, '5010'], [$page['total']->minor(), $page['paid_this_year']->minor(), $page['paid_last_year']->minor(), $page['default_account']?->code]);
        $before = app(VendorReading::class)->page($this->vendor(), '2027-05-04', '2027-05-09', '2027-05-08')['payables'];
        $this->assertSame(700, $before->minor() - $page['payables']->minor(), 'the bill paid on May 9 is owed on May 8');

        // Bought and given back: the account comes to zero, and is left out.
        $this->recordRefund($this->expenseForm(['expense_date' => '2027-05-10', 'amount_minor' => 85000, 'contact_id' => $this->vendor('Cedar Lane Properties')->id, 'refunds_expense_id' => $documents['check']->id], [['6010', 85000]]), 'all of it');
        $this->assertSame(['2200', '6050'], array_map(static fn (array $row): string => $row['account']->code, app(VendorReading::class)->page($this->vendor('Cedar Lane Properties'), '2027-05-01', '2027-05-31', '2027-05-31')['by_account']));
    }

    public function test_the_transfers_list(): void
    {
        $first = $this->recordTransfer($this->transferForm(['transfer_date' => '2027-05-02', 'reference' => 'T-1', 'memo' => 'April']), 'first');
        $void = $this->recordTransfer($this->transferForm(['transfer_date' => '2027-05-03', 'amount_minor' => 5]), 'void');
        $last = $this->recordTransfer($this->transferForm(['transfer_date' => '2027-05-03', 'from_account_id' => $this->accountId('1020'), 'to_account_id' => $this->accountId('1010')]), 'last');
        $this->voidOf($void);
        $this->receipt($first, 'paid');
        // An expense with a transfer's id, void and with receipts, is nothing of the transfer's.
        $expense = $this->recordExpense($this->expenseForm(), 'other');
        $this->receipt($expense, 'other');
        $this->receipt($expense, 'another');
        $this->voidOf($expense);

        $list = app(TransferList::class)->read();
        $this->assertSame([
            [$last->label(), '2027-05-03', '1020', '1010', 10000, null, null, 0, null],
            [$first->label(), '2027-05-02', '1010', '2010', 10000, 'T-1', 'April', 1, null],
        ], array_map(static fn (array $row): array => [$row['label'], $row['date'], $row['from']->code, $row['to']->code, $row['amount']->minor(), $row['reference'], $row['memo'], $row['receipts'], $row['void_date']], $list['rows']));
        $this->assertSame([2, 1, 1, 1], [$list['count'], $list['voids'], $list['page'], $list['last_page']]);

        $labels = static fn (array $list): array => array_column($list['rows'], 'label');
        $shown = app(TransferList::class)->read(showVoids: true);
        $this->assertSame([[$last->label(), $void->label(), $first->label()], '2027-05-10'], [$labels($shown), $shown['rows'][1]['void_date']]);
        $this->assertSame([[$first->label()], [$last->label()]], [$labels(app(TransferList::class)->read(to: '2027-05-02')), $labels(app(TransferList::class)->read('2027-05-03', '2027-05-03'))]);

        $read = app(DocumentReading::class)->transfer($void);
        $this->assertSame([$this->entryOf($void)->number, '2027-05-10', []], [$read['entry']->number, $read['void']['date'] ?? null, $read['receipts']]);
        $this->assertSame(['paid.pdf'], array_column(app(DocumentReading::class)->transfer($first)['receipts'], 'name'));
    }

    public function test_what_a_card_is_owed_on_a_day_and_what_paying_it_fills_in(): void
    {
        $cards = app(CardAccounts::class);
        $card = $this->account('2010');
        $before = $cards->owed($card, '2027-05-01')->minor();
        $charge = $this->recordExpense($this->expenseForm(['expense_date' => '2027-05-02']), 'charge');
        $this->recordTransfer($this->transferForm(['transfer_date' => '2027-05-04', 'amount_minor' => $before]), 'paid');
        $this->voidOf($charge, '2027-05-06');

        $this->assertSame([$before, $before + 5000, 5000, 5000, 0], array_map(static fn (string $day): int => $cards->owed($card, $day)->minor(), ['2027-05-01', '2027-05-02', '2027-05-04', '2027-05-05', '2027-05-06']), 'a void counts from its own day');
        $this->assertSame(['transfer_date' => '2027-05-04', 'from_account_id' => null, 'to_account_id' => $card->id, 'amount_minor' => 5000, 'reference' => null, 'memo' => null], $cards->payForm($card, '2027-05-04'));
        $this->assertNull($cards->payForm($card, '2027-05-06')['amount_minor'], 'nothing owed, nothing filled in');

        $this->recordTransfer($this->transferForm(['transfer_date' => '2027-05-07', 'amount_minor' => 250]), 'paid over');
        $this->assertSame([-250, null], [$cards->owed($card, '2027-05-07')->minor(), $cards->payForm($card, '2027-05-07')['amount_minor']]);

        // The form is one the transfer takes, once the account to pay from is chosen.
        $transfer = $this->recordTransfer(['from_account_id' => $this->accountId('1010')] + $cards->payForm($card, '2027-05-04'), 'by the form');
        $this->assertSame([5000, $card->id], [$transfer->amount_minor, $transfer->to_account_id]);

        $second = app(ChartOfAccounts::class)->create(['code' => '2011', 'name' => 'Old card', 'type' => 'liability', 'subtype' => 'credit_card']);
        $codes = static fn (): array => array_map(static fn (array $row): string => $row['account']->code, $cards->on('2027-05-10'));
        $this->assertSame(['2010', '2011'], $codes());
        app(ChartOfAccounts::class)->retire($second);
        $this->assertSame(['2010'], $codes());

        $this->expectException(InvalidArgumentException::class);
        $cards->owed($this->account('1010'), '2027-05-10');
    }

    public function test_homes_money_out_is_the_lists_total_for_each_month(): void
    {
        $this->travelTo('2028-01-20 12:00:00');
        $this->recordExpense($this->expenseForm(['expense_date' => '2027-11-30', 'amount_minor' => 1]), 'november');
        $first = $this->recordExpense($this->expenseForm(['expense_date' => '2027-12-01', 'amount_minor' => 1000]), 'the first');
        $this->recordExpense($this->expenseForm(['expense_date' => '2027-12-31', 'amount_minor' => 200]), 'the last');
        $gone = $this->recordExpense($this->expenseForm(['expense_date' => '2027-12-15', 'amount_minor' => 7777]), 'gone');
        $this->voidOf($gone, '2028-01-05');
        $this->recordRefund($this->expenseForm(['expense_date' => '2028-01-02', 'amount_minor' => 300, 'refunds_expense_id' => $first->id]), 'january');
        $this->recordTransfer($this->transferForm(['transfer_date' => '2028-01-03']), 'not money out');

        $home = app(MoneyOut::class)->on('2028-01-20');
        $this->assertSame(['2028-01-01', '2028-01-31', -300], [$home['this_month']['from'], $home['this_month']['to'], $home['this_month']['total']->minor()]);
        $this->assertSame(['2027-12-01', '2027-12-31', 1200], [$home['last_month']['from'], $home['last_month']['to'], $home['last_month']['total']->minor()]);
        $this->assertTrue($this->listOf('2027-12-01', '2027-12-31')->total->equals($home['last_month']['total']));
        $this->assertSame([app(CardAccounts::class)->owed($this->account('2010'), '2028-01-20')->minor()], array_map(static fn (array $card): int => $card['owed']->minor(), $home['cards']));
        $this->assertSame(['date', 'this_month', 'last_month', 'cards'], array_keys($home), 'no count of missing receipts');
    }

    public function test_what_was_paid_to_each_vendor_in_a_year(): void
    {
        $this->travelTo('2028-02-10 12:00:00');
        $bank = ['account_id' => $this->accountId('1010')];
        $twin = app(Contacts::class)->create(['name' => 'Keyline Parts Supply', 'is_customer' => false, 'is_vendor' => true]);
        $this->recordExpense($this->expenseForm(['expense_date' => '2027-01-01', 'amount_minor' => 1000]), 'the first day');
        $charge = $this->recordExpense($this->expenseForm(['expense_date' => '2027-12-31', 'amount_minor' => 500] + $bank), 'the last day');
        $this->recordExpense($this->expenseForm(['expense_date' => '2027-06-01', 'amount_minor' => 40, 'contact_id' => $twin->id]), 'the other of the name');
        $this->recordExpense($this->expenseForm(['expense_date' => '2027-06-02', 'amount_minor' => 30, 'contact_id' => null]), 'nobody');
        $this->voidOf($this->recordExpense($this->expenseForm(['expense_date' => '2027-06-03', 'amount_minor' => 9000]), 'void next year'), '2028-01-15');
        $this->recordRefund($this->expenseForm(['expense_date' => '2028-01-02', 'amount_minor' => 200, 'refunds_expense_id' => $charge->id] + $bank), 'given back next year');
        $rent = $this->vendor('Cedar Lane Properties');
        $given = $this->recordExpense($this->expenseForm(['expense_date' => '2027-07-01', 'amount_minor' => 800, 'contact_id' => $rent->id]), 'rent');
        $this->recordRefund($this->expenseForm(['expense_date' => '2027-07-02', 'amount_minor' => 800, 'contact_id' => $rent->id, 'refunds_expense_id' => $given->id] + $bank), 'rent given back');
        app(Posting::class)->post(new EntryInput(new Source('for_the_tests', 9, 'posted'), '2027-08-01', 'Paid by a journal entry', 'journal', [
            new LineInput($this->accountId('6010'), 5000, $rent->id), new LineInput($this->accountId('1010'), -5000, $rent->id),
        ]));

        $paid = app(PaidToVendors::class)->in(2027);
        $amounts = static fn (array $row): array => [$row['by_bank']->minor(), $row['by_card']->minor(), $row['total']->minor()];
        $this->assertSame([
            [$rent->id, 'Cedar Lane Properties', -800, 800, 0],
            [$this->vendor()->id, 'Keyline Parts Supply', 500, 1000, 1500],
            [$twin->id, 'Keyline Parts Supply', 0, 40, 40],
            [null, null, 0, 30, 30],
        ], array_map(static fn (array $row): array => [$row['contact_id'], $row['vendor'], ...$amounts($row)], $paid['rows']));
        $this->assertSame([-300, 1870, 1570, '2027-01-01', '2027-12-31'], [...$amounts($paid), $paid['from'], $paid['to']]);
        $this->assertSame([[$this->vendor()->id, -200, 0, -200]], array_map(static fn (array $row): array => [$row['contact_id'], ...$amounts($row)], app(PaidToVendors::class)->in(2028)['rows']), 'a refund lowers the year it came in');
        $this->assertSame([], app(PaidToVendors::class)->in(2026)['rows']);

        $this->assertSame('These are totals of what you recorded as paid. Some businesses use them to decide which vendors get a year-end information return; which ones do is a question for your accountant. Nothing here is tax advice.', PaidToVendors::SENTENCE);
        $this->assertSame('Payments made by journal entry are not counted, because the documents are the record.', PaidToVendors::NOT_COUNTED);
    }

    public function test_a_page_of_the_list_asks_the_same_number_of_questions_however_long_it_is(): void
    {
        $this->sevenDocuments();
        $asked = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->listOf(showVoids: true);
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };
        $seven = $asked();

        for ($number = 1; $number <= 10; $number++) {
            $this->recordExpense($this->expenseForm(), "more {$number}");
        }

        $this->assertSame($seven, $asked());
    }
}
