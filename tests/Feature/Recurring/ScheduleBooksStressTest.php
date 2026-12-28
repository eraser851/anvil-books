<?php

namespace Tests\Feature\Recurring;

use App\Recurring\SchedulesCheck;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\MakesRandomScheduleBooks;
use Tests\TestCase;

/**
 * The random books with schedules: for each seed, schedules of the four kinds
 * are made and their dates answered at random over many days (see
 * Tests\Support\MakesRandomScheduleBooks), with 2027 closed halfway. After
 * every step each date and attempt has one answer at most, what is due is what
 * the generator's own account says, and the check of the schedules finds
 * nothing; after every batch of steps, at the close and at the end, neither do
 * the documents' and the ledger's.
 *
 * A failure names the seed and the last steps. A longer run than the normal
 * suite's, for a nightly run or by hand:
 *
 *     ANVIL_RECURRING_STEPS=600 ANVIL_RECURRING_SEEDS=1,2,3,4 php vendor/bin/phpunit --filter ScheduleBooksStressTest
 *
 * (ANVIL_RECURRING_SEEDS replaces the fixed list; ANVIL_RECURRING_STEPS the
 * number of steps for each seed; ANVIL_RECURRING_REPORT=1 prints what each did.)
 */
class ScheduleBooksStressTest extends TestCase
{
    use MakesRandomScheduleBooks;
    use RunsOnEngines;

    /** The fixed seeds of the normal suite, chosen because each comes to every outcome asked for below. */
    private const SEEDS = [6, 12, 23];

    private const STEPS = 200;

    /** On MySQL and MariaDB each seed takes this many steps instead. */
    private const STEPS_ON_A_SERVER = 60;

    private const BATCH = 25;

    private const OUTCOMES = [
        'made bill', 'made expense', 'made invoice', 'made journal', 'linked', 'skipped', 'bill voided', 'expense voided', 'voided and copied', 'invoice draft discarded', 'journal draft discarded',
        'invoice draft finished', 'journal draft finished', 'entry reversed', 'changed what it says', 'changed its rule', 'changed its first date', 'changed its end', 'change refused', 'retired', 'refused answered', 'refused old window',
    ];

    /** @return array<string, array{int}> */
    public static function seeds(): array
    {
        $listed = trim((string) getenv('ANVIL_RECURRING_SEEDS'));
        $seeds = $listed === '' ? self::SEEDS : array_map('intval', array_filter(array_map('trim', explode(',', $listed)), static fn (string $seed): bool => $seed !== ''));
        $cases = [];

        foreach ($seeds as $seed) {
            $cases["seed {$seed}"] = [$seed];
        }

        return $cases;
    }

    #[DataProvider('seeds')]
    public function test_every_date_of_random_schedules_is_answered_at_most_once_and_none_is_lost(int $seed): void
    {
        $asked = (int) getenv('ANVIL_RECURRING_STEPS');
        $steps = $asked > 0 ? $asked : ($this->onMysqlFamily() ? self::STEPS_ON_A_SERVER : self::STEPS);

        try {
            $this->startRandomScheduleBooks($seed);

            for ($step = 1; $step <= $steps; $step++) {
                $this->assertHolds("after step {$step}, {$this->randomScheduleStep()}", $step % self::BATCH === 0 || $step === $steps);

                if ($step === intdiv($steps, 2)) {
                    $this->closeTheYearOfTheSchedules();
                    $this->assertHolds('after the year close', true);
                }
            }
        } catch (AssertionFailedError $failure) {
            throw $failure;
        } catch (\Throwable $error) {
            $this->fail($this->scheduleContext($error::class.': '.$error->getMessage()."\n".$error->getTraceAsString()));
        }

        if ((string) getenv('ANVIL_RECURRING_REPORT') !== '') {
            ksort($this->scheduleTally);
            fwrite(STDERR, sprintf("\nseed %d: %d steps, to %s; %d schedules, %d answers\n  %s\n  not come to: %s\n", $seed, $steps, $this->scheduleToday, DB::table('schedules')->count(), DB::table('schedule_occurrences')->count(), json_encode($this->scheduleTally), implode(', ', $this->missing())));
        }

        // The fixed seeds did what they are for. A short run need not have come to everything, and a seed given by hand promises nothing.
        if ($asked === 0 && $steps === self::STEPS && in_array($seed, self::SEEDS, true)) {
            $this->assertSame([], $this->missing(), $this->scheduleContext('the run did each of these at least once'));
        }
    }

    /** @return list<string> */
    private function missing(): array
    {
        return array_values(array_filter([...self::OUTCOMES, 'again'], fn (string $outcome): bool => array_filter(array_keys($this->scheduleTally), static fn (string $did): bool => str_contains($did, $outcome)) === []));
    }

    private function assertHolds(string $when, bool $everything): void
    {
        $this->assertTheSchedulesHold($when);
        $this->assertSame([], app(SchedulesCheck::class)->run(), $this->scheduleContext($when));

        if ($everything) {
            $this->assertTheBooksCheck($this->scheduleContext($when));
        }
    }

    public function test_the_same_seed_makes_the_same_books_with_schedules(): void
    {
        $steps = $this->onMysqlFamily() ? 15 : 50;
        $make = function () use ($steps): array {
            $this->startRandomScheduleBooks(5150);

            for ($step = 0; $step < $steps; $step++) {
                $this->randomScheduleStep();
            }

            $rows = static fn (string $table, array $columns): array => DB::table($table)->orderBy('id')->get($columns)->map(static fn (object $row): array => (array) $row)->all();

            return [$this->scheduleTally, $rows('ledger_entries', ['number', 'entry_date', 'fingerprint']), $rows('schedules', ['name', 'kind', 'first_date', 'every', 'unit', 'version'])];
        };
        $first = $make();
        $this->migrateFreshOnTheSelectedEngine();

        $this->assertSame($first, $make(), 'a seed replays exactly, so a failure can be run again');
    }
}
