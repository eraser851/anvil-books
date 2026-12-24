<?php

namespace Tests\Feature\Expenses;

use Anvil\Platform\Files\FileKind;
use App\Banking\BankImports;
use App\Banking\BankMatches;
use App\Banking\BankStarts;
use App\Banking\ImportTicks;
use App\Banking\Reconciliations;
use App\Contacts\Contacts;
use App\Expenses\ExpenseForms;
use App\Expenses\ExpenseList;
use App\Expenses\ExpenseVoids;
use App\Expenses\PaidToVendors;
use App\Expenses\Receipts;
use App\Http\Expenses\PaidToVendorsCsv;
use App\Models\BankStartItem;
use App\Models\Contact;
use App\Models\DocumentVoid;
use App\Models\Expense;
use App\Models\LedgerEntry;
use App\Models\LedgerLine;
use App\Models\ReceiptRemoval;
use Closure;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\ReadsBookPages;
use Tests\Support\ReplaysLarkspurExpenses;
use Tests\Support\SendsExpenseForms;
use Tests\TestCase;

/**
 * docs/expenses.md held to the code: each refusal its table gives is asked of the
 * pages and must be what they say, each limit is the code's constant, each figure
 * is the expenses fixture's (expected.json), and the names of buttons and columns
 * are the pages' own. A change to any of them that leaves the page behind fails here.
 */
class ExpensesDocTest extends TestCase
{
    use ReadsBookPages;
    use ReplaysLarkspurExpenses;
    use RunsOnEngines;
    use SendsExpenseForms;

    /** @return array<string, Closure(): TestResponse> each refusal the page's table gives, asked of the pages after the fixture's last event */
    private function attempts(): array
    {
        $lines = fn (array ...$lines): array => array_combine(range(1, count($lines)), array_map(fn (array $line): array => ['account' => (string) $this->accountId($line[0]), 'amount' => $line[1], 'memo' => ''], $lines));
        $vendor = fn (string $name): string => (string) Contact::query()->where('name', $name)->value('id');
        $form = fn (array $fields, array $rows): array => $fields + ['key' => md5(serialize([$fields, $rows])), 'date' => '2027-07-20', 'account' => (string) $this->accountId('1010'), 'method' => '', 'reference' => '', 'memo' => '', 'vendor' => $vendor('Ashgrove Accounting'), 'amount' => '450.00', 'lines' => $rows];
        $expense = fn (array $fields, array ...$rows): TestResponse => $this->askToRecord($form($fields, $lines(...$rows)));
        $refund = fn (array $fields, array ...$rows): TestResponse => $this->askToRecord($form($fields, $lines(...$rows)), 'expenses.refunds.store');
        $void = fn (int $id, string $date, string $reason): TestResponse => $this->post(route('expenses.void.store', $id), ['key' => md5("{$id}{$date}{$reason}"), 'date' => $date, 'reason' => $reason, 'action' => 'void']);
        $receipt = fn (string $name, string $bytes): TestResponse => $this->followingRedirects()->post(route('expenses.receipts.store', 20), ['key' => md5($name), 'file' => self::upload(['name' => $name, 'bytes' => $bytes])]);

        return [
            'lines' => fn () => $expense([], ['6100', '449.99']),
            'zero' => fn () => $expense([], ['6100', '450.00'], ['6120', '0.00']),
            'bank' => fn () => $expense([], ['1020', '450.00']),
            'receivables' => fn () => $expense([], ['1200', '450.00']),
            'tax' => fn () => $expense([], ['2200', '450.00']),
            'retired account' => fn () => $expense([], ['6110', '450.00']),
            'payables' => fn () => $expense(['vendor' => ''], ['2100', '450.00']),
            'closed' => fn () => $expense(['date' => '2027-06-30'], ['6100', '450.00']),
            'retired vendor' => fn () => $expense(['vendor' => $vendor('Fernhill Payroll Services')], ['6100', '450.00']),
            'refund vendor' => fn () => $refund(['vendor' => ''], ['6100', '450.00']),
            'refund over' => fn () => $refund(['vendor' => $vendor('Keyline Parts Supply'), 'refunds' => '4', 'amount' => '400.00'], ['5010', '400.00']),
            'refund early' => fn () => $refund(['vendor' => $vendor('Keyline Parts Supply'), 'refunds' => '20', 'amount' => '10.00', 'date' => '2027-07-05'], ['5010', '10.00']),
            'tax over' => fn () => $this->askToRecord(['key' => md5('t'), 'date' => '2027-07-31', 'account' => (string) $this->accountId('1010'), 'vendor' => $vendor('Brindlewick Revenue Office'), 'tax_from' => '2027-07-01', 'tax_to' => '2027-07-31', 'tax_paid_over' => '1.00', 'method' => '', 'reference' => '', 'memo' => '', 'lines' => []], 'sales.tax.payments.store'),
            'same account' => fn () => $this->askToRecord(['key' => md5('s'), 'date' => '2027-07-20', 'from' => (string) $this->accountId('1010'), 'to' => (string) $this->accountId('1010'), 'amount' => '1.00', 'reference' => '', 'memo' => ''], 'expenses.transfers.store'),
            'void reason' => fn () => $void(20, '2027-07-31', ''),
            'void early' => fn () => $void(20, '2027-07-05', 'Entered twice'),
            'void refunded' => fn () => $void(4, '2027-07-31', 'Entered twice'),
            'void matched' => function () use ($void): TestResponse {
                $this->bankHasExpense19OnAugust20();

                return $void(19, '2027-08-31', 'Entered twice');
            },
            'void reconciled' => function () use ($void): TestResponse {
                app(Reconciliations::class)->finish(['account_id' => $this->accountId('1010'), 'end_date' => '2027-08-31', 'closing_minor' => $this->checkingOnJuly31()], md5('August'));

                return $void(19, '2027-08-31', 'Entered twice');
            },
            'void before the bank start' => fn () => $void(1, '2027-08-31', 'Entered twice'),
            'receipt kind' => fn () => $receipt('receipt.pdf', 'words'),
            'receipt size' => fn () => $receipt('scan.pdf', $this->receiptPdf('Scan', 12 * 1024 * 1024)),
            'receipt count' => function () use ($receipt): TestResponse {
                foreach (range(1, Receipts::LIMIT) as $n) {
                    $receipt("receipt-{$n}.pdf", $this->receiptPdf("Receipt {$n}"))->assertOk();
                }

                return $receipt('one-more.pdf', $this->receiptPdf('One more'));
            },
        ];
    }

