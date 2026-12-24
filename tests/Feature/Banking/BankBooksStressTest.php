<?php

namespace Tests\Feature\Banking;

use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\MakesRandomBankBooks;
use Tests\TestCase;

/**
 * The random books with bank files (the bank import plan's order step 14 and
 * its "Done when"): for each seed, random books and a random bank beside them
 * are made and worked through the services step by step (see
 * Tests\Support\MakesRandomBankBooks). After every step the whole of the
 * bank's rows is held to Tests\Support\ChecksBankBooks; after every batch of
 * steps, and at the end, so are the invariants of the expenses books and of
 * the invoices below them.
 *
 * A failure names the seed and the last steps. The default run is short enough
 * for the normal suite, and shorter on MySQL and MariaDB, where a step takes
 * many times as long; a longer one, for a nightly run or by hand:
 *
 *     ANVIL_BANK_STEPS=600 ANVIL_BANK_SEEDS=1,2,3,4 php vendor/bin/phpunit --filter BankBooksStressTest
 *
 * (ANVIL_BANK_SEEDS replaces the fixed list; ANVIL_BANK_STEPS the number of
 * steps for each seed; ANVIL_BANK_REPORT=1 prints what each seed made.)
 */
class BankBooksStressTest extends TestCase
{
    use MakesRandomBankBooks;
    use RunsOnEngines;

    /** The fixed seeds of the normal suite, chosen because each comes to every outcome asked for below; MySQL and MariaDB take the first two. */
    private const SEEDS = [11, 23, 512, 2027];

    private const STEPS = 150;

    /** On MySQL and MariaDB each seed takes this many steps instead. */
    private const STEPS_ON_A_SERVER = 40;

    private const BATCH = 30;

    /** @return array<string, array{int}> */
    public static function seeds(): array
    {
        $listed = trim((string) getenv('ANVIL_BANK_SEEDS'));
        $server = in_array(getenv('ANVIL_TEST_DB'), ['mysql', 'mariadb'], true);
        $seeds = $listed === '' ? array_slice(self::SEEDS, 0, $server ? 2 : null) : array_map('intval', array_filter(array_map('trim', explode(',', $listed)), static fn (string $seed): bool => $seed !== ''));
        $cases = [];

        foreach ($seeds as $seed) {
            $cases["seed {$seed}"] = [$seed];
        }

        return $cases;
    }

    #[DataProvider('seeds')]
    public function test_random_books_with_bank_files_keep_every_invariant_after_every_step(int $seed): void
    {
        $asked = (int) getenv('ANVIL_BANK_STEPS');
        $steps = $asked > 0 ? $asked : ($this->onMysqlFamily() ? self::STEPS_ON_A_SERVER : self::STEPS);
        $batch = max(self::BATCH, intdiv($steps, 20));

        try {
            $this->startRandomBankBooks($seed);
            $this->assertTheBankInvariantsHold($this->invoicingContext('after the setup'));

            for ($step = 1; $step <= $steps; $step++) {
                $did = $this->randomBankStep();
                $this->assertTheBankInvariantsHold($this->invoicingContext("after step {$step}, {$did}"));

                if ($step % $batch === 0 || $step === $steps) {
                    $context = $this->invoicingContext("after step {$step}");
                    $this->assertTheExpensesInvariantsHold($context);
                    $books = $this->invoicingBooks();
                    // The voids of the other documents are the expenses' and the bank's checks' to judge.
                    $books['voids'] = array_diff_key($books['voids'], ['expense' => 1, 'transfer' => 1, 'deposit' => 1]);
                    $this->assertEveryDocumentPostsExactlyWhatItSays($books, $context);
                    $this->assertReceivablesByCustomerAreOpenInvoicesLessCredit($books, $context);
                    $this->assertAppliedAmountsStayInBounds($books, $context);
                }
            }
        } catch (AssertionFailedError $failure) {
            throw $failure;
        } catch (\Throwable $error) {
            $this->fail($this->invoicingContext($error::class.': '.$error->getMessage()."\n".$error->getTraceAsString()));
        }

        foreach (['anvil:ledger:check', 'anvil:documents:check'] as $command) {
            [$exit, $output] = $this->artisanRun($command);
            $this->assertSame(0, $exit, $this->invoicingContext("{$command}: {$output}"));
        }

        if ((string) getenv('ANVIL_BANK_REPORT') !== '') {
            $rows = array_map(static fn (string $table): string => DB::table($table)->count()." {$table}", ['bank_lines', 'bank_imports', 'bank_matches', 'bank_match_removals', 'deposits', 'reconciliations', 'reconciliation_undos', 'ledger_entries']);
            ksort($this->genTally);
            fwrite(STDERR, sprintf("\nseed %d: %d steps; %s\n  %s\n  refused: %s\n", $seed, $steps, implode(', ', $rows), json_encode($this->genTally), json_encode($this->expRefusals)));
        }

        // The fixed seeds did what they are for. A short run need not have come to everything, and a seed given by hand promises nothing.
        $wanted = ! in_array($seed, self::SEEDS, true) ? [] : ['imported', 'matched', 'recorded', 'deposited', 'refused', ...($steps < self::STEPS ? [] : ['statement finished', 'match taken off', 'returned'])];

        foreach ($wanted as $outcome) {
            $this->assertNotSame([], array_filter(array_keys($this->genTally), static fn (string $did): bool => str_starts_with($did, $outcome)), $this->invoicingContext("the run did \"{$outcome}\" at least once: ".json_encode($this->genTally)));
        }
    }

    public function test_the_same_seed_makes_the_same_bank_books(): void
    {
        $steps = $this->onMysqlFamily() ? 15 : 40;
        $make = function () use ($steps): array {
            $this->startRandomBankBooks(5150);

            for ($step = 0; $step < $steps; $step++) {
                $this->randomBankStep();
            }

            $rows = static fn (string $table, array $columns): array => DB::table($table)->orderBy('id')->get($columns)->map(static fn (object $row): array => (array) $row)->all();

            return [
                $this->genTally,
                $rows('ledger_entries', ['number', 'entry_date', 'source_type', 'source_id', 'fingerprint']),
                $rows('bank_lines', ['line_date', 'amount_minor', 'identity', 'ordinal']),
                $rows('bank_match_lines', ['bank_match_id', 'bank_line_id', 'ledger_line_id', 'start_item_id']),
            ];
        };
        $first = $make();
        $this->migrateFreshOnTheSelectedEngine();

        $this->assertSame($first, $make(), 'a seed replays exactly, so a failure can be run again');
    }
}
