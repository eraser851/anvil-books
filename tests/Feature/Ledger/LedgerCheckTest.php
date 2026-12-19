<?php

namespace Tests\Feature\Ledger;

use App\History\Action;
use App\Ledger\LedgerCheck;
use App\Ledger\LedgerCheckRecord;
use App\Models\HistoryEntry;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\WritesTheLarkspurLedger;
use Tests\TestCase;

/**
 * php artisan anvil:ledger:check on the fixture's ledger: it passes on the
 * ledger as written, and each way of corrupting a copy (a raw statement, as a
 * database tool would; the app itself never changes these rows) is found and
 * named. Tests only: scripts/check-ledger-writes.php does not read tests, and
 * each raw change is marked for it all the same.
 */
class LedgerCheckTest extends TestCase
{
    use RunsOnEngines;
    use WritesTheLarkspurLedger;

    public function test_the_fixtures_ledger_passes(): void
    {
        $this->writeTheLarkspurLedger();

        [$exit, $output] = $this->artisanRun('anvil:ledger:check');
        $output = str_replace("\r\n", "\n", $output);

        $this->assertSame(0, $exit, $output);
        $this->assertSame("PASS: 112 entries and 467 lines checked; every entry balances, the ledger sums to zero, numbers have no gap, the fingerprint chain verifies, nothing was posted into closed books, and every reversal mirrors its original.\n", $output);
    }

    public function test_the_check_from_the_screens_keeps_its_last_result(): void
    {
        $record = app(LedgerCheckRecord::class);
        $this->assertNull($record->last(), 'never run here');

        $this->writeTheLarkspurLedger();
        $passed = $record->run();
        $this->assertSame([true, 112, 467, []], [$passed['passed'], $passed['entries'], $passed['lines'], $passed['faults']]);
        $this->assertTrue($passed['debits']->equals($passed['credits']));
        $this->assertTrue($passed['debits']->isPositive());
        $this->assertSame(1, HistoryEntry::query()->where('action', Action::LEDGER_CHECKED)->count());
        $this->assertNull($record->lastFailed());

        // ledger-write-ok: a test corrupts a copy of the ledger
        DB::table('ledger_entries')->where('id', 5)->update(['memo' => 'Something else']);
        $this->assertTrue($record->last()['passed'], 'the kept result stays until the check runs again');

        $failed = $record->run();
        $this->assertFalse($failed['passed']);
        $last = $record->lastFailed();
        $this->assertNotNull($last);
        $this->assertSame(LedgerCheck::CHAIN_BROKEN, $last['faults'][0]['code']);
        $this->assertStringContainsString('J-0004 does not match its fingerprint', $last['faults'][0]['sentence']);
        $this->assertTrue($last['debits']->equals($passed['debits']));
    }

    public function test_an_empty_ledger_passes(): void
    {
        [$exit, $output] = $this->artisanRun('anvil:ledger:check');

        $this->assertSame(0, $exit, $output);
        $this->assertStringStartsWith('PASS: 0 entries and 0 lines checked', $output);
    }