    private function checkingOnJuly31(): int
    {
        return (int) LedgerLine::query()->where('account_id', $this->accountId('1010'))->where('entry_date', '<=', '2027-07-31')->sum('amount_minor');
    }

    /** A bank start on July 31, 2027 with Expense 19 outstanding, and the bank's line of August 20 matched to it: no document and no entry is written. */
    private function bankHasExpense19OnAugust20(): void
    {
        $this->travelTo('2027-08-31 12:00:00');
        $checking = $this->accountId('1010');
        $money = LedgerLine::query()->where('entry_id', Expense::query()->findOrFail(19)->entry_id)->where('account_id', $checking)->sole();
        app(BankStarts::class)->give(['account_id' => $checking, 'start_date' => '2027-07-31', 'bank_minor' => $this->checkingOnJuly31() - $money->amount_minor, 'outstanding' => [$money->id], 'old_items' => []], md5('start'));
        $line = app(BankImports::class)->type($checking, [['date' => '2027-08-20', 'description' => 'PAYROLL', 'check_number' => null, 'amount_minor' => $money->amount_minor]], new ImportTicks, md5('line'))->import?->lines()->sole();
        app(BankMatches::class)->make(['account_id' => $checking, 'bank_lines' => [['id' => $line?->id, 'attempt' => 0]], 'ledger_lines' => [], 'start_items' => [BankStartItem::query()->sole()->id]], md5('match'));
    }

