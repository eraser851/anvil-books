<?php

namespace Tests\Feature\Expenses;

use Anvil\Core\Money;
use App\Csv\CsvWriter;
use App\Expenses\CardAccounts;
use App\Expenses\ExpenseFilter;
use App\Expenses\ExpenseList;
use App\Expenses\MoneyOut;
use App\Expenses\PaidToVendors;
use App\Expenses\Receipts;
use App\Expenses\ReceiptStore;
use App\Expenses\StoredReceipts;
use App\Expenses\VendorReading;
use App\Invoicing\SalesTaxSummary;
use App\Invoicing\Settlements;
use App\Ledger\Balances;
use App\Ledger\Refused;
use App\Ledger\Reports\BalanceSheet;
use App\Ledger\Reports\BalanceSheetReport;
use App\Ledger\Reports\ByContact;
use App\Ledger\Reports\GeneralLedger;
use App\Ledger\Reports\IncomeStatement;
use App\Models\Contact;
use App\Models\CustomerPayment;
use App\Models\DocumentVoid;
use App\Models\Expense;
use App\Models\ExpenseLine;
use App\Models\Invoice;
use App\Models\LedgerAccount;
use App\Models\LedgerEntry;
use App\Models\Receipt;
use App\Models\Transfer;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\ReplaysLarkspurExpenses;
use Tests\TestCase;

/**
 * The expenses fixture (tests/Support/LarkspurExpenses) replayed through the
 * services (ReplaysLarkspurExpenses) and compared with expected.json.
 *
 * Replayed: the setup, every event, the three closes, and all twenty-one
 * attempts. Of the three invoices and two payments of these months, which
 * invoicing's own replay covers in full, only the figures are compared.
 *
 * Compared, with the fixture's own ids and numbers: the vendors' default
 * accounts; every expense, refund, tax payment, transfer, void and receipt; the form
 * each "Void and copy" filled; all 33 entries, whole, line by line; the trial
 * balances, balance sheets and retained earnings at each month end; every
 * income statement; each account's ledger for the period; receivables and
 * payables by contact; the card's balance, the money accounts' movements and
 * the accounting equation on every day; the sales tax summaries; the expenses
 * list for each month and its CSV; money out; every vendor's page; what was
 * paid to vendors in each year; and the two checks.
 */
class ExpensesFixtureReplayTest extends TestCase
{
    use ReplaysLarkspurExpenses;
    use RunsOnEngines;

    /** The sentence of an attempt's first refusal, where the plan or the fixture words it. */
    private const SENTENCES = [
        'lines-short-by-a-cent' => 'The lines add up to $449.99, $0.01 less than the payment of $450.00.',
        'tax-all-on-payable' => 'Sales tax payable holds $5.04 on July 15, 2027; $1.65 of this payment is more. Put it on a line below if it is tax you did not collect.',
        'void-tool-while-refunded' => 'Refund 7 (May 24, 2027, $69.60) refunds Expense 4. Void the refund first, then void the expense.',
        'void-again-other-reason' => 'It was voided already, on June 4, 2027 by J-0157; a document is voided once.',
        'receipt-text-as-pdf' => 'receipt.pdf is named as a PDF, but its contents are plain text. A receipt is a PDF, JPEG, PNG or WebP file.',
        'receipt-12mb-scan' => 'scan-2027-05.pdf is 12.0 MB. A receipt is at most 10 MB.',
        'transfer-to-itself' => 'From and To are both 1010 Checking. A transfer moves money between two different accounts: choose another in To.',
    ];

    /** @var list<string> */
    private array $made = [];

