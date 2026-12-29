<?php

namespace Tests\Feature\Estimates;

use App\Estimates\EstimatesCheck;
use App\Invoicing\DocumentStore;
use App\Ledger\Lock;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\MakesRandomEstimateBooks;
use Tests\TestCase;

/**
 * "Every report of the books is the same before and after an estimate is
 * drafted, issued, answered and replaced", in random books: for each seed, the
 * books of invoicing go on at random with estimates thrown in between (see
 * Tests\Support\MakesRandomEstimateBooks). Every step compares every report and
 * every table; after every step what each estimate reads, has invoiced and has
 * left is what the generator's own account says, and the check of the estimates
 * finds nothing; after every batch, and at the end, every invariant of
 * invoicing and of the ledger holds too. At the end each past day reads as it
 * did, and the reports are those of the same books with no estimate in them.
 *
 * A failure names the seed and the last steps. A longer run than the normal
 * suite's, for a nightly run or by hand:
 *
 *     ANVIL_ESTIMATES_STEPS=600 ANVIL_ESTIMATES_SEEDS=1,2,3,4 php vendor/bin/phpunit --filter EstimateBooksStressTest
 *
 * (ANVIL_ESTIMATES_SEEDS replaces the fixed list; ANVIL_ESTIMATES_STEPS the
 * number of steps for each seed; ANVIL_ESTIMATES_REPORT=1 prints what each did.)
 */
class EstimateBooksStressTest extends TestCase
{
    use MakesRandomEstimateBooks;
    use RunsOnEngines;

    /** The fixed seeds of the normal suite, chosen because together they come to every outcome asked for below. */
    private const SEEDS = [4, 8, 26];

    private const STEPS = 90;

    /** On MySQL and MariaDB each seed takes this many steps instead. */
    private const STEPS_ON_A_SERVER = 40;

    private const BATCH = 45;

    /** What the fixed seeds come to between them, each as the generator names it. */
    private const OUTCOMES = [
        'draft written', 'draft changed', 'draft discarded', 'issued', 'issued, in a closed month', 'issued, replacing one', 'issued again', 'issue refused', 'issue refused, a line is invoiced',
        'accepted', 'declined', 'withdrawn', 'answered again', 'answer refused, replaced', 'answer refused, too early', 'replacing draft', 'replace refused',
        'copied whole', 'copied in part', 'copied with the tick', 'copy form again', 'old form refused', 'copy refused, replaced', 'copy refused, declined or withdrawn', 'copy refused, no line', 'copy refused, no line of it',
        'copied draft changed', 'copied draft discarded', 'copied draft refused', 'copied draft issued', 'copied draft issued, a new customer', 'copied invoice void', 'copied invoice void and copied',
        'void and copy again', 'late void and copy refused, a line taken since', 'late void and copy refused, its lines left', 'late void and copy refused, replaced since',
    ];

    /** @var array<int, list<string>> each fixed seed run in this process => what it came to */
    private static array $came = [];

    /** @return array<string, array{int}> */
    public static function seeds(): array
    {
        $listed = trim((string) getenv('ANVIL_ESTIMATES_SEEDS'));
        $seeds = $listed === '' ? self::SEEDS : array_map('intval', array_filter(array_map('trim', explode(',', $listed)), static fn (string $seed): bool => $seed !== ''));
        $cases = [];

        foreach ($seeds as $seed) {
            $cases["seed {$seed}"] = [$seed];
        }

        return $cases;
    }

    #[DataProvider('seeds')]
    public function test_no_estimate_changes_a_report_and_no_line_is_invoiced_twice_without_the_tick(int $seed): void
    {
        $asked = (int) getenv('ANVIL_ESTIMATES_STEPS');
        $steps = $asked > 0 ? $asked : ($this->onMysqlFamily() ? self::STEPS_ON_A_SERVER : self::STEPS);
        $checked = null;

        try {
            $this->startRandomEstimateBooks($seed);

            for ($step = 1; $step <= $steps; $step++) {
                $did = $this->randomEstimateStep();
                $this->assertTheEstimatesHold("after step {$step}, {$did}");
                $this->assertSame([], app(EstimatesCheck::class)->run(), $this->invoicingContext("after step {$step}"));

                if ($step % self::BATCH === 0 && $step < $steps) {
                    $this->assertTheInvoicingInvariantsHold($this->invoicingContext("after step {$step}"), [], $checked);
                    $checked = app(Lock::class)->closedThrough();
                }
            }

            $this->assertTheInvoicingInvariantsHold($this->invoicingContext('after the last step'));
            $this->assertGreaterThan(0, $this->assertThePastDaysRead());
            $this->assertTheBooksAreTheSameWithoutThem();
        } catch (AssertionFailedError $failure) {
            throw $failure;
        } catch (\Throwable $error) {
            $this->fail($this->invoicingContext($error::class.': '.$error->getMessage()."\n".$error->getTraceAsString()));
        }

        foreach (['anvil:ledger:check', 'anvil:documents:check'] as $command) {
            [$exit, $output] = $this->artisanRun($command);
            $this->assertSame(0, $exit, $this->invoicingContext("{$command}: {$output}"));
        }

        if ((string) getenv('ANVIL_ESTIMATES_REPORT') !== '') {
            ksort($this->genTally);
            fwrite(STDERR, sprintf("\nseed %d: %d steps, to %s; %d estimates, %d answers, %d copies, %d invoices, %d entries\n  %s\n", $seed, $steps, $this->genToday, DB::table('estimates')->count(), DB::table('estimate_answers')->count(), count($this->copies), DB::table('invoices')->count(), DB::table('ledger_entries')->count(), json_encode($this->genTally)));
        }

        // The fixed seeds did what they are for, once all have run. A seed given by hand promises nothing.
        if ($asked === 0 && $steps === self::STEPS && in_array($seed, self::SEEDS, true)) {
            self::$came[$seed] = array_keys($this->genTally);

            if (count(self::$came) === count(self::SEEDS)) {
                $this->assertSame([], array_values(array_diff(array_map(static fn (string $did): string => "estimate: {$did}", self::OUTCOMES), ...array_values(self::$came))), 'the seeds did each of these at least once');
            }
        }
    }

    public function test_the_same_seed_makes_the_same_books_with_estimates(): void
    {
        $steps = $this->onMysqlFamily() ? 12 : 30;
        $make = function () use ($steps): array {
            $this->startRandomEstimateBooks(5150);

            for ($step = 0; $step < $steps; $step++) {
                $this->randomEstimateStep();
            }

            $rows = static fn (string $table, array $columns): array => DB::table($table)->orderBy('id')->get($columns)->map(static fn (object $row): array => (array) $row)->all();

            return [$this->genTally, $rows('ledger_entries', ['number', 'entry_date', 'fingerprint']), $rows('estimates', ['number', 'contact_id', 'estimate_date', 'total_minor']), $rows('estimate_answers', ['estimate_id', 'answer', 'answer_date'])];
        };
        $first = $make();
        $this->migrateFreshOnTheSelectedEngine();

        foreach (DocumentStore::store()->hashes() as $file) {
            DocumentStore::store()->delete($file);
        }

        $this->assertNotSame([], $first[2]);
        $this->assertSame($first, $make(), 'a seed replays exactly, so a failure can be run again');
    }
}