    public function test_every_refusal_in_the_table_is_what_the_pages_say(): void
    {
        $this->replayLarkspurExpenses();
        $this->travelTo('2027-07-31 12:00:00');
        $this->app->make(Contacts::class)->retire(Contact::query()->where('name', 'Fernhill Payroll Services')->sole());
        $said = $this->saidInTheTable();
        $attempts = $this->attempts();
        $this->assertSameSize($said, $attempts, 'one attempt for each row, in the table\'s order');
        $written = [Expense::query()->count(), ReceiptRemoval::query()->count(), DocumentVoid::query()->count(), LedgerEntry::query()->count()];

        foreach (array_values($attempts) as $index => $attempt) {
            $what = array_keys($attempts)[$index];
            $html = (string) $attempt()->assertStatus(422)->getContent();
            $this->assertPageSays($html, $said[$index]);
            $this->assertStringContainsString($said[$index], $this->textOf($html, '//div[contains(@class, "error-summary") or contains(@class, "notice") or contains(@class, "callout")]'), "{$what}: it is said as the reason");
        }

        $this->assertSame($written, [Expense::query()->count(), ReceiptRemoval::query()->count(), DocumentVoid::query()->count(), LedgerEntry::query()->count()], 'nothing was recorded');
    }

    public function test_the_limits_and_the_kinds_are_the_codes_own(): void
    {
        $doc = self::doc();
        $megabytes = intdiv((int) config('anvil.transfer.file_stores.receipts.max_bytes'), 1048576);
        $kinds = array_map(FileKind::label(...), FileKind::ALL);
        $last = array_pop($kinds);

        foreach ([
            'A document can have up to **'.Receipts::LIMIT.' receipts**',
            "up to {$megabytes} MB for one file",
            "share {$megabytes} MB",
            '**Kinds:** '.implode(', ', $kinds)." and {$last}.",
            'a check number, say (up to '.ExpenseForms::REFERENCE_LIMIT.' characters)',
            'a memo if you want one (up to '.ExpenseForms::MEMO_LIMIT.' characters)',
            'an optional memo for each (up to '.ExpenseForms::LINE_MEMO_LIMIT.' characters)',
            'An expense has 1 to '.ExpenseForms::LINES_LIMIT.' lines.',
            'the reason (up to '.ExpenseVoids::REASON_LIMIT.' characters)',
            'newest first, '.ExpenseList::PER_PAGE.' to a page',
            '"'.PaidToVendors::SENTENCE.'"',
            '"'.PaidToVendors::NOT_COUNTED.'"',
            '`'.implode(', ', ExpenseList::CSV_HEADER).'`',
            '`'.implode(', ', PaidToVendorsCsv::HEADER).'`',
        ] as $said) {
            $this->assertStringContainsString($said, $doc);
        }

        $this->assertSame(['check', 'debit card', 'card', 'bank transfer', 'cash', 'other'], array_map(static fn (string $method): string => str_replace('_', ' ', $method), Expense::METHODS));
        $this->assertStringContainsString('check, debit card, card, bank transfer, cash or other', $doc);
    }

