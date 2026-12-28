<?php

namespace Tests\Feature\Ledger;

use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\ChecksLedgerInvariants;
use Tests\Support\MakesRandomLedgers;
use Tests\TestCase;

/**
 * The generated stress set (the framework plan's order step 12 and its
 * "Done when"): for each seed, random books are made and worked through the
 * services step by step (see Tests\Support\MakesRandomLedgers), each step
 * checking its own outcome, and after every batch of steps every invariant
 * is checked: every entry balances, the ledger sums to zero, lines carry their
 * entry's date, numbers are gapless and used once per sequence, the
 * fingerprint chain verifies, an entry is reversed once and a source event
 * posted once, the ledger check passes, and the reports agree with each other
 * on several dates. At the end, `php artisan anvil:ledger:check` passes.
 *
 * A failure names the seed and the last steps. The default run is short
 * enough for the normal suite; a longer one, for a nightly run or by hand:
 *
 *     ANVIL_STRESS_STEPS=2000 ANVIL_STRESS_SEEDS=1,2,3,4,5,6,7,8 php vendor/bin/phpunit --filter LedgerStressTest
 *
 * (ANVIL_STRESS_SEEDS replaces the fixed list; ANVIL_STRESS_STEPS the number
 * of steps for each seed.)
 */
class LedgerStressTest extends TestCase
{
    use ChecksLedgerInvariants;
    use MakesRandomLedgers;
    use RunsOnEngines;

    /** The fixed seeds of the normal suite. */
    private const SEEDS = [1, 7, 42, 1009, 2026, 31337, 65537, 900001];

    private const STEPS = 160;

    private const BATCH = 40;

    /** @return array<string, array{int}> */
    public static function seeds(): array
    {
        $listed = trim((string) getenv('ANVIL_STRESS_SEEDS'));
        $seeds = $listed === '' ? self::SEEDS : array_map('intval', array_filter(array_map('trim', explode(',', $listed)), static fn (string $seed): bool => $seed !== ''));
        $cases = [];

        foreach ($seeds as $seed) {
            $cases["seed {$seed}"] = [$seed];
        }

        return $cases;
    }

    #[DataProvider('seeds')]
    public function test_random_books_keep_every_invariant_after_every_batch_of_steps(int $seed): void
    {
        $steps = max(1, (int) (getenv('ANVIL_STRESS_STEPS') ?: self::STEPS));

        try {
            $this->startRandomBooks($seed);
            $this->assertTheLedgerInvariantsHold($this->stressReportDates(), $this->stressContext('after the opening entry'));

            for ($step = 1; $step <= $steps; $step++) {
                $this->randomStep();

                if ($step % self::BATCH === 0 || $step === $steps) {
                    $this->assertTheLedgerInvariantsHold($this->stressReportDates(), $this->stressContext("after step {$step}"));
                }
            }
        } catch (AssertionFailedError $failure) {
            throw $failure;
        } catch (\Throwable $error) {
            $this->fail($this->stressContext($error::class.': '.$error->getMessage()."\n".$error->getTraceAsString()));
        }

        [$exit, $output] = $this->artisanRun('anvil:ledger:check');
        $this->assertSame(0, $exit, $this->stressContext($output));

        // The run did what a stress run is for: it posted, refused, reversed and closed.
        foreach (['posted', 'reversed', 'posted pair'] as $outcome) {
            $this->assertGreaterThan(0, $this->stressTally[$outcome] ?? 0, $this->stressContext("the run did \"{$outcome}\" at least once: ".json_encode($this->stressTally)));
        }

        $refused = array_sum(array_filter($this->stressTally, static fn (string $did): bool => str_starts_with($did, 'refused'), ARRAY_FILTER_USE_KEY));
        $this->assertGreaterThan(0, $refused, $this->stressContext('the run tried things that must be refused'));
    }

    public function test_the_same_seed_makes_the_same_books(): void
    {
        $this->startRandomBooks(4242);

        for ($step = 0; $step < 30; $step++) {
            $this->randomStep();
        }

        $first = [$this->stressTally, $this->ledgerRowsForComparison()];

        $this->migrateFreshOnTheSelectedEngine();
        $this->stressTally = [];
        $this->stressLog = [];
        $this->startRandomBooks(4242);

        for ($step = 0; $step < 30; $step++) {
            $this->randomStep();
        }

        $this->assertSame($first, [$this->stressTally, $this->ledgerRowsForComparison()], 'a seed replays exactly, so a failure can be run again');
    }

    /** @return list<array<string, mixed>> the entries as numbered and dated, with their fingerprints */
    private function ledgerRowsForComparison(): array
    {
        return DB::table('ledger_entries')->orderBy('id')->get(['number', 'entry_date', 'memo', 'fingerprint'])->map(static fn (object $row): array => (array) $row)->all();
    }
}
