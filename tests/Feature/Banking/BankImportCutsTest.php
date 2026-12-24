<?php

namespace Tests\Feature\Banking;

use Anvil\Platform\Statements\ReadLimits;
use Anvil\Platform\Statements\StatementFile;
use Anvil\Platform\Statements\StatementLine;
use Anvil\Platform\Statements\StatementReader;
use App\Banking\BankLineReading;
use App\Banking\BankStartReading;
use App\Banking\ImportTicks;
use App\Banking\IncomingLine;
use App\Models\BankImport;
use App\Models\BankLine;
use Illuminate\Support\Facades\DB;
use Random\Engine\Mt19937;
use Random\Randomizer;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\ImportsBankFiles;
use Tests\TestCase;

/**
 * The bank import plan's "Done when" for section D: a month cut in two at any
 * line, the parts overlapping or not, comes in whole and once, and either part
 * again adds nothing. Tried on every cut of the fixture's August and on 3,000
 * generated statements. A cut that parts two lines of one day and amount, with
 * neither file holding both, is left out: alike, they can't be told apart (as
 * the plan says); with other words, the second is shown as a look-alike.
 *
 * The rows go in by the same reading and ordinals as an import's; the whole
 * service is tried on its own tests' files. And a file of 20,000 lines comes
 * in within a minute.
 */