    public function test_the_fixture_replays_through_the_services(): void
    {
        $expected = self::expensesExpected();
        $attempts = self::expensesFixture()['not_posted'];

        $this->replayLarkspurExpenses(function (string $after) use ($attempts): void {
            foreach ($attempts as $attempt) {
                if ($attempt['after'] === $after) {
                    $this->attempt($attempt);
                }
            }
        });

        $this->assertEqualsCanonicalizing(array_column($attempts, 'key'), $this->made);
        $this->assertCount(21, $this->made);

        $this->assertTheDefaultAccounts($expected['setup']['default_accounts']);
        $this->assertTheEntries($expected['entries']);
        $this->assertTheDocuments($expected['expenses']);
        $this->assertTheTransfersAndVoids($expected);
        $this->assertTheReceipts($expected['receipts']);
        $this->assertTheCopyForms();
        $this->assertTheTrialBalances($expected['trial_balances']);
        $this->assertTheStatements($expected);
        $this->assertTheLedgers($expected['ledgers']);
        $this->assertTheDays($expected);
        $this->assertTheSalesTaxSummaries($expected['sales_tax']);
        $this->assertTheExpensesLists($expected);
        $this->assertTheCsv($expected['expenses_csv']);
        $this->assertTheVendors($expected);
        $this->assertPaidToVendors($expected['paid_to_vendors']);
        $this->assertTheInvoicesAndPayments($expected);

        foreach ($expected['receivables'] as $date => $receivables) {
            $report = app(ByContact::class)->on($date);

            foreach ([[$receivables, $report->receivables], [$expected['payables'][$date], $report->payables]] as [$want, $got]) {
                $this->assertEquals($want['by_contact'], collect($got['rows'])->mapWithKeys(static fn (array $row): array => [$row['contact'] => $row['amount']->minor()])->all(), $date);
                $this->assertSame($want['total'], $got['total']->minor(), $date);
            }
        }

        foreach (['anvil:ledger:check', 'anvil:documents:check'] as $check) {
            [$exit, $output] = $this->artisanRun($check);
            $this->assertSame(0, $exit, $output);
        }

        $this->assertStringContainsString('PASS: 3 receipts checked', $output);
        $this->assertStringNotContainsString('NOTE', $output, 'no stored file is unused');
    }

    /** @param array<string, mixed> $attempt */
    private function attempt(array $attempt): void
    {
        $this->travelTo("{$attempt['attempted_on']} 12:00:00");
        $this->made[] = $attempt['key'];
        $rows = static fn (): array => array_map(static fn (string $table): int => DB::table($table)->count(), ['expenses', 'transfers', 'voids', 'receipts', 'receipt_removals', 'ledger_entries', 'activity_history']) + ['files' => count(ReceiptStore::store()->hashes())];
        $before = $rows();
        $make = fn (): Expense|Transfer|DocumentVoid|Receipt => match ($attempt['action']) {
            'receipt' => $this->receiptFromTheFixture($attempt['receipt'], $attempt['key']),
            'repeat_receipt' => $this->receiptFromTheFixture(collect(self::expensesFixture()['events'])->firstWhere('key', $attempt['request_key']), $attempt['request_key']),
            'void' => $this->voidFromTheFixture($attempt, $attempt['key']),
            'transfer' => $this->transferFromTheFixture($attempt['transfer'], $attempt['key']),
            'repeat_expense' => $this->recordFromTheFixture(Expense::KIND_EXPENSE, collect(self::expensesFixture()['events'])->firstWhere('key', $attempt['request_key']), $attempt['request_key']),
            default => $this->recordFromTheFixture($attempt['action'], $attempt[$attempt['action']], $attempt['key']),
        };

        if ($attempt['outcome'] === 'returns_existing') {
            $first = match ($attempt['action']) {
                'void' => $this->replayedVoids['void-corliss-jun'],
                'receipt', 'repeat_receipt' => $this->replayedReceipts['rcpt-pellbrook-may'],
                default => $this->replayedExpenses[$attempt['request_key']],
            };
            $again = $make();
            $this->assertSame([false, $first], [$again->wasRecentlyCreated, $again->id], $attempt['key']);
        } else {
            try {
                $make();
                $this->fail("{$attempt['key']} was not refused");
            } catch (Refused $refused) {
                $this->assertSame($attempt['refused_because'], $refused->reasons(), $attempt['key']);
                $this->assertSame(self::SENTENCES[$attempt['key']] ?? $refused->refusals()[0]->sentence, $refused->refusals()[0]->sentence, $attempt['key']);
            }
        }

        $this->assertSame($before, $rows(), "{$attempt['key']} wrote nothing");
    }

    /** @param array<string, string> $want vendor => "6010 Workshop rent" */
    private function assertTheDefaultAccounts(array $want): void
    {
        $got = Contact::query()->whereNotNull('default_account_id')->get()->mapWithKeys(static fn (Contact $vendor): array => [$vendor->name => $vendor->defaultAccount->code.' '.$vendor->defaultAccount->name])->all();
        ksort($want);
        ksort($got);
        $this->assertSame($want, $got);
    }

