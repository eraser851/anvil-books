<?php

namespace Tests\Feature\Bills;

use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\MakesRandomBillBooks;
use Tests\TestCase;

/**
 * The random books with vendor bills: for each seed, random invoices, expenses
 * and a bank, and bills beside them, are made and worked through the services
 * step by step (see Tests\Support\MakesRandomBillBooks). After every step the
 * bills are held to Tests\Support\ChecksBillBooks and the bank to
 * ChecksBankBooks, the ledger check among them, and anvil:documents:check finds
 * nothing; after every batch of steps, and at the end, so are the invariants of
 * the expenses books and of the invoices below them.
 *
 * A failure names the seed and the last steps. The default run is short enough
 * for the normal suite, and shorter on MySQL and MariaDB, where a step takes
 * many times as long; a longer one, for a nightly run or by hand:
 *
 *     ANVIL_BILLS_STEPS=400 ANVIL_BILLS_SEEDS=1,2,3,4 php vendor/bin/phpunit --filter BillBooksStressTest
 *
 * (ANVIL_BILLS_SEEDS replaces the fixed list; ANVIL_BILLS_STEPS the number of
 * steps for each seed; ANVIL_BILLS_REPORT=1 prints what each seed made.)
 */
class BillBooksStressTest extends TestCase
{
    use MakesRandomBillBooks;
    use RunsOnEngines;

    /** The fixed seeds of the normal suite, chosen because each comes to every outcome asked for below. */
    private const SEEDS = [11, 23];

    private const STEPS = 120;

    /** On MySQL and MariaDB each seed takes this many steps instead. */
    private const STEPS_ON_A_SERVER = 40;

    private const BATCH = 30;

    /** @return array<string, array{int}> */
    public static function seeds(): array
    {
        $listed = trim((string) getenv('ANVIL_BILLS_SEEDS'));
        $seeds = $listed === '' ? self::SEEDS : array_map('intval', array_filter(array_map('trim', explode(',', $listed)), static fn (string $seed): bool => $seed !== ''));
        $cases = [];

        foreach ($seeds as $seed) {
            $cases["seed {$seed}"] = [$seed];
        }

        return $cases;
    }

    #[DataProvider('seeds')]
    public function test_random_books_with_bills_keep_every_invariant_after_every_step(int $seed): void
    {
        $asked = (int) getenv('ANVIL_BILLS_STEPS');
        $steps = $asked > 0 ? $asked : ($this->onMysqlFamily() ? self::STEPS_ON_A_SERVER : self::STEPS);
        $batch = max(self::BATCH, intdiv($steps, 20));

        try {
            $this->startRandomBillBooks($seed);
            $this->assertEverythingHolds('after the setup');

            for ($step = 1; $step <= $steps; $step++) {
                $did = $this->randomBillStep();
                $this->assertEverythingHolds("after step {$step}, {$did}");

                if ($step % $batch === 0 || $step === $steps) {
                    $context = $this->invoicingContext("after step {$step}");
                    $this->assertTheExpensesInvariantsHold($context);
                    $books = $this->invoicingBooks();
                    // The voids of the other documents are the other checks' to judge.
                    $books['voids'] = array_diff_key($books['voids'], ['expense' => 1, 'transfer' => 1, 'deposit' => 1] + self::BILL_KINDS);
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

        if ((string) getenv('ANVIL_BILLS_REPORT') !== '') {
            $rows = array_map(static fn (string $table): string => DB::table($table)->count()." {$table}", ['vendor_bills', 'bill_payments', 'vendor_credits', 'vendor_credit_refunds', 'bill_applications', 'bank_lines', 'bank_matches', 'expenses', 'invoices', 'lock_changes', 'ledger_entries']);
            ksort($this->genTally);
            ksort($this->billRefusals);
            fwrite(STDERR, sprintf("\nseed %d: %d steps; %s\n  %s\n  refused of bills: %s\n", $seed, $steps, implode(', ', $rows), json_encode($this->genTally), json_encode($this->billRefusals)));
        }

        // The fixed seeds did what they are for. A short run need not have come to everything, and a seed given by hand promises nothing.
        $wanted = ! in_array($seed, self::SEEDS, true) ? [] : ['bills: bill', 'bills: payment', 'bills: credit', 'bills: refused', ...($steps < self::STEPS ? [] : ['bills: run', 'bills: use', 'bills: taken off', 'bills: refund', 'bills: voided', 'bills: voided and copied', 'closed'])];

        foreach ($wanted as $outcome) {
            $this->assertNotSame([], array_filter(array_keys($this->genTally), static fn (string $did): bool => str_starts_with($did, $outcome)), $this->invoicingContext("the run did \"{$outcome}\" at least once: ".json_encode($this->genTally)));
        }
    }

    private function assertEverythingHolds(string $when): void
    {
        $context = $this->invoicingContext($when);
        $this->assertTheBillsInvariantsHold($context);
        $this->assertTheBankInvariantsHold($context);
        [$exit, $output] = $this->artisanRun('anvil:documents:check');
        $this->assertSame(0, $exit, "anvil:documents:check: {$output} {$context}");
    }

    public function test_the_same_seed_makes_the_same_books_with_bills(): void
    {
        $steps = $this->onMysqlFamily() ? 15 : 40;
        $make = function () use ($steps): array {
            $this->startRandomBillBooks(5150);

            for ($step = 0; $step < $steps; $step++) {
                $this->randomBillStep();
            }

            $rows = static fn (string $table, array $columns): array => DB::table($table)->orderBy('id')->get($columns)->map(static fn (object $row): array => (array) $row)->all();

            return [
                $this->genTally,
                $rows('ledger_entries', ['number', 'entry_date', 'source_type', 'source_id', 'fingerprint']),
                $rows('bill_applications', ['vendor_bill_id', 'from_type', 'from_id', 'amount_minor', 'applied_date']),
                $rows('bank_match_lines', ['bank_match_id', 'bank_line_id', 'ledger_line_id', 'start_item_id']),
            ];
        };
        $first = $make();
        $this->migrateFreshOnTheSelectedEngine();

        $this->assertSame($first, $make(), 'a seed replays exactly, so a failure can be run again');
    }
}
