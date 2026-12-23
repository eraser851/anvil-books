<?php

namespace Tests\Feature\Banking;

use App\Banking\BankCheck;
use App\Banking\BankStarts;
use App\Ledger\LedgerFault;
use Closure;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\GivesBankStarts;
use Tests\TestCase;

/**
 * The bank starts' part of anvil:ledger:check (BankCheck): starts the service
 * gave pass, and keep passing as the books go on; a start written wrong
 * straight into its tables is found and each fault named. The wrong rows are
 * added, never changed: these tables are insert-only in the tests too.
 */
class BankCheckTest extends TestCase
{
    use GivesBankStarts;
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
}