    /** @param list<array<string, mixed>> $expected */
    private function assertTheEntries(array $expected): void
    {
        $entries = LedgerEntry::query()->where('id', '>', self::expensesExpected()['counts']['entries_before'])->orderBy('id')->get();
        $this->assertCount(33, $expected);
        $this->assertCount(33, $entries);
        $contacts = Contact::query()->pluck('name', 'id')->all();
        $numbers = LedgerEntry::query()->pluck('number', 'id')->all();

        foreach ($expected as $index => $want) {
            $entry = $entries[$index];
            $this->assertSame([
                'id' => $want['id'],
                'number' => $want['number'],
                'kind' => $want['kind'],
                'date' => $want['date'],
                'posted_on' => $want['posted_on'],
                'source' => $want['source'],
                'memo' => $want['memo'],
                'reverses' => $want['reverses'],
                'reversed_by' => $want['reversed_by'],
                'lines' => array_map(static fn (array $line): array => [$line['line_no'], $line['account'], $line['debit'] - $line['credit'], $line['contact'], $line['memo']], $want['lines']),
            ], [
                'id' => $entry->id,
                'number' => $entry->number,
                'kind' => $entry->kind,
                'date' => substr((string) $entry->entry_date, 0, 10),
                'posted_on' => $entry->posted_at->toDateString(),
                'source' => ['type' => $entry->source_type, 'id' => $entry->source_id, 'event' => $entry->source_event],
                'memo' => $entry->memo,
                'reverses' => $entry->reverses_entry_id === null ? null : $numbers[$entry->reverses_entry_id],
                'reversed_by' => $entry->reversedBy()->value('number'),
                'lines' => DB::table('ledger_lines')->join('ledger_accounts', 'ledger_accounts.id', '=', 'ledger_lines.account_id')->where('entry_id', $entry->id)->orderBy('line_no')
                    ->get(['line_no', 'code', 'amount_minor', 'contact_id', 'memo'])
                    ->map(static fn (object $line): array => [(int) $line->line_no, (string) $line->code, (int) $line->amount_minor, $line->contact_id === null ? null : $contacts[$line->contact_id], $line->memo])->all(),
            ], $want['key']);
        }
    }

    /** @return array{date: string, entry: string, reason: string}|null a document's void, as the fixture writes it */
    private static function voidOn(string $type, int $id): ?array
    {
        $void = DocumentVoid::query()->with('reversal')->where('document_type', $type)->where('document_id', $id)->first();

        return $void === null ? null : ['date' => substr((string) $void->void_date, 0, 10), 'entry' => (string) $void->reversal?->number, 'reason' => $void->reason];
    }

    /** @param list<array<string, mixed>> $expected */
    private function assertTheDocuments(array $expected): void
    {
        $this->assertCount(21, $expected);
        $this->assertSame(array_column($expected, 'id'), Expense::query()->orderBy('id')->pluck('id')->all());
        $payable = $this->accountId('2200');
        $day = static fn (?string $date): ?string => $date === null ? null : substr($date, 0, 10);

        foreach ($expected as $want) {
            $document = Expense::query()->with(['lines.account', 'contact', 'account', 'refundedExpense', 'copiedFrom', 'refunds', 'entry'])->findOrFail($this->replayedExpenses[$want['key']]);
            $want['account'] = $want['paid_from'] ?? $want['paid_into'];
            $want['request_key'] = md5($want['request_key']);

            $this->assertEquals(array_diff_key($want, ['key' => true, 'paid_from' => true, 'paid_into' => true]), [
                'id' => $document->id,
                'label' => $document->label(),
                'kind' => $document->kind,
                'date' => $day((string) $document->expense_date),
                'recorded_on' => $document->recorded_at->toDateString(),
                'vendor' => $document->contact?->name,
                'account' => "{$document->account->code} {$document->account->name}",
                'method' => $document->method,
                'reference' => $document->reference,
                'memo' => $document->memo,
                'amount' => $document->amount_minor,
                'lines' => $document->lines->map(static fn (ExpenseLine $line): array => ['line_no' => $line->line_no, 'account' => $line->account->code, 'amount' => $line->amount_minor, 'memo' => $line->memo])->all(),
                'refunds' => $document->refundedExpense?->label(),
                'tax_from' => $day($document->tax_from),
                'tax_to' => $day($document->tax_to),
                'tax_paid_over' => $document->kind === Expense::KIND_SALES_TAX_PAYMENT ? (int) $document->lines->where('account_id', $payable)->sum('amount_minor') : null,
                'copied_from' => $document->copiedFrom?->label(),
                'copied_to' => Expense::query()->where('copied_from_expense_id', $document->id)->orderBy('id')->get()->map(static fn (Expense $copy): string => $copy->label())->all(),
                'refunded_by' => $document->refunds->map(static fn (Expense $refund): string => $refund->label())->all(),
                'entry' => $document->entry->number,
                'void' => self::voidOn(Expense::DOCUMENT_TYPE, $document->id),
                'request_key' => $document->request_key,
                'receipts' => Receipts::of($document)->modelKeys(),
            ], $want['key']);
        }
    }

