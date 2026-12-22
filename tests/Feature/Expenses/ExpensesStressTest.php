<?php

namespace Tests\Feature\Expenses;

use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\MakesRandomExpenses;
use Tests\TestCase;

/**
 * The generated set of random expenses (the expenses plan's order step 12 and
 * its "Done when"): for each seed, random books are made and worked through
 * the services step by step (see Tests\Support\MakesRandomExpenses), each step
 * checking its own outcome, and after every batch of steps every invariant of
 * Tests\Support\ChecksExpensesInvariants is checked against the generator's
 * own model, the ledger's own invariants included. At the end
 * `php artisan anvil:ledger:check` and `php artisan anvil:documents:check`
 * pass.
 *
 * What one document does is checked at once: its row, its lines, that a
 * refusal or a form sent again writes nothing, and that a void puts every
 * balance back. What needs the whole of the books read is checked by batches,
 * since reading them after every step would make a long run slow.
 *
 * A failure names the seed and the last steps. The default run is short
 * enough for the normal suite; a longer one, for a nightly run or by hand:
 *
 *     ANVIL_EXPENSES_STEPS=1000 ANVIL_EXPENSES_SEEDS=1,2,3,4 php vendor/bin/phpunit --filter ExpensesStressTest
 *
 * (ANVIL_EXPENSES_SEEDS replaces the fixed list; ANVIL_EXPENSES_STEPS the
 * number of steps for each seed; ANVIL_EXPENSES_REPORT=1 prints what each seed
 * made.)
 */
class ExpensesStressTest extends TestCase
{
    use MakesRandomExpenses;
    use RunsOnEngines;

    /** The fixed seeds of the normal suite. */
    private const SEEDS = [7, 23, 512, 2027, 6174, 99991];

    private const STEPS = 120;

    private const BATCH = 20;

    /** @return array<string, array{int}> */
    public static function seeds(): array
    {
        $listed = trim((string) getenv('ANVIL_EXPENSES_SEEDS'));
        $seeds = $listed === '' ? self::SEEDS : array_map('intval', array_filter(array_map('trim', explode(',', $listed)), static fn (string $seed): bool => $seed !== ''));
        $cases = [];

        foreach ($seeds as $seed) {
            $cases["seed {$seed}"] = [$seed];
        }

        return $cases;
    }

    #[DataProvider('seeds')]
    public function test_random_expenses_keep_every_invariant_after_every_batch_of_steps(int $seed): void
    {
        $steps = max(1, (int) (getenv('ANVIL_EXPENSES_STEPS') ?: self::STEPS));
        $batch = max(self::BATCH, intdiv($steps, 40));

        try {
            $this->startRandomExpenses($seed);
            $this->assertTheExpensesInvariantsHold($this->invoicingContext('after the setup'));

            for ($step = 1; $step <= $steps; $step++) {
                $this->randomExpensesStep();

                if ($step % $batch === 0 || $step === $steps) {
                    $this->assertTheExpensesInvariantsHold($this->invoicingContext("after step {$step}"));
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

        // The run did what it is for: each kind of document, voids, receipts, and tries that must be refused.
        $did = fn (string $prefix): int => array_sum(array_filter($this->genTally, static fn (string $outcome): bool => str_starts_with($outcome, $prefix), ARRAY_FILTER_USE_KEY));

        foreach (['expense', 'refund ', 'tax payment', 'transfer', 'voided', 'receipt', 'refused'] as $outcome) {
            $this->assertGreaterThan(0, $did($outcome), $this->invoicingContext("the run did \"{$outcome}\" at least once: ".json_encode($this->genTally)));
        }

        if (getenv('ANVIL_EXPENSES_REPORT') !== false && getenv('ANVIL_EXPENSES_REPORT') !== '') {
            fwrite(STDERR, sprintf(
                "\nseed %d: %d steps; %d expenses, refunds and tax payments, %d transfers, %d of them void, %d receipts, %d invoices, %d entries\n  %s\n  refused: %s\n",
                $seed, $steps, DB::table('expenses')->count(), DB::table('transfers')->count(), count($this->expDocuments) - count($this->standing()),
                DB::table('receipts')->count(), DB::table('invoices')->count(), DB::table('ledger_entries')->count(), json_encode($this->genTally), json_encode($this->expRefusals),
            ));
        }
    }

    public function test_the_same_seed_makes_the_same_books(): void
    {
        $make = function (): array {
            $this->startRandomExpenses(5150);

            for ($step = 0; $step < 40; $step++) {
                $this->randomExpensesStep();
            }

            return [
                $this->genTally,
                DB::table('ledger_entries')->orderBy('id')->get(['number', 'entry_date', 'source_type', 'source_id', 'fingerprint'])->map(static fn (object $row): array => (array) $row)->all(),
                DB::table('expenses')->orderBy('id')->get(['kind', 'expense_date', 'amount_minor', 'request_key'])->map(static fn (object $row): array => (array) $row)->all(),
                DB::table('receipts')->orderBy('id')->pluck('sha256')->all(),
            ];
        };
        $first = $make();
        $this->migrateFreshOnTheSelectedEngine();

        $this->assertSame($first, $make(), 'a seed replays exactly, so a failure can be run again');
    }
}