    public function test_every_amount_and_document_is_the_fixtures_own(): void
    {
        $doc = self::doc();
        $expected = self::expensesExpected();
        $documents = array_column($expected['expenses'], null, 'label');
        $dollars = static fn (int $cents): string => '$'.self::plainCents($cents);
        $line = static fn (string $label, int $index): string => $dollars($documents[$label]['lines'][$index]['amount']);
        $amount = static fn (string $label): string => $dollars($documents[$label]['amount']);
        $transfers = array_column($expected['transfers'], null, 'label');
        $may = $expected['income_statements']['2027-05'];
        $on6030 = static fn (string $month): int => array_column($expected['income_statements'][$month]['expenses'], 'amount', 'code')['6030'];
        $left = $documents['Expense 4']['amount'] - $documents['Refund 7']['amount'];

        // Each sentence with its figures put in from expected.json.
        $sentences = [
            "Larkspur's fuel on May 7, 2027 is as short as an expense gets: {$amount('Expense 3')} to Corliss Fuel and Auto",
            "Larkspur's payroll service took {$amount('Expense 19')}: wages {$line('Expense 19', 0)} on 6200, payroll taxes {$line('Expense 19', 1)} on 6210, and its fee of {$line('Expense 19', 2)} on 6220",
            "On July 12 Keyline Parts Supply charged {$amount('Expense 20')}: hammer shanks {$line('Expense 20', 0)}, less {$dollars(-$documents['Expense 20']['lines'][1]['amount'])} for a returned core",
            "On May 10 one card charge of {$amount('Expense 4')} at Keyline was a tool of {$line('Expense 4', 0)}, on 1500, and parts of {$line('Expense 4', 1)}, on 5010",
            "Larkspur's loan payment of {$amount('Expense 12')} on June 2 was {$line('Expense 12', 0)} of interest on 8510, which is an expense, and {$line('Expense 12', 1)} on 2700",
            "On May 28 the owner took out {$amount('Expense 9')}: one line on 3020",
            "Expense 4, Keyline's {$amount('Expense 4')} above, is entry {$documents['Expense 4']['entry']}.",
            "wrote check {$documents['Expense 1']['reference']} to Cedar Lane Properties for {$amount('Expense 1')}: May's rent of {$line('Expense 1', 0)} on 6010, and December's utilities bill of {$line('Expense 1', 1)} on 2100",
            "Larkspur put {$amount('Expense 13')} of van upkeep on 6050 Office supplies on June 3 (Expense 13)",
            "{$amount('Expense 8')} of fuel on May 26 (Expense 8) was the owner's own",
            "Refund 7, {$amount('Refund 7')} into the card account, linked to {$documents['Refund 7']['refunds']}. A further refund of Expense 4 could be up to {$dollars($left)}.",
            "On June 15 Larkspur moved {$dollars($transfers['Transfer 2']['amount'])} from savings to checking.",
            "On July 26 Larkspur paid {$dollars($transfers['Transfer 4']['amount'])}, the balance of June 30; on July 31 the card was owed {$dollars($expected['card_balance_by_day']['2010']['2027-07-31'])}",
            "Larkspur's payment of July 15 was {$amount('Tax payment 21')}: {$line('Tax payment 21', 0)} collected from April to June, and {$line('Tax payment 21', 1)} it had not collected.",
            "The list's total is {$dollars($expected['expenses_list']['2027-05']['total'])}, without the {$amount('Expense 8')} of fuel that was voided on July 2.",
            "still has the {$amount('Expense 8')}, in the {$dollars($on6030('2027-05'))} on 6030; July's shows 6030 at {$dollars(-$on6030('2027-07'))} below zero.",
            "Cedar Lane's {$dollars($expected['paid_to_vendors']['2027']['rows']['Cedar Lane Properties']['total'])} has December's {$line('Expense 1', 1)} in it.",
        ];

        foreach ($sentences as $sentence) {
            $this->assertStringContainsString($sentence, $doc);
        }

        $this->assertNotSame([], $may['expenses']);
        $this->assertSame($transfers['Transfer 4']['amount'], $expected['card_balance_by_day']['2010']['2027-06-30'], 'the card payment is June 30\'s balance');
        $this->assertSame(0, $expected['payables']['2027-05-31']['total'], 'the old bills are paid');

        // The dates and the accounts those sentences name.
        foreach ([
            'Expense 1' => ['2027-05-03', ['6010', '2100']], 'Expense 3' => ['2027-05-07', ['6030']], 'Expense 4' => ['2027-05-10', ['1500', '5010']], 'Refund 7' => ['2027-05-24', ['5010']],
            'Expense 8' => ['2027-05-26', ['6030']], 'Expense 9' => ['2027-05-28', ['3020']], 'Expense 12' => ['2027-06-02', ['8510', '2700']], 'Expense 13' => ['2027-06-03', ['6050']],
            'Expense 14' => ['2027-06-03', ['6030']], 'Expense 18' => ['2027-07-02', ['3020']], 'Expense 19' => ['2027-07-06', ['6200', '6210', '6220']], 'Expense 20' => ['2027-07-12', ['5010', '5010']],
            'Tax payment 21' => ['2027-07-15', ['2200', '7010']],
        ] as $label => [$date, $accounts]) {
            $this->assertSame([$date, $accounts], [$documents[$label]['date'], array_column($documents[$label]['lines'], 'account')], $label);
        }

        $this->assertSame(['2027-07-02', '2027-06-04', 'Expense 8', 'Expense 13'], [$documents['Expense 8']['void']['date'], $documents['Expense 13']['void']['date'], $documents['Expense 18']['copied_from'], $documents['Expense 14']['copied_from']]);
        $this->assertSame(['2027-06-15', '2027-07-26'], [$transfers['Transfer 2']['date'], $transfers['Transfer 4']['date']]);

        // The table of the year, and no other: each vendor, the row with none, and the totals.
        $year = $expected['paid_to_vendors']['2027'];
        $rows = [];

        foreach ([...$year['rows'], 'Total' => $year['totals']] as $name => $row) {
            $rows[] = "| {$name} | ".self::plainCents($row['by_bank']).' | '.self::plainCents($row['by_card']).' | '.self::plainCents($row['total']).' |';
        }

        $this->assertStringContainsString("|---|---|---|---|\n".implode("\n", $rows)."\n\n", $doc);
    }