    /** @param array<string, mixed> $expected */
    private function assertTheTransfersAndVoids(array $expected): void
    {
        $this->assertSame([4, 4], [count($expected['transfers']), Transfer::query()->count()]);

        foreach ($expected['transfers'] as $want) {
            $transfer = Transfer::query()->with(['fromAccount', 'toAccount', 'entry'])->findOrFail($this->replayedTransfers[$want['key']]);
            $this->assertEquals(['request_key' => md5($want['request_key'])] + array_diff_key($want, ['key' => true]), [
                'id' => $transfer->id,
                'label' => $transfer->label(),
                'date' => substr((string) $transfer->transfer_date, 0, 10),
                'recorded_on' => $transfer->recorded_at->toDateString(),
                'from' => "{$transfer->fromAccount->code} {$transfer->fromAccount->name}",
                'to' => "{$transfer->toAccount->code} {$transfer->toAccount->name}",
                'amount' => $transfer->amount_minor,
                'reference' => $transfer->reference,
                'memo' => $transfer->memo,
                'entry' => $transfer->entry->number,
                'void' => self::voidOn(Transfer::DOCUMENT_TYPE, $transfer->id),
                'request_key' => $transfer->request_key,
            ], $want['key']);
        }

        $this->assertSame(array_column($expected['voids'], 'key'), array_keys($this->replayedVoids));

        foreach ($expected['voids'] as $index => $want) {
            $void = DocumentVoid::query()->with('reversal')->findOrFail($this->replayedVoids[$want['key']]);
            $this->assertSame(array_diff_key($want, ['key' => true]), [
                // The table gives a void its id, so only the order is this test's.
                'id' => $want['id'],
                'document_type' => $void->document_type,
                'document' => Expense::query()->findOrFail($void->document_id)->label(),
                'date' => substr((string) $void->void_date, 0, 10),
                'reason' => $void->reason,
                'reversal_entry' => $void->reversal?->number,
                'reverses' => LedgerEntry::query()->whereKey($void->reversal?->reverses_entry_id)->value('number'),
            ], $want['key']);
            $this->assertTrue($index === 0 || $void->id > $this->replayedVoids[$expected['voids'][$index - 1]['key']]);
        }
    }

    /** @param list<array<string, mixed>> $expected */
    private function assertTheReceipts(array $expected): void
    {
        $receipts = Receipt::query()->orderBy('id')->get();
        $this->assertCount(3, $expected);
        $this->assertCount(3, $receipts);

        foreach ($expected as $index => $want) {
            $receipt = $receipts[$index];
            $stored = app(StoredReceipts::class)->read($receipt)->bytes;
            $offered = collect(self::expensesFixture()['files'])->firstWhere('name', $receipt->name);
            $bytes = $this->receiptFile($offered['key'])['bytes'];
            $this->assertSame($offered['location_data'], str_contains($bytes, self::PLACE));

            $this->assertSame(array_diff_key($want, ['key' => true]), [
                'id' => $receipt->id,
                'document_type' => $receipt->document_type,
                'document_id' => $receipt->document_id,
                'document' => Expense::query()->findOrFail($receipt->document_id)->label(),
                'name' => $receipt->name,
                'media_type' => $receipt->media_type,
                'size_offered' => strlen($bytes),
                // The fixture does not say how large a picture is once drawn again.
                'size_stored' => $want['drawn_again'] ? null : $receipt->size_bytes,
                'drawn_again' => $stored !== $bytes,
                'location_data_stored' => str_contains($stored, self::PLACE),
                'attached_on' => $receipt->attached_at->toDateString(),
            ], $want['key']);
        }
    }