class BankImportCutsTest extends TestCase
{
    use ImportsBankFiles;
    use RunsOnEngines;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startExpenseBooks();
        $this->giveStart($this->startForm());
    }

    public function test_every_two_cuts_of_the_fixtures_august_add_the_month_once(): void
    {
        $file = (new StatementReader)->read((string) file_get_contents(base_path('tests/Support/LarkspurBank/files/checking-aug.qfx')), new ReadLimits(5242880, 20000), 'USD');
        $this->assertInstanceOf(StatementFile::class, $file);
        $this->assertCount(12, $file->statements[0]->lines);

        // As a CSV would give them: without the bank's ids, so the two parking lines are alike.
        $month = array_map(static fn ($line): IncomingLine => IncomingLine::typed($line->number, $line->date, $line->amountMinor, $line->description, $line->checkNumber), $file->statements[0]->lines);
        $tried = 0;
        $alike = 0;

        for ($to = 0; $to <= 12; $to++) {
            for ($from = 0; $from <= $to; $from++) {
                $exact = $this->bringInCuts($month, $to, $from);

                if ($from > 0 && $from < 12 && $from === $to && $month[$from - 1]->identity === $month[$from]->identity) {
                    $this->assertFalse($exact, 'the one place where lines alike are cut apart with no overlap');
                    $alike++;

                    continue;
                }

                $this->assertTrue($exact, "the first {$to} lines, then the lines from {$from}");
                $tried++;
            }
        }

        $this->assertSame([90, 1], [$tried, $alike]);
    }

    public function test_three_thousand_generated_statements(): void
    {
        $sharing = 0;
        $random = new Randomizer(new Mt19937(20270831));
        $words = ['DEPOSIT', 'NORTHGATE PARKING', 'FERNHILL FEE', 'KEYLINE PARTS SUPPLY', 'CHECK'];

        for ($round = 0; $round < 3000; $round++) {
            $month = [];
            $withIds = $random->getInt(0, 1) === 1;
            $day = 1;

            for ($number = 1, $count = $random->getInt(1, 14); $number <= $count; $number++) {
                $day = min(31, $day + $random->getInt(0, 3));
                // Few amounts and few words, so that many lines of a day share an amount and not their words (R26).
                [$amount, $which] = [$random->getInt(1, 2), $random->getInt(0, 4)];
                $month[] = IncomingLine::ofFile(new StatementLine(
                    $number, $number + 1, sprintf('2027-05-%02d', $day), -100 * $amount, $words[$which],
                    bankId: $withIds ? "ID-{$round}-{$number}" : null,
                ), false);
            }

            $to = $random->getInt(0, $count);
            $from = $random->getInt(0, $to);

            // Lines of one day and amount may not be cut apart: the second part then starts further back, as a bank's own whole days do.
            while (! self::cutIsClean($month, $from, $to)) {
                $from--;
            }

            // How often R26 is what decides: two lines of one day and amount, not alike, one here before the other.
            $first = array_slice($month, 0, $to);
            $sharing += array_filter(array_slice($month, $to), static fn (IncomingLine $line): bool => array_filter($first, static fn (IncomingLine $here): bool => $here->dayAndAmount() === $line->dayAndAmount() && $here->identity !== $line->identity) !== []) === [] ? 0 : 1;
            $this->assertTrue($this->bringInCuts($month, $to, $from), "statement {$round}, the first {$to}, then from {$from}");
        }

        $this->assertGreaterThan(200, $sharing);
    }

    public function test_a_file_of_twenty_thousand_lines_comes_in_within_a_minute(): void
    {
        $lines = [];

        for ($i = 0; $i < 20000; $i++) {
            $lines[] = [sprintf('2027-05-%02d', 1 + intdiv($i, 2100)), -100 - $i % 700, 'SHOP '.($i % 900)];
        }

        $file = $this->csvFile($lines);
        $started = hrtime(true);
        $import = $this->importFile('1010', $file, 'large')->import;
        $seconds = (hrtime(true) - $started) / 1e9;
        fwrite(STDERR, sprintf("\n20,000 bank lines came in within %.1f seconds on %s (the limit is 60)\n", $seconds, $this->engine()));
        $this->assertSame([20000, 20000], [$import?->new_count, BankLine::query()->count()]);
        $this->assertLessThan(60, $seconds);

        $this->assertNull($this->importFile('1010', $file, 'large again')->import);
        [$exit, $output] = $this->artisanRun('anvil:ledger:check');
        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('with 20,000 bank lines', $output);
        $this->assertSame(1, BankImport::query()->count());
    }

    /**
     * Bring in the month's first $to lines, then those from $from on, then each part again, and put it all back.
     *
     * @param  list<IncomingLine>  $month
     * @return bool whether the account then has the month's lines, each as many times as the month
     */
    private function bringInCuts(array $month, int $to, int $from): bool
    {
        DB::beginTransaction();
        $first = array_slice($month, 0, $to);
        $second = array_slice($month, $from);
        $this->bringIn($first);
        $this->bringIn($second);
        $had = BankLine::query()->count();
        $this->bringIn($first);
        $this->bringIn($second);
        $this->assertSame($had, BankLine::query()->count(), 'the same part twice adds nothing');

        $here = BankLine::query()->pluck('identity')->sort()->values()->all();
        $whole = collect($month)->pluck('identity')->sort()->values()->all();
        DB::rollBack();

        return $here === $whole;
    }

    /** @param list<IncomingLine> $lines */
    private function bringIn(array $lines): void
    {
        $reading = app(BankLineReading::class);
        $start = app(BankStartReading::class)->standing($this->accountId('1010'));
        [$in, $counts] = (new ImportTicks)->apply($reading->sort($start, $lines));
        $this->assertSame(count($lines), $counts->lines());

        if ($in === []) {
            return;
        }

        $next = $reading->nextOrdinals($start->account_id, array_map(static fn ($line): string => $line->line->identity, $in));
        $import = BankImport::query()->create([
            'account_id' => $start->account_id, 'format' => 'csv', 'first_date' => '2027-05-01', 'last_date' => '2027-08-31', ...$counts->columns(),
            'request_key' => bin2hex(random_bytes(16)), 'imported_at' => now(), 'imported_by' => 1,
        ]);
        BankLine::query()->insert(array_map(static function ($sorted) use ($import, &$next): array {
            $line = $sorted->line;

            return [
                'bank_import_id' => $import->id, 'account_id' => $import->account_id, 'line_date' => $line->date, 'amount_minor' => $line->amountMinor, 'description' => $line->description,
                'memo' => null, 'check_number' => $line->checkNumber, 'fitid' => $line->fitid, 'identity' => $line->identity, 'ordinal' => $next[$line->identity]++, 'flag' => $sorted->flag,
            ];
        }, $in));
    }

    /**
     * Whether no line in the first part alone shares its day and amount with one in the second alone. Alike, the counting
     * can't tell them apart; with other words, the second looks like the first, which its own file does not have. A second
     * part that starts with a whole day is always clean.
     *
     * @param  list<IncomingLine>  $month
     */
    private static function cutIsClean(array $month, int $from, int $to): bool
    {
        $of = static fn (IncomingLine $line): string => $line->dayAndAmount();
        $before = array_map($of, array_slice($month, 0, $from));
        $after = array_map($of, array_slice($month, $to));

        return array_intersect($before, $after) === [];
    }
}
