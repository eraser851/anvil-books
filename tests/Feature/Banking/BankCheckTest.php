<?php

namespace Tests\Feature\Banking;

use App\Banking\BankCheck;
use App\Banking\BankImports;
use App\Banking\BankMatches;
use App\Banking\BankStarts;
use App\Banking\IncomingLine;
use App\Invoicing\CustomerPayments;
use App\Invoicing\DocumentVoids;
use App\Invoicing\InvoicingSettings;
use App\Ledger\LedgerFault;
use App\Models\BankImport;
use App\Models\BankLine;
use App\Models\Expense;
use Closure;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\MatchesBankLines;
use Tests\TestCase;

/**
 * The bank's part of anvil:ledger:check (BankCheck): starts, imports and
 * matches the services wrote pass, and keep passing as the books go on; one written wrong
 * straight into its tables is found and each fault named. The wrong rows are
 * added, never changed: these tables are insert-only in the tests too.
 */
class BankCheckTest extends TestCase
{
    use MatchesBankLines;
    use RunsOnEngines;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startExpenseBooks();
    }

    public function test_starts_that_hold_pass_and_the_command_counts_them(): void
    {
        [$exit, $output] = $this->artisanRun('anvil:ledger:check');
        $this->assertSame(0, $exit, $output);
        $this->assertStringNotContainsString('bank start', $output, 'nothing is said of what is not there');

        $check = $this->moneyLine('2027-04-28', -85000);
        $this->giveStart($this->startForm(['outstanding' => [$check->id], 'old_items' => [['date' => '2025-12-22', 'amount_minor' => -4000]]]));
        $this->giveStart($this->startForm([], '2010'), 'card');
        app(BankStarts::class)->takeOff($this->giveStart($this->startForm([], '1020'), 'savings'));

        // An entry posted later with an earlier date does not make the start wrong.
        $this->moneyLine('2027-04-15', -2200);

        [$exit, $output] = $this->artisanRun('anvil:ledger:check');
        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString("PASS: 2 bank starts checked; the books' balance less what was outstanding is the bank's balance to the cent, and no account has two.", $output);
    }

    /** @return array<string, array{Closure(self): void, list<string>, string}> what is written wrong, the faults' codes, one sentence */
    public static function wrongStarts(): array
    {
        $name = 'The bank start of 1010 Checking on 2027-04-30';

        return [
            'a cent off the bank' => [static fn (self $test) => $test->writeStart(bank: 1), [BankCheck::START_UNEQUAL], "not the bank's balance of"],
            'a cent off the books' => [static fn (self $test) => $test->writeStart(book: 1, bank: 1), [BankCheck::START_UNEQUAL], "as the books' balance, but the account's lines add up to"],
            'two on one account' => [static function (self $test): void {
                $test->writeStart();
                $test->writeStart();
            }, [BankCheck::START_TWICE], "{$name} stands beside another of the same account. An account has one."],
            'a retired account' => [static function (self $test): void {
                $test->writeStart();
                DB::table('ledger_accounts')->where('code', '1010')->update(['retired_at' => '2027-05-09 12:00:00']);
            }, [BankCheck::START_ACCOUNT], "{$name} stands, but the account is retired. A bank start stands on a bank or card account in use."],
            'an account that is no longer a bank account' => [static function (self $test): void {
                $test->writeStart();
                DB::table('ledger_accounts')->where('code', '1010')->update(['subtype' => 'other_current_asset']);
            }, [BankCheck::START_ACCOUNT], "{$name} stands, but the account is no longer a bank or card account."],
            'an item that is both' => [static function (self $test): void {
                $line = $test->moneyLine('2027-04-28', -85000);
                $test->writeStart([['ledger_line_id' => $line->id, 'old_date' => '2025-12-22', 'amount_minor' => -85000]]);
            }, [BankCheck::START_ITEM], "{$name}: item 1 is a money line and an old item at once."],
            'an item that is neither' => [static fn (self $test) => $test->writeStart([['old_number' => '988', 'amount_minor' => -4000]]), [BankCheck::START_ITEM], 'is neither a money line nor an old item with its date.'],
            'an old item of nothing' => [static fn (self $test) => $test->writeStart([['old_date' => '2025-12-22', 'amount_minor' => 0]]), [BankCheck::START_ITEM], 'item 1 is $0.00.'],
            'another account\'s line' => [static function (self $test): void {
                $line = $test->moneyLine('2027-04-28', -85000, '1020');
                $test->writeStart([['ledger_line_id' => $line->id, 'amount_minor' => -85000]]);
            }, [BankCheck::START_ITEM], 'names a money line of another account.'],
            'a line dated after it' => [static function (self $test): void {
                $line = $test->moneyLine('2027-05-01', -85000);
                $test->writeStart([['ledger_line_id' => $line->id, 'amount_minor' => -85000]]);
            }, [BankCheck::START_ITEM], 'names a money line dated after it.'],
            'a line posted after it' => [static function (self $test): void {
                $last = (int) DB::table('ledger_entries')->max('id');
                $book = $test->booksOn('1010', '2027-04-30');
                $line = $test->moneyLine('2027-04-28', -85000);
                $test->writeStart([['ledger_line_id' => $line->id, 'amount_minor' => -85000]], $book - $test->booksOn('1010', '2027-04-30'), lastEntry: $last, bank: $book - $test->booksOn('1010', '2027-04-30'));
            }, [BankCheck::START_ITEM], 'names a money line posted after the start was given.'],
            'an item of another amount' => [static function (self $test): void {
                $line = $test->moneyLine('2027-04-28', -85000);
                $test->writeStart([['ledger_line_id' => $line->id, 'amount_minor' => -84999]]);
            }, [BankCheck::START_ITEM], "says \u{2212}\$849.99, but its money line is \u{2212}\$850.00."],
        ];
    }

    /**
     * @param  Closure(self): void  $write
     * @param  list<string>  $codes
     */
    #[DataProvider('wrongStarts')]
    public function test_a_start_written_wrong_is_found_and_named(Closure $write, array $codes, string $named): void
    {
        $write($this);

        $faults = app(BankCheck::class)->run();
        $this->assertSame($codes, array_values(array_unique(array_column($faults, 'code'))));
        $this->assertStringContainsString($named, implode("\n", array_column($faults, 'sentence')));

        [$exit, $output] = $this->artisanRun('anvil:ledger:check');
        $this->assertSame(1, $exit);
        $this->assertStringContainsString("FAULT ({$codes[0]}): ", $output);
        $this->assertStringContainsString('FAIL: '.count($faults).' fault', $output);
        $this->assertContainsOnlyInstancesOf(LedgerFault::class, $faults);

        // Taken off, it counts for nothing.
        foreach (DB::table('bank_starts')->pluck('id') as $id) {
            app(BankStarts::class)->takeOff((int) $id);
        }

        $this->assertSame([], app(BankCheck::class)->run());
    }

    /**
     * A start of checking on April 30 written straight into its tables: right, but for what is asked.
     *
     * @param  list<array<string, mixed>>  $items
     * @param  int  $book  how far the books' balance it keeps is out
     * @param  int  $bank  how far the bank's is
     */
    public function writeStart(array $items = [], int $book = 0, int $bank = 0, ?int $lastEntry = null): void
    {
        $books = $this->booksOn('1010', '2027-04-30');
        $start = DB::table('bank_starts')->insertGetId([
            'account_id' => $this->accountId('1010'), 'start_date' => '2027-04-30', 'book_minor' => $books + $book,
            'bank_minor' => $books - array_sum(array_column($items, 'amount_minor')) + $bank, 'last_entry_id' => $lastEntry ?? (int) DB::table('ledger_entries')->max('id'),
            'request_key' => bin2hex(random_bytes(16)), 'started_at' => '2027-05-10 12:00:00', 'started_by' => 1,
        ]);

        foreach ($items as $item) {
            DB::table('bank_start_items')->insert($item + ['bank_start_id' => $start, 'ledger_line_id' => null, 'old_date' => null, 'old_number' => null]);
        }
    }

    public function test_imports_that_hold_pass_and_the_command_counts_them(): void
    {
        $this->giveStart($this->startForm());
        $first = $this->importFile('1010', $this->csvFile([['2027-05-03', -750, 'PARKING'], ['2027-05-03', -750, 'PARKING']]))->import;
        app(BankImports::class)->takeOff($first ?? 0, 'The wrong month');
        $this->importFile('1010', $this->ofxFile($this->ofxStatement([['2027-05-03', -750, 'PARKING', 'P-1']])));

        [$exit, $output] = $this->artisanRun('anvil:ledger:check');
        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString("PASS: 2 bank imports checked, with 3 bank lines; the counts add up to each file's lines, and no line is here twice.", $output);
    }

    /**
     * @return array<string, array{array<string, mixed>, list<array<string, mixed>>, list<string>, string}>
     *                                                                                                      what the import and its lines say other than right, the faults' codes, one sentence
     */
    public static function wrongImports(): array
    {
        return [
            'more lines said than there are' => [['new_count' => 2, 'file_lines' => 2], [[]], [BankCheck::IMPORT_COUNTS], 'Bank import 1 says 2 lines came in, but has 1.'],
            'no line at all' => [[], [], [BankCheck::IMPORT_COUNTS], 'Bank import 1 has no line.'],
            'a line changed after' => [[], [['description' => 'SHOP']], [BankCheck::LINE], 'Bank line 1 does not have the identity its date, amount and words give.'],
            'an amount changed after' => [[], [['amount_minor' => -751]], [BankCheck::LINE], 'does not have the identity'],
            'a line of another account' => [[], [['account_id' => 2]], [BankCheck::LINE], 'Bank line 1 is on another account than its import.'],
            'a line outside the dates' => [['first_date' => '2027-05-04'], [[]], [BankCheck::LINE], "is dated 2027-05-03, outside its import's dates."],
            'a line with no place' => [[], [['ordinal' => 0]], [BankCheck::LINE], 'has no place among the lines alike.'],
        ];
    }

    /**
     * @param  array<string, mixed>  $import
     * @param  list<array<string, mixed>>  $lines
     * @param  list<string>  $codes
     */
    #[DataProvider('wrongImports')]
    public function test_an_import_written_wrong_is_found_and_named(array $import, array $lines, array $codes, string $named): void
    {
        $checking = $this->accountId('1010');
        $id = BankImport::query()->create($import + [
            'account_id' => $checking, 'format' => 'csv', 'first_date' => '2027-05-03', 'last_date' => '2027-05-04', 'file_lines' => 1, 'new_count' => 1,
            'already_here_count' => 0, 'looks_alike_count' => 0, 'before_start_count' => 0, 'reconciled_count' => 0, 'left_out_count' => 0,
            'request_key' => md5('wrong'), 'imported_at' => '2027-05-10 12:00:00', 'imported_by' => 1,
        ])->id;

        foreach ($lines as $line) {
            $line = isset($line['account_id']) ? ['account_id' => $this->accountId('1020')] : $line;
            DB::table('bank_lines')->insert($line + [
                'bank_import_id' => $id, 'account_id' => $checking, 'line_date' => '2027-05-03', 'amount_minor' => -750, 'description' => 'PARKING',
                'identity' => IncomingLine::identityOf(null, '2027-05-03', -750, 'PARKING', null), 'ordinal' => 1,
            ]);
        }

        $faults = app(BankCheck::class)->run();
        $this->assertSame($codes, array_values(array_unique(array_column($faults, 'code'))));
        $this->assertStringContainsString($named, implode("\n", array_column($faults, 'sentence')));

        [$exit, $output] = $this->artisanRun('anvil:ledger:check');
        $this->assertSame(1, $exit);
        $this->assertStringContainsString("FAULT ({$codes[0]}): ", $output);
    }

    public function test_counts_that_do_not_add_up_and_a_line_kept_twice_are_found_where_the_database_lets_them_in(): void
    {
        $this->requireEngine('sqlite');
        DB::statement('DROP TABLE bank_lines');
        DB::statement('CREATE TABLE bank_lines (id integer primary key, bank_import_id integer, account_id integer, line_date text, amount_minor integer, description text, memo text, check_number text, fitid text, identity text, ordinal integer, flag text)');
        $this->giveStart($this->startForm());
        $import = $this->importFile('1010', $this->csvFile([['2027-05-03', -750, 'PARKING'], ['2027-05-03', -750, 'PARKING']]))->import;
        DB::statement('UPDATE bank_lines SET ordinal = 1');
        DB::statement('UPDATE bank_imports SET already_here_count = 4');

        $this->assertSame([
            "Bank import {$import?->id}: its counts add up to 6, but the file had 2 lines.",
            'Bank lines 1 and 2 are one line of the bank, kept twice.',
        ], array_column(app(BankCheck::class)->run(), 'sentence'));
    }

    public function test_matches_that_hold_pass_and_the_command_counts_them(): void
    {
        $check = $this->moneyLine('2027-04-28', -85000);
        $start = $this->giveStart($this->startForm(['outstanding' => [$check->id]]));
        [$cashed, $wrong, $right, $fee] = $this->bankLines([['2027-05-03', -85000], ['2027-05-04', -2500], ['2027-05-05', 2500], ['2027-05-05', -100]]);
        $this->makeMatch($this->matchForm([$cashed], $start->items->all()));
        $this->makeMatch($this->matchForm([$wrong, $right]));
        // Taken off, the lines are matched again, and only the one that stands is counted.
        app(BankMatches::class)->takeOff($this->makeMatch($this->matchForm([$fee], [$money = $this->moneyLine('2027-05-05', -100)])));

        [$exit, $output] = $this->artisanRun('anvil:ledger:check');
        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('PASS: 2 bank matches checked; the two sides of each are equal to the cent, on one account, and no line is in two.', $output);

        $this->makeMatch($this->matchForm([$fee], [$money]));
        // The books' error and its correction, with a reason, hold and are counted too.
        $this->makeMatch(['reason' => 'Entered twice'] + $this->matchForm([], [$this->moneyLine('2027-05-05', -300), $this->moneyLine('2027-05-06', 300)]));
        $this->assertSame([], app(BankCheck::class)->run());
        $this->assertSame(4, app(BankCheck::class)->matchCount());
    }

    /**
     * @return array<string, array{Closure(self): void, list<string>, string}> what is written past the service, the faults' codes, one sentence
     */
    public static function wrongMatches(): array
    {
        return [
            'a cent between the sides' => [static fn (self $test) => $test->writeMatch([['bank_line_id' => $test->line('bank')], ['ledger_line_id' => $test->moneyLine('2027-05-05', -2499)->id, 'amount_minor' => -2499]]),
                [BankCheck::MATCH_UNEQUAL], "Bank match 1: the bank's lines add up to \u{2212}\$25.00 and the books' to \u{2212}\$24.99."],
            'bank lines alone that are not nothing' => [static fn (self $test) => $test->writeMatch([['bank_line_id' => $test->line('bank')]]), [BankCheck::MATCH_UNEQUAL], "and the books' to \$0.00."],
            'money lines alone that are nothing' => [static fn (self $test) => $test->writeMatch([['ledger_line_id' => $test->line('money')], ['ledger_line_id' => $test->moneyLine('2027-05-05', 2500)->id, 'amount_minor' => 2500]]),
                [BankCheck::MATCH_ONE_SIDED], 'Bank match 1 has no bank line, and no reason for matching lines in the books to each other.'],
            'money lines alone that leave something' => [static fn (self $test) => $test->writeMatch([['ledger_line_id' => $test->line('money')], ['ledger_line_id' => $test->moneyLine('2027-05-05', 2499)->id, 'amount_minor' => 2499]], ['reason' => 'Entered twice']),
                [BankCheck::MATCH_ONE_SIDED], "has no bank line, and lines in the books that add up to \u{2212}\$0.01, not \$0.00."],
            'one line in the books alone' => [static fn (self $test) => $test->writeMatch([['ledger_line_id' => $test->line('money')]], ['reason' => 'Why not']), [BankCheck::MATCH_ONE_SIDED], 'has no bank line, and fewer than two lines in the books.'],
            'money lines alone with a line of another account' => [static fn (self $test) => $test->writeMatch([['ledger_line_id' => $test->line('money')], ['ledger_line_id' => $test->moneyLine('2027-05-05', 2500, '1020')->id, 'amount_minor' => 2500]], ['reason' => 'Entered twice']),
                [BankCheck::MATCH_LINE], 'is on another account.'],
            'money lines alone made with a document' => [static fn (self $test) => $test->writeMatch([['ledger_line_id' => $test->line('money')], ['ledger_line_id' => $test->moneyLine('2027-05-05', 2500)->id, 'amount_minor' => 2500]], ['made' => 'recorded', 'document_type' => 'expense', 'document_id' => 1, 'reason' => 'Entered twice']),
                [BankCheck::MATCH_ONE_SIDED], 'it was not made by matching lines in the books to each other.'],
            'no line at all' => [static fn (self $test) => $test->writeMatch([]), [BankCheck::MATCH_ONE_SIDED], 'Bank match 1 has no bank line, and fewer than two'],
            'a money line of another account' => [static fn (self $test) => $test->writeMatch([['bank_line_id' => $test->line('bank')], ['ledger_line_id' => $test->moneyLine('2027-05-05', -2500, '2010')->id]]),
                [BankCheck::MATCH_LINE], 'is on another account.'],
            'a bank line of another account' => [static fn (self $test) => $test->writeMatch([['bank_line_id' => $test->line('bank')], ['ledger_line_id' => $test->moneyLine('2027-05-05', -2500, '1020')->id]], ['account_id' => $test->accountId('1020')]),
                [BankCheck::MATCH_LINE], 'Bank match 1: bank line 1 is on another account.'],
            'an amount that is not the line\'s' => [static fn (self $test) => $test->writeMatch([['bank_line_id' => $test->line('bank'), 'amount_minor' => -2600], ['ledger_line_id' => $test->moneyLine('2027-05-05', -2600)->id, 'amount_minor' => -2600]]),
                [BankCheck::MATCH_LINE], "it says \u{2212}\$26.00 for bank line 1, which is \u{2212}\$25.00."],
            'a row of two lines' => [static fn (self $test) => $test->writeMatch([['bank_line_id' => $test->line('bank'), 'ledger_line_id' => $test->line('money')], ['ledger_line_id' => $test->moneyLine('2027-05-05', -2500)->id]]),
                [BankCheck::MATCH_LINE], 'its row 1 names more than one line.'],
            'a money line settled at the start' => [static fn (self $test) => $test->writeMatch([['bank_line_id' => $test->line('bank')], ['ledger_line_id' => $test->line('settled')]]),
                [BankCheck::MATCH_LINE], 'was settled at the bank start.'],
            'an outstanding item by its ledger line' => [static fn (self $test) => $test->writeMatch([['bank_line_id' => $test->line('bank')], ['ledger_line_id' => $test->line('ticked')]]),
                [BankCheck::MATCH_LINE], 'is an item of the bank start, and is matched as that item only.'],
            'a bank line in two' => [static function (self $test): void {
                $test->writeMatch([['bank_line_id' => $test->line('bank')], ['ledger_line_id' => $test->line('money')]]);
                $test->writeMatch([['bank_line_id' => $test->line('bank')], ['ledger_line_id' => $test->moneyLine('2027-05-05', -2500)->id]]);
            }, [BankCheck::MATCH_TWICE], 'Bank matches 1 and 2 both hold bank line 1. A line is in one match at most.'],
            'a money line in two' => [static function (self $test): void {
                $test->writeMatch([['bank_line_id' => $test->line('bank')], ['ledger_line_id' => $test->line('money')]]);
                $test->writeMatch([['bank_line_id' => $test->line('other')], ['ledger_line_id' => $test->line('money')]]);
            }, [BankCheck::MATCH_TWICE], 'Bank matches 1 and 2 both hold money line'],
            'one check under its two names' => [static function (self $test): void {
                $test->writeMatch([['bank_line_id' => $test->line('bank')], ['ledger_line_id' => $test->line('ticked')]]);
                $test->writeMatch([['bank_line_id' => $test->line('other')], ['start_item_id' => $test->line('item')]]);
            }, [BankCheck::MATCH_LINE, BankCheck::MATCH_TWICE], 'Bank matches 1 and 2 both hold money line'],
            'no word on how it was made' => [static fn (self $test) => $test->writeMatch([['bank_line_id' => $test->line('bank')], ['ledger_line_id' => $test->line('money')]], ['made' => 'guessed']),
                [BankCheck::MATCH_MADE], 'Bank match 1 does not say how it was made.'],
            'a plain match with a document' => [static fn (self $test) => $test->writeMatch([['bank_line_id' => $test->line('bank')], ['ledger_line_id' => $test->line('money')]], ['document_type' => 'expense', 'document_id' => 1]),
                [BankCheck::MATCH_MADE], 'names a document it was made with.'],
            'one recorded with a document that is not there' => [static fn (self $test) => $test->writeMadeWith('expense', 99),
                [BankCheck::MATCH_DOCUMENT], 'Bank match 1 names a document that is not there.'],
            'one recorded with a document of another entry' => [static fn (self $test) => $test->writeMadeWith('expense', $test->anExpense()->id),
                [BankCheck::MATCH_DOCUMENT], 'Bank match 1 names a document, but holds a line of another.'],
            'one recorded with a kind there is not' => [static fn (self $test) => $test->writeMadeWith('invoice', 1),
                [BankCheck::MATCH_DOCUMENT], 'Bank match 1 names a document that is not there.'],
            'one recorded with two lines of the bank' => [static function (self $test): void {
                $expense = $test->anExpense(5000);
                $test->writeMatch([['bank_line_id' => $test->line('bank')], ['bank_line_id' => $test->line('other')], ['ledger_line_id' => $test->moneyOf($expense), 'amount_minor' => -5000]], ['made' => 'recorded', 'document_type' => 'expense', 'document_id' => $expense->id]);
            }, [BankCheck::MATCH_DOCUMENT], 'Bank match 1 is not of one bank line and one line in the books.'],
            'one whose document was voided under it' => [static function (self $test): void {
                $expense = $test->anExpense();
                $test->voidOf($expense, '2027-05-04');
                $test->writeMadeWith('expense', $expense->id, $test->moneyOf($expense));
            }, [BankCheck::MATCH_DOCUMENT], "Bank match 1 stands, but what it recorded from the bank's line is void, and the bank did not return it."],
            'a returned one that names a document' => [static fn (self $test) => $test->writeMadeWith('expense', $test->anExpense()->id, made: 'returned'),
                [BankCheck::MATCH_DOCUMENT], "Bank match 1 names no payment's void and no return."],
            'a returned one that names another document\'s void' => [static function (self $test): void {
                $void = $test->voidOf($test->anExpense(), '2027-05-04');
                $test->writeMadeWith('void', $void->id, made: 'returned');
            }, [BankCheck::MATCH_DOCUMENT], "Bank match 1 names no payment's void and no return."],
            'a returned one of another day' => [static function (self $test): void {
                app(InvoicingSettings::class)->change(['start_date' => '2027-02-01']);
                $payment = app(CustomerPayments::class)->record(['contact_id' => $test->customerOnly()->id, 'payment_date' => '2027-05-01', 'amount_minor' => 2500, 'method' => 'check', 'account_id' => $test->accountId('1010'), 'applications' => [], 'keep_credit' => true], md5('payment'));
                $void = app(DocumentVoids::class)->voidPayment($payment, '2027-05-04', 'Returned', md5('void'));
                $test->writeMadeWith('void', $void->id, (int) DB::table('ledger_lines')->where('entry_id', $void->reversal_entry_id)->where('account_id', $test->accountId('1010'))->value('id'), 'returned');
            }, [BankCheck::MATCH_DOCUMENT], "Bank match 1 names what is not dated as the bank's line is."],
            'a recorded one with none' => [static fn (self $test) => $test->writeMatch([['bank_line_id' => $test->line('bank')], ['ledger_line_id' => $test->line('money')]], ['made' => 'recorded']),
                [BankCheck::MATCH_MADE], 'was made with a document, but does not name it.'],
        ];
    }

    /**
     * @param  Closure(self): void  $write
     * @param  list<string>  $codes
     */
    #[DataProvider('wrongMatches')]
    public function test_a_match_written_past_the_service_is_found_and_named(Closure $write, array $codes, string $named): void
    {
        $this->linesToMatch();
        $write($this);

        $faults = app(BankCheck::class)->run();
        $this->assertSame($codes, array_values(array_unique(array_column($faults, 'code'))), implode("\n", array_column($faults, 'sentence')));
        $this->assertStringContainsString($named, implode("\n", array_column($faults, 'sentence')));

        [$exit, $output] = $this->artisanRun('anvil:ledger:check');
        $this->assertSame(1, $exit);
        $this->assertStringContainsString("FAULT ({$codes[0]}): ", $output);

        if ($codes === [BankCheck::MATCH_MADE]) {
            return;
        }

        // Taken off, it counts for nothing.
        foreach (DB::table('bank_matches')->pluck('id') as $id) {
            app(BankMatches::class)->takeOff((int) $id, 'Wrong');
        }

        $this->assertSame([], app(BankCheck::class)->run());
    }

    public function test_a_match_whose_ground_went_from_under_it_is_found(): void
    {
        $this->linesToMatch();
        $this->makeMatch(['ledger_lines' => [], 'start_items' => [$this->line('item')]] + $this->matchForm([BankLine::query()->findOrFail($this->line('bank'))]));
        $sentences = static fn (): array => array_column(app(BankCheck::class)->run(), 'sentence');
        $this->assertSame([], $sentences());

        // The services refuse both while the match stands, so the removals are rows.
        DB::beginTransaction();
        DB::table('bank_import_removals')->insert(['bank_import_id' => 1, 'reason' => 'Wrong', 'removed_at' => '2027-05-10 12:00:00', 'removed_by' => 1]);
        $this->assertSame(['Bank match 1: bank line 1 was taken off with its import.'], $sentences());
        DB::rollBack();

        DB::beginTransaction();
        DB::table('bank_start_removals')->insert(['bank_start_id' => DB::table('bank_starts')->max('id'), 'removed_at' => '2027-05-10 12:00:00', 'removed_by' => 1]);
        $this->assertStringContainsString('Bank match 1: it stands on an account with no bank start, so bank line 1 has nothing to be matched under.', implode("\n", $sentences()));
        $this->writeStart();
        $this->assertSame(["Bank match 1: bank start item {$this->line('item')} is from a bank start that does not stand."], $sentences());
        DB::rollBack();

        // A match made with a document, and taken off with no reason.
        $this->writeMatch([], ['made' => 'recorded', 'document_type' => 'expense', 'document_id' => 1]);
        DB::table('bank_match_removals')->insert(['bank_match_id' => 2, 'removed_at' => '2027-05-10 12:00:00', 'removed_by' => 1]);
        $this->assertSame(['Bank match 2 was made with a document and taken off with no reason.'], $sentences());
    }

    /** An expense of checking, dated the day of the first bank line. */
    public function anExpense(int $amount = 2500): Expense
    {
        return $this->recordExpense($this->expenseForm(['expense_date' => '2027-05-03', 'account_id' => $this->accountId('1010'), 'amount_minor' => $amount, 'method' => 'other']), 'an expense');
    }

    public function moneyOf(Expense $expense): int
    {
        return (int) DB::table('ledger_lines')->where('entry_id', $expense->entry_id)->where('account_id', $expense->account_id)->value('id');
    }

    /** A match of the first bank line and a money line, made with a document. */
    public function writeMadeWith(string $type, int $document, ?int $money = null, string $made = 'recorded'): void
    {
        $this->writeMatch([['bank_line_id' => $this->line('bank')], ['ledger_line_id' => $money ?? $this->line('money')]], ['made' => $made, 'document_type' => $type, 'document_id' => $document]);
    }

    /** @var array<string, int> */
    private array $toMatch = [];

    /** What the matches written wrong are made of: a line settled at the start and one ticked, two bank lines and a money line, each of -25.00. */
    private function linesToMatch(): void
    {
        $settled = $this->moneyLine('2027-04-20', -2500);
        $ticked = $this->moneyLine('2027-04-28', -2500);
        $start = $this->giveStart($this->startForm(['outstanding' => [$ticked->id]]));
        [$bank, $other] = $this->bankLines([['2027-05-03', -2500], ['2027-05-04', -2500]]);
        $this->toMatch = ['settled' => $settled->id, 'ticked' => $ticked->id, 'item' => $start->items->sole()->id, 'bank' => $bank->id, 'other' => $other->id, 'money' => $this->moneyLine('2027-05-03', -2500)->id];
    }

    public function line(string $name): int
    {
        return $this->toMatch[$name];
    }

    /**
     * A match of checking written straight into its tables; each line is for -25.00 unless it says otherwise.
     *
     * @param  list<array<string, int>>  $lines
     * @param  array<string, mixed>  $match
     */
    public function writeMatch(array $lines, array $match = []): void
    {
        $id = DB::table('bank_matches')->insertGetId($match + [
            'account_id' => $this->accountId('1010'), 'made' => 'matched', 'request_key' => bin2hex(random_bytes(16)), 'matched_at' => '2027-05-10 12:00:00', 'matched_by' => 1,
        ]);

        foreach ($lines as $line) {
            DB::table('bank_match_lines')->insert($line + ['bank_match_id' => $id, 'amount_minor' => -2500]);
        }
    }
}