    /** The two forms "Void and copy" filled: June 3 is open and kept; May 26 is closed, so the form says July 2. */
    private function assertTheCopyForms(): void
    {
        $this->assertSame(['exp-corliss-jun-wrong' => '2027-06-03', 'exp-corliss-fuel-may' => '2027-07-02'], array_map(static fn (array $form): string => $form['expense_date'], $this->copyForms));

        foreach ($this->copyForms as $key => $form) {
            $voided = Expense::query()->with('lines')->findOrFail($this->replayedExpenses[$key]);
            $this->assertSame(
                [$voided->id, $voided->contact_id, $voided->account_id, $voided->amount_minor, $voided->method, $voided->reference, $voided->memo, $voided->lines->map(static fn (ExpenseLine $line): array => [$line->account_id, $line->amount_minor, $line->memo])->all()],
                [$form['copied_from_expense_id'], $form['contact_id'], $form['account_id'], $form['amount_minor'], $form['method'], $form['reference'], $form['memo'], array_map(static fn (array $line): array => [$line['account_id'], $line['amount_minor'], $line['memo']], $form['lines'])],
                $key,
            );
        }
    }

    /** @param array<string, array<string, mixed>> $expected */
    private function assertTheTrialBalances(array $expected): void
    {
        $codes = LedgerAccount::query()->pluck('code', 'id')->all();

        foreach ($expected as $date => $trialBalance) {
            $want = [];
            $got = [];

            foreach ($trialBalance['rows'] as $row) {
                $want[$row['code']] = $row['debit'] - $row['credit'];
            }

            foreach (app(Balances::class)->trialBalance($date) as $id => $balance) {
                $got[$codes[$id]] = $balance->minor();
            }

            // An account at zero may be listed or not.
            $want = array_filter($want);
            ksort($want);
            ksort($got);
            $this->assertSame($want, $got, "the trial balance at {$date}");
        }
    }

    /** @param array<string, mixed> $expected the balance sheets, retained earnings and income statements */
    private function assertTheStatements(array $expected): void
    {
        foreach ($expected['balance_sheets'] as $date => $want) {
            $report = app(BalanceSheet::class)->on($date);
            $this->assertEquals($want, self::balanceSheet($report), "the balance sheet at {$date}");
            $this->assertEquals($expected['retained_earnings'][$date], [
                'posted' => $report->retainedEarningsPosted->minor(),
                'earlier_years_net_income' => $report->earlierYearsNetIncome->minor(),
                'retained_earnings' => $report->retainedEarnings->minor(),
                'net_income_this_year' => $report->netIncomeThisYear->minor(),
            ], "retained earnings at {$date}");
        }

        foreach ($expected['income_statements'] as $label => $want) {
            $report = app(IncomeStatement::class)->between($want['from'], $want['to']);
            $got = ['from' => $report->from, 'to' => $report->to, 'gross_profit' => $report->grossProfit->minor(), 'net_income' => $report->netIncome->minor()];

            foreach (['income' => 'income', 'cost_of_sales' => 'cost_of_sales', 'expense' => 'expenses', 'other_income' => 'other_income', 'other_expense' => 'other_expenses'] as $part => $name) {
                $got[$name] = self::rowsOf($report->parts[$part]['rows']);
                $got["total_{$name}"] = $report->parts[$part]['total']->minor();
            }

            $this->assertEquals($want, $got, "the income statement for {$label}");
        }
    }