    /** @return array<string, array{\Closure(): void, list<string>, string}> */
    public static function corruptions(): array
    {
        return [
            'a line\'s amount changed' => [static function (): void {
                // ledger-write-ok: a test corrupts a copy of the ledger
                DB::table('ledger_lines')->where('entry_id', 5)->where('line_no', 2)->update(['amount_minor' => -49400]);
            }, [LedgerCheck::ENTRY_UNBALANCED, LedgerCheck::LEDGER_UNBALANCED, LedgerCheck::CHAIN_BROKEN], 'J-0004 does not add up to zero: it is out by +$1.00.'],
            'a line\'s date changed' => [static function (): void {
                // ledger-write-ok: a test corrupts a copy of the ledger
                DB::table('ledger_lines')->where('entry_id', 5)->where('line_no', 1)->update(['entry_date' => '2026-01-10']);
            }, [LedgerCheck::LINE_DATE], 'J-0004 line 1 is dated 2026-01-10, but its entry is dated 2026-01-09.'],
            'a memo changed' => [static function (): void {
                // ledger-write-ok: a test corrupts a copy of the ledger
                DB::table('ledger_entries')->where('id', 5)->update(['memo' => 'Something else']);
            }, [LedgerCheck::CHAIN_BROKEN], 'J-0004 does not match its fingerprint'],
            'an entry taken away' => [static function (): void {
                // ledger-write-ok: a test corrupts a copy of the ledger
                DB::table('journal_drafts')->where('posted_entry_id', 111)->update(['posted_entry_id' => null]);
                // ledger-write-ok: a test corrupts a copy of the ledger
                DB::table('ledger_lines')->where('entry_id', 111)->delete();
                // ledger-write-ok: a test corrupts a copy of the ledger
                DB::table('ledger_entries')->where('id', 111)->delete();
            }, [LedgerCheck::NUMBER_GAP, LedgerCheck::CHAIN_BROKEN], 'The journal sequence has a gap: number 110 was given and no entry carries it.'],
            'a number changed' => [static function (): void {
                // ledger-write-ok: a test corrupts a copy of the ledger
                DB::table('ledger_entries')->where('id', 5)->update(['number' => 'J-0999']);
            }, [LedgerCheck::NUMBER_GAP, LedgerCheck::CHAIN_BROKEN], 'The journal sequence has a gap: number 4 was given and no entry carries it.'],
            'an entry dated in closed books, posted after the close' => [static function (): void {
                // ledger-write-ok: a test corrupts a copy of the ledger
                DB::table('ledger_entries')->where('id', 18)->update(['posted_at' => '2026-05-01 09:00:00']);
            }, [LedgerCheck::POSTED_INTO_CLOSED_BOOKS, LedgerCheck::CHAIN_BROKEN], 'J-0017 is dated 2026-01-31 but was posted at 2026-05-01 09:00:00 UTC, while the books were closed through 2026-03-31.'],
            'a reversal that does not mirror its original' => [static function (): void {
                // The reversal of J-0022 (entry 30) still balances, but its lines are swapped between accounts.
                $lines = DB::table('ledger_lines')->where('entry_id', 30)->orderBy('line_no')->get();
                // ledger-write-ok: a test corrupts a copy of the ledger
                DB::table('ledger_lines')->where('id', $lines[0]->id)->update(['account_id' => $lines[1]->account_id, 'amount_minor' => $lines[1]->amount_minor]);
                // ledger-write-ok: a test corrupts a copy of the ledger
                DB::table('ledger_lines')->where('id', $lines[1]->id)->update(['account_id' => $lines[0]->account_id, 'amount_minor' => $lines[0]->amount_minor]);
            }, [LedgerCheck::REVERSAL_MISMATCH, LedgerCheck::CHAIN_BROKEN], 'J-0029 line 1 does not turn around J-0022 line 1'],
        ];
    }

    /**
     * @param  \Closure(): void  $corrupt
     * @param  list<string>  $codes
     */
    #[DataProvider('corruptions')]
    public function test_a_corrupted_copy_is_found_and_each_fault_named(\Closure $corrupt, array $codes, string $named): void
    {
        $this->writeTheLarkspurLedger();
        $corrupt();

        $faults = app(LedgerCheck::class)->run();
        $found = array_values(array_unique(array_map(static fn ($fault): string => $fault->code, $faults)));
        sort($found);
        sort($codes);
        $this->assertSame($codes, $found);

        [$exit, $output] = $this->artisanRun('anvil:ledger:check');
        $output = str_replace("\r\n", "\n", $output);
        $this->assertSame(1, $exit);
        $this->assertStringContainsString($named, $output);
        $this->assertMatchesRegularExpression('/^FAIL: \d+ faults? in \d+ entries and \d+ lines\.$/m', $output);

        foreach ($codes as $code) {
            $this->assertStringContainsString("FAULT ({$code}): ", $output);
        }
    }
}