    public function test_the_words_it_puts_in_bold_and_quotes_are_the_pages_own(): void
    {
        $this->replayLarkspurExpenses();
        $this->travelTo('2027-07-31 12:00:00');
        $doc = self::doc();
        $keyline = (int) Contact::query()->where('name', 'Keyline Parts Supply')->value('id');

        // The page it is on => what the doc says is there.
        $pages = [
            [route('expenses'), ['New expense', 'Record a refund', 'No receipt', 'Show voids', 'Download CSV', 'Vendors', 'Transfers', 'Year totals']],
            [route('expenses.create'), ['Update totals', 'Vendor', 'Paid from']],
            [route('expenses.show', 20), ['Void', 'Void and copy', 'Record a refund']],
            [route('expenses.show', 4), ['1500 Tools and equipment is an asset: this line is not an expense.']],
            [route('expenses.vendors'), ['Download CSV', 'Default account', 'Payables owed']],
            [route('expenses.vendors.show', $keyline), ['Record a refund']],
            [route('expenses.transfers'), ['Transfer']],
            [route('expenses.transfers.create', ['card' => $this->accountId('2010')]), ['Pay this card', 'Update totals']],
            [route('expenses.totals'), ['Download CSV', PaidToVendors::SENTENCE, PaidToVendors::NOT_COUNTED]],
            [route('sales.tax'), ['Record a payment']],
        ];

        foreach ($pages as [$url, $words]) {
            $html = (string) $this->get($url)->assertOk()->getContent();
            $this->assertPageSays($html, ...$words);

            foreach ($words as $word) {
                $this->assertStringContainsString($word, $doc, $url);
            }
        }

        $vendors = (string) $this->get(route('expenses.vendors', ['format' => 'csv']))->assertOk()->getContent();
        $header = implode(', ', str_getcsv((string) strtok(substr($vendors, 3), "\r\n"), ',', '"', ''));
        $this->assertStringContainsString("`{$header}`", $doc);
    }

    public function test_it_names_no_tax_form_and_no_amount_from_which_one_is_needed_and_is_in_the_index(): void
    {
        $doc = self::doc();
        $this->assertDoesNotMatchRegularExpression('/\\b(?:1099|W-?9|NEC|MISC|IRS|threshold)\\b/i', $doc);
        $this->assertStringContainsString('](expenses.md)', (string) file_get_contents(base_path('docs/README.md')));
        $this->assertStringContainsString('](docs/expenses.md)', (string) file_get_contents(base_path('README.md')));
        $this->assertStringContainsString('](expenses.md)', (string) file_get_contents(base_path('docs/accounting.md')));
        $this->assertStringContainsString('](expenses.md', (string) file_get_contents(base_path('docs/sales-tax.md')));
    }

    private static function doc(): string
    {
        return str_replace("\r\n", "\n", (string) file_get_contents(base_path('docs/expenses.md')));
    }

    /** @return list<string> what each row of the refusals' table quotes, in its order */
    private function saidInTheTable(): array
    {
        $table = (string) strstr((string) strstr(self::doc(), '| What | What it says |'), "\n\n", true);
        $rows = array_slice(explode("\n", $table), 2);

        return array_map(function (string $row): string {
            $this->assertSame(1, preg_match('/^\| [^|]+ \| "(.+)" \| [^|]*\|$/', $row, $found), $row);

            return $found[1];
        }, $rows);
    }

    private function textOf(string $html, string $path): string
    {
        $found = (new \DOMXPath($this->loadHtml($html)))->query($path);

        return (string) preg_replace('/\s+/u', ' ', implode(' ', array_map(static fn (\DOMNode $node): string => $node->textContent, iterator_to_array($found))));
    }
}