    /** @return array<string, mixed> a balance sheet as the fixture writes it */
    private static function balanceSheet(BalanceSheetReport $report): array
    {
        $section = static fn (string $name): array => array_map(static fn (array $subtype): array => self::rowsOf($subtype['rows']), $report->sections[$name]);

        return [
            'assets' => $section('asset'),
            'liabilities' => $section('liability'),
            'equity' => $section('equity'),
            'retained_earnings' => $report->retainedEarnings->minor(),
            'net_income_this_year' => $report->netIncomeThisYear->minor(),
            'total_assets' => $report->totalAssets->minor(),
            'total_liabilities' => $report->totalLiabilities->minor(),
            'total_equity' => $report->totalEquity->minor(),
            'total_liabilities_and_equity' => $report->totalLiabilitiesAndEquity()->minor(),
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return list<array{code: string, name: string, amount: int}>
     */
    private static function rowsOf(array $rows): array
    {
        return array_map(static fn (array $row): array => ['code' => $row['account']->code, 'name' => $row['account']->name, 'amount' => $row['amount']->minor()], $rows);
    }

    /** @param array<string, array<string, mixed>> $expected */
    private function assertTheLedgers(array $expected): void
    {
        foreach ($expected as $label => $want) {
            $got = [];

            foreach (app(GeneralLedger::class)->between(...explode(' to ', $label))->ledgers as $ledger) {
                $got[$ledger['account']->code] = [
                    'name' => $ledger['account']->name,
                    'balance_before' => $ledger['balance_before']->minor(),
                    'lines' => array_map(static fn (array $line): array => [
                        'date' => $line['date'], 'number' => $line['number'], 'memo' => $line['memo'], 'line_memo' => $line['line_memo'], 'contact' => $line['contact'],
                        'debit' => $line['debit']->minor(), 'credit' => $line['credit']->minor(), 'balance' => $line['balance']->minor(),
                    ], $ledger['lines']),
                    'balance_after' => $ledger['balance_after']->minor(),
                ];
            }

            foreach ($want as $code => $ledger) {
                $this->assertEquals($ledger, $got[$code] ?? null, "the ledger of {$code}, {$label}");
            }

            $this->assertEqualsCanonicalizing(array_keys($want), array_keys($got), $label);
        }
    }

    /** @param array<string, mixed> $expected what the card owes, what moved each money account, and the equation, day by day */
    private function assertTheDays(array $expected): void
    {
        $card = LedgerAccount::query()->findOrFail($this->accountId('2010'));
        $owed = [];

        foreach ($expected['card_balance_by_day']['2010'] as $day => $want) {
            $owed[$day] = app(CardAccounts::class)->owed($card, $day)->minor();
        }

        $this->assertSame($expected['card_balance_by_day']['2010'], $owed);

        foreach ($expected['money_accounts_by_day'] as $code => $days) {
            $got = DB::table('ledger_lines')->where('account_id', $this->accountId((string) $code))->whereBetween('entry_date', ['2027-05-01', '2027-07-31'])
                ->orderBy('entry_date')->get(['entry_date', 'amount_minor'])->groupBy(static fn (object $line): string => substr((string) $line->entry_date, 0, 10))
                ->map(static fn ($lines): int => (int) $lines->sum('amount_minor'))->all();
            $this->assertSame(array_map(static fn (array $day): int => $day['ledger'], $days), $got, "what moved {$code} each day");
        }

        foreach ($expected['equation_by_day']['days'] as $day => $want) {
            $report = app(BalanceSheet::class)->on($day);
            $this->assertSame($want, [$report->totalAssets->minor(), $report->totalLiabilities->minor(), $report->totalEquity->minor()], "assets, liabilities and equity on {$day}");
        }
    }

    /**
     * Each period's summary; and, from the start of the books, the fixture's account check: what documents charged, less
     * what was paid over, plus every other entry, is what the account holds.
     *
     * @param  array<string, array<string, mixed>>  $expected
     */
    private function assertTheSalesTaxSummaries(array $expected): void
    {
        $this->assertSame(['2027-Q2', '2027-07', '2027-04-to-07'], array_keys($expected));

        foreach ($expected as $label => $want) {
            $summary = app(SalesTaxSummary::class)->between($want['from'], $want['to']);
            $this->assertSame($want['by_rate'], array_map(static fn (array $row): array => array_diff_key($row, ['rate' => true]), $summary['by_rate']), $label);

            foreach (['net', 'account_moved_by_documents', 'paid_over', 'paid_over_total', 'account_moved_by_payments', 'account_moved_by_other_entries', 'other_entries', 'account_moved', 'balance_before'] as $field) {
                $this->assertSame($want[$field], $summary[$field], "{$field} in {$label}");
            }

            $this->assertSame([0, true, $want['account_check']['balance']], [$summary['difference'], $summary['agrees'], $summary['balance']], $label);

            $check = $want['account_check'];
            $whole = app(SalesTaxSummary::class)->between('2026-01-01', $check['on']);
            $this->assertSame(
                [$check['charged_by_documents'], $check['paid_over'], $check['other_entries'], $check['other_entries_named'], $check['balance'], 0],
                [$whole['account_moved_by_documents'], $whole['paid_over_total'], $whole['account_moved_by_other_entries'], $whole['other_entries'], $whole['balance'], $whole['balance_before']],
                "the account check on {$check['on']}",
            );
        }
    }

    /**
     * Each month's list, and the three together: its rows, how many, what they come to by vendor, account and
     * paid-from account, and the void documents left out. Money out is each month's total.
     *
     * @param  array<string, mixed>  $expected
     */
    private function assertTheExpensesLists(array $expected): void
    {
        $this->assertSame(['2027-05', '2027-06', '2027-07', '2027-05-to-07'], array_keys($expected['expenses_list']));

        foreach ($expected['expenses_list'] as $label => $want) {
            $report = app(ExpenseList::class)->read(new ExpenseFilter($want['from'], $want['to']));
            $amounts = static fn (array $rows): array => collect($rows)->mapWithKeys(static fn (array $row): array => [self::nameOf($row['account']) => $row['amount']->minor()])->all();
            $withVoids = app(ExpenseList::class)->read(new ExpenseFilter($want['from'], $want['to'], showVoids: true));

            $this->assertSame($want, [
                'from' => $report->filter->from,
                'to' => $report->filter->to,
                'count' => $report->count,
                'total' => $report->total->minor(),
                'by_vendor' => collect($report->byVendor)->mapWithKeys(static fn (array $row): array => [$row['vendor'] ?? PaidToVendors::NO_VENDOR => $row['amount']->minor()])->all(),
                'by_account' => $amounts($report->byAccount),
                'by_paid_from' => $amounts($report->byMoneyAccount),
                'voids_hidden' => array_column(array_reverse(array_filter($withVoids->rows, static fn (array $row): bool => $row['void_date'] !== null)), 'label'),
            ], $label);

            $rows = array_filter($expected['expenses'], static fn (array $row): bool => $row['date'] >= $want['from'] && $row['date'] <= $want['to']);
            usort($rows, static fn (array $a, array $b): int => [$b['date'], $b['id']] <=> [$a['date'], $a['id']]);
            $rows = array_map(static fn (array $row): array => [
                $row['date'], $row['label'], $row['reference'], $row['vendor'], $row['paid_from'] ?? $row['paid_into'], count($row['lines']),
                $row['kind'] === Expense::KIND_VENDOR_REFUND ? -$row['amount'] : $row['amount'], count($row['receipts']), $row['void']['date'] ?? null,
            ], $rows);
            $read = static fn (array $rows): array => array_map(static fn (array $row): array => [
                $row['date'], $row['label'], $row['reference'], $row['vendor'], self::nameOf($row['money_account']), $row['lines'], $row['amount']->minor(), $row['receipts'], $row['void_date'],
            ], $rows);
            $this->assertSame($rows, $read($withVoids->rows), "{$label}, voids shown");
            $this->assertSame(array_values(array_filter($rows, static fn (array $row): bool => $row[8] === null)), $read($report->rows), "{$label}, voids left out");
            $this->assertSame([count($want['voids_hidden']), $want['total']], [$report->voids, $withVoids->total->minor()], $label);
        }

        $moneyOut = [];

        foreach (['2027-06-10', '2027-07-31'] as $day) {
            $home = app(MoneyOut::class)->on($day);
            $moneyOut[substr($home['last_month']['from'], 0, 7)] = $home['last_month']['total']->minor();
            $moneyOut[substr($day, 0, 7)] = $home['this_month']['total']->minor();
            $this->assertSame([['2010 Credit card', $expected['card_balance_by_day']['2010'][$day]]], array_map(static fn (array $card): array => [self::nameOf($card['account']), $card['owed']->minor()], $home['cards']));
        }

        $this->assertSame($expected['money_out'], $moneyOut);
    }

    private static function nameOf(LedgerAccount $account): string
    {
        return "{$account->code} {$account->name}";
    }

    /** @param list<array<string, mixed>> $expected the file, byte for byte: every line of all 21 documents, voids shown */
    private function assertTheCsv(array $expected): void
    {
        $this->assertCount(28, $expected);
        $csv = new CsvWriter(['Date', 'Id', 'Kind', 'Reference', 'Vendor', 'Paid from', 'Account code', 'Account name', 'Line amount', 'Line memo', 'Receipt count', 'Void date']);

        foreach ($expected as $row) {
            $csv->row(array_values(array_replace($row, ['line_amount' => Money::ofMinor($row['line_amount'])])));
        }

        $this->assertSame($csv->contents(), app(ExpenseList::class)->csv(new ExpenseFilter('2027-05-01', '2027-07-31', showVoids: true)));
    }

    /** @param array<string, mixed> $expected every vendor's page for May to July, as it stands on July 31, and the vendors' list */
    private function assertTheVendors(array $expected): void
    {
        $reading = app(VendorReading::class);
        $all = [];

        foreach ($reading->all('2027-07-31') as $row) {
            $all[$row['contact']->name] = [$row['default_account'] === null ? null : self::nameOf($row['default_account']), $row['paid_this_year']->minor(), $row['paid_last_year']->minor(), $row['payables']->minor()];
        }

        $this->assertSame(array_map(static fn (array $page): array => [$page['default_account'], $page['paid_this_year'], $page['paid_last_year'], $page['payables_owed']], $expected['vendor_pages']), $all);

        foreach ($expected['vendor_pages'] as $name => $want) {
            $page = $reading->page(Contact::query()->where('name', $name)->firstOrFail(), '2027-05-01', '2027-07-31', '2027-07-31');

            $this->assertSame($want, [
                'name' => $page['contact']->name,
                'default_account' => $page['default_account'] === null ? null : self::nameOf($page['default_account']),
                'totals_by_account' => collect($page['by_account'])->mapWithKeys(static fn (array $row): array => [self::nameOf($row['account']) => $row['amount']->minor()])->all(),
                'total' => $page['total']->minor(),
                'documents' => array_map(static fn (array $row): array => ['document' => $row['label'], 'date' => $row['date'], 'amount' => $row['amount']->minor(), 'void' => $row['void_date']], $page['documents']),
                'payables_owed' => $page['payables']->minor(),
                'paid_this_year' => $page['paid_this_year']->minor(),
                'paid_last_year' => $page['paid_last_year']->minor(),
            ], $name);
        }
    }

    /** @param array<int|string, array<string, mixed>> $expected */
    private function assertPaidToVendors(array $expected): void
    {
        $this->assertSame([2026, 2027], array_keys($expected));
        $amounts = static fn (array $row): array => ['by_bank' => $row['by_bank']->minor(), 'by_card' => $row['by_card']->minor(), 'total' => $row['total']->minor()];

        foreach ($expected as $year => $want) {
            $paid = app(PaidToVendors::class)->in((int) $year);

            // The fixture ends on July 31, 2027, so its 2027 is as of then; the reading takes the whole year.
            $this->assertSame([$want['from'], "{$year}-12-31"], [$paid['from'], $paid['to']]);
            $this->assertSame($want['rows'], collect($paid['rows'])->mapWithKeys(static fn (array $row): array => [$row['vendor'] ?? PaidToVendors::NO_VENDOR => $amounts($row)])->all(), (string) $year);
            $this->assertSame($want['totals'], $amounts($paid), (string) $year);
            $this->assertFalse($want['journal_entries_counted']);
        }
    }

    /** @param array<string, mixed> $expected the months' invoices and payments, and how many entries of each kind there are */
    private function assertTheInvoicesAndPayments(array $expected): void
    {
        $this->assertCount(3, $expected['invoices']);
        $this->assertCount(2, $expected['payments']);

        foreach ($expected['invoices'] as $want) {
            $invoice = Invoice::query()->where('number', $want['number'])->firstOrFail();
            $this->assertSame(
                [$want['id'], $want['issue_date'], $want['due_date'], $want['subtotal'], $want['tax'], $want['total'], $want['entry']],
                [$invoice->id, substr((string) $invoice->issue_date, 0, 10), substr((string) $invoice->due_date, 0, 10), $invoice->subtotal_minor, $invoice->tax_minor, $invoice->total_minor, LedgerEntry::query()->whereKey($invoice->entry_id)->value('number')],
                $want['number'],
            );

            foreach ($want['open_balance_from'] as $day => $open) {
                $this->assertSame($open, app(Settlements::class)->openBalance($invoice, (string) $day), "{$want['number']} open on {$day}");
            }
        }

        foreach ($expected['payments'] as $want) {
            $payment = CustomerPayment::query()->findOrFail($want['id']);
            $this->assertSame(
                [$want['customer'], $want['date'], $want['amount'], $want['reference'], $want['entry']],
                [Contact::query()->whereKey($payment->contact_id)->value('name'), substr((string) $payment->payment_date, 0, 10), $payment->amount_minor, $payment->reference, LedgerEntry::query()->whereKey($payment->entry_id)->value('number')],
                $want['key'],
            );
        }

        $kinds = LedgerEntry::query()->where('id', '>', $expected['counts']['entries_before'])->pluck('kind')->countBy()->all();
        $this->assertEquals($expected['counts']['by_kind'], $kinds);
    }
}
