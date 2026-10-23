<?php

namespace Tests\Unit\Scheduler;

use Anvil\Platform\Scheduler\SchedulerFiles;
use Anvil\Platform\Scheduler\SchedulerLock;
use Anvil\Platform\Scheduler\SchedulerLog;
use Anvil\Platform\Scheduler\SchedulerLoop;
use Closure;
use RuntimeException;
use Tests\TestCase;

/**
 * The desktop scheduler's loop, run against a clock that runs as fast as the test
 * does: what it runs and when, how it stops, that two never run at once, and how
 * it watches the server it belongs to.
 *
 * The clock starts at 10:00:20 UTC on a fixed day. "sleep" moves it forward, and
 * a script of things that happen at a given time (a stop request, a server that
 * goes away) is carried out by the same sleep, so the loop sees them as it would
 * in real life.
 */
class SchedulerLoopTest extends TestCase
{
    private const START = 1792058420;   // 2026-10-15 10:00:20 UTC, 20 seconds into a minute

    private float $time = self::START;

    /** @var list<float> the time each run of the schedule started */
    private array $runs = [];

    /** @var array<int, Closure(): void> things done when the clock reaches a time, by the seconds since the start */
    private array $script = [];

    private int $steps = 0;

    private SchedulerFiles $files;

    private SchedulerLog $log;

    protected function setUp(): void
    {
        parent::setUp();

        $this->files = new SchedulerFiles($this->dataDirectory());
        $this->log = new SchedulerLog($this->files->path(SchedulerFiles::LOG));
    }

    /** What happens when the clock reaches this many seconds after the start. */
    private function at(int $seconds, Closure $do): void
    {
        $this->script[$seconds] = $do;
    }

    /** Move the clock forward, and do what the script says for the times it passes. */
    private function advance(float $seconds): void
    {
        if (++$this->steps > 20000) {
            $this->fail('the loop did not end');
        }

        $before = $this->time - self::START;
        $this->time += $seconds;
        $after = $this->time - self::START;

        foreach ($this->script as $when => $do) {
            if ($when > $before && $when <= $after) {
                $do();
            }
        }
    }

    private function stopAt(int $seconds): void
    {
        $this->at($seconds, fn () => $this->files->requestStop());
    }

    /**
     * @param  Closure(Closure(): bool): array{0: int, 1: string}|null  $runDue
     * @param  (Closure(): bool)|null  $serverIsUp
     */
    private function loop(?Closure $runDue = null, ?Closure $serverIsUp = null, ?int $port = null, int $wait = 180, int $look = 5, int $downLimit = 3, float $tick = 1.0): SchedulerLoop
    {
        return new SchedulerLoop(
            files: $this->files,
            log: $this->log,
            now: fn (): float => $this->time,
            sleep: fn (float $seconds) => $this->advance($seconds),
            runDue: $runDue ?? function (): array {
                $this->runs[] = $this->time;

                return [0, ''];
            },
            serverIsUp: $serverIsUp,
            port: $port,
            pid: 4242,
            waitForServer: $wait,
            probeEvery: $look,
            downLimit: $downLimit,
            tick: $tick,
        );
    }

    private function logText(): string
    {
        $path = $this->files->path(SchedulerFiles::LOG);

        return is_file($path) ? (string) file_get_contents($path) : '';
    }

    /** Seconds past the minute at which each run started. @return list<int> */
    private function runSeconds(): array
    {
        return array_map(static fn (float $time): int => (int) $time % 60, $this->runs);
    }

    // When it runs --------------------------------------------------------------------------------

    public function test_it_runs_the_schedule_on_the_minute_and_not_in_the_minute_it_started_in(): void
    {
        $this->stopAt(185);   // 10:03:25

        $exit = $this->loop()->run();

        $this->assertSame(0, $exit);
        $this->assertCount(3, $this->runs, 'the minutes 10:01, 10:02 and 10:03');
        $this->assertSame([0, 0, 0], $this->runSeconds());
        $this->assertSame(self::START + 40, (int) $this->runs[0], 'the first run is at 10:01:00, not at 10:00:20');
        $this->assertSame([60.0, 60.0], [$this->runs[1] - $this->runs[0], $this->runs[2] - $this->runs[1]]);
    }

    public function test_a_minute_is_never_run_twice(): void
    {
        $this->stopAt(100);

        // A finer tick looks at the clock many times in each minute.
        $this->loop(tick: 0.25)->run();

        $this->assertCount(1, $this->runs);
    }

    public function test_it_does_not_run_at_all_when_it_is_stopped_in_the_minute_it_started_in(): void
    {
        $this->stopAt(10);

        $this->loop()->run();

        $this->assertSame([], $this->runs);
    }

    public function test_a_run_that_takes_longer_than_a_minute_does_not_make_the_missed_minutes_pile_up(): void
    {
        $this->stopAt(480);

        $this->loop(runDue: function (): array {
            $this->runs[] = $this->time;
            $this->advance(150);   // each run takes two and a half minutes

            return [0, ''];
        })->run();

        // Runs at 10:01:00 (ends 10:03:30), 10:03:30 (ends 10:06:00), 10:06:00 (ends 10:08:30): one each time it is free,
        // never one per minute that went by while it was busy.
        $this->assertSame([self::START + 40, self::START + 40 + 150, self::START + 40 + 300], array_map('intval', $this->runs));
    }

    public function test_a_computer_that_slept_for_an_hour_runs_the_schedule_once_when_it_wakes(): void
    {
        $this->at(70, fn () => $this->time += 3600);
        $this->stopAt(3700);

        $this->loop()->run();

        $this->assertCount(2, $this->runs, 'the minute before it slept, and once after');
    }

    // Never two at once -----------------------------------------------------------------------------------

    public function test_a_second_scheduler_does_not_start_while_one_holds_the_lock(): void
    {
        $other = new SchedulerLock($this->files->path(SchedulerFiles::LOCK));
        $this->assertTrue($other->acquire());

        $this->stopAt(100);
        $exit = $this->loop()->run();

        $this->assertSame(SchedulerLoop::ALREADY_RUNNING, $exit);
        $this->assertSame([], $this->runs);
        $this->assertStringContainsString('Another scheduler is already running', $this->logText());
        $this->assertNull($this->files->readStatus(), 'it did not write itself down as running');

        // The one that holds it is untouched, and a new one can start once it lets go.
        $other->release();
        $this->script = [];
        $this->time = self::START;
        $this->stopAt(100);
        $this->loop()->run();
        $this->assertCount(1, $this->runs);
    }

    public function test_the_lock_is_let_go_when_the_scheduler_stops(): void
    {
        $this->stopAt(5);
        $this->loop()->run();

        $again = new SchedulerLock($this->files->path(SchedulerFiles::LOCK));
        $this->assertTrue($again->acquire(), 'the lock is free again');
        $again->release();
    }

    public function test_the_lock_and_the_status_are_let_go_even_when_the_loop_itself_falls_over(): void
    {
        // Something outside the guarded run goes wrong (here, the clock's sleep).
        $this->at(50, fn () => throw new \LogicException('the loop fell over'));

        try {
            $this->loop()->run();
            $this->fail('the error did not come out');
        } catch (\LogicException) {
            // It comes out, and the loop has still let go of everything.
        }

        $again = new SchedulerLock($this->files->path(SchedulerFiles::LOCK));
        $this->assertTrue($again->acquire());
        $this->assertNull($this->files->readStatus());
        $again->release();
    }

    // Stopping ----------------------------------------------------------------------------------------------------

    public function test_a_stop_request_ends_it_within_a_tick_and_everything_is_cleaned_up(): void
    {
        $this->stopAt(30);

        $exit = $this->loop()->run();

        $this->assertSame(0, $exit);
        $this->assertLessThanOrEqual(self::START + 31, $this->time, 'it saw the request at the next look');
        $this->assertFalse($this->files->stopRequested(), 'the request is taken away');
        $this->assertNull($this->files->readStatus(), 'the status file is gone');
        $this->assertFileDoesNotExist($this->files->path(SchedulerFiles::STATUS));

        $log = $this->logText();
        $this->assertStringContainsString('The scheduler started (process 4242, the server is not watched).', $log);
        $this->assertStringContainsString('The scheduler stopped: it was asked to stop.', $log);
    }

    public function test_a_stop_request_from_before_it_started_belongs_to_a_scheduler_that_is_gone(): void
    {
        $this->files->requestStop();
        $this->stopAt(130);

        $this->loop()->run();

        $this->assertCount(2, $this->runs, 'it ran, and was not stopped by the old request');
    }

    public function test_the_run_in_progress_is_told_when_a_stop_has_been_asked_for(): void
    {
        $seen = [];

        $this->loop(runDue: function (Closure $stopRequested) use (&$seen): array {
            $seen[] = $stopRequested();
            $this->files->requestStop();
            $seen[] = $stopRequested();

            return [0, ''];
        })->run();

        $this->assertSame([false, true], $seen, 'the run is told as soon as a stop is asked for');
    }

    // The server it belongs to ---------------------------------------------------------------------------

    public function test_it_ends_when_the_server_never_comes_up(): void
    {
        $this->loop(serverIsUp: fn (): bool => false, port: 48201, wait: 30)->run();

        $this->assertSame([], $this->runs, 'it ended before its first minute');
        $this->assertLessThan(self::START + 40, $this->time);
        $this->assertStringContainsString('watching the server on port 48201', $this->logText());
        $this->assertStringContainsString('The scheduler stopped: the server did not come up within 30 seconds.', $this->logText());
    }

    public function test_it_waits_for_a_server_that_is_slow_to_start(): void
    {
        $up = fn (): bool => $this->time - self::START >= 25;
        $this->stopAt(130);

        $this->loop(serverIsUp: $up, port: 48201, wait: 60)->run();

        $this->assertCount(2, $this->runs);
        $this->assertStringContainsString('The scheduler stopped: it was asked to stop.', $this->logText());
    }

    public function test_it_ends_after_three_looks_in_a_row_without_an_answer_once_the_server_has_been_up(): void
    {
        $up = fn (): bool => $this->time - self::START < 100;

        $this->loop(serverIsUp: $up, port: 48201)->run();

        $this->assertStringContainsString('The scheduler stopped: the server is gone.', $this->logText());
        $this->assertCount(2, $this->runs, 'the minutes at 10:01:00 and 10:02:00, the second at the look that found the server gone for the first time');
        // Looks are 5 seconds apart: the first one without an answer is at 100 seconds, the third at 110. Not the fourth, at 115.
        $this->assertGreaterThanOrEqual(self::START + 110, $this->time);
        $this->assertLessThanOrEqual(self::START + 111, $this->time);
    }

    public function test_one_look_without_an_answer_does_not_end_it_and_the_count_starts_again(): void
    {
        // No answer at the looks at 50 and 55 s, an answer at 60 s; none at 100 and 105 s, an answer at 110 s: never three in a row.
        $up = function (): bool {
            $seconds = $this->time - self::START;

            return ! (($seconds >= 50 && $seconds < 58) || ($seconds >= 100 && $seconds < 108));
        };
        $this->stopAt(200);

        $this->loop(serverIsUp: $up, port: 48201)->run();

        $this->assertStringContainsString('The scheduler stopped: it was asked to stop.', $this->logText());
    }

    public function test_a_server_check_that_throws_counts_as_no_answer(): void
    {
        $calls = 0;
        $up = function () use (&$calls): bool {
            if (++$calls > 3) {
                throw new RuntimeException('the check fell over');
            }

            return true;
        };

        $this->loop(serverIsUp: $up, port: 48201)->run();

        $this->assertStringContainsString('The scheduler stopped: the server is gone.', $this->logText());
    }

    public function test_without_a_port_the_server_is_not_watched(): void
    {
        $this->stopAt(3000);

        $this->loop()->run();

        $this->assertCount(50, $this->runs, 'every minute for fifty minutes, and it did not end by itself');
        $this->assertStringContainsString('the server is not watched', $this->logText());
    }

    // What it writes down ------------------------------------------------------------------------------------------

    public function test_it_keeps_the_status_file_up_to_date(): void
    {
        $statuses = [];
        $this->at(75, function () use (&$statuses): void {
            $statuses[] = $this->files->readStatus();
        });
        $this->at(30, function () use (&$statuses): void {
            $statuses[] = $this->files->readStatus();
        });
        $this->stopAt(80);

        $this->loop(serverIsUp: fn (): bool => true, port: 48201)->run();

        $this->assertSame(['pid' => 4242, 'port' => 48201, 'started_at' => '2026-10-15T10:00:20Z', 'last_run_at' => null, 'last_exit' => null], $statuses[0]);
        $this->assertSame(['pid' => 4242, 'port' => 48201, 'started_at' => '2026-10-15T10:00:20Z', 'last_run_at' => '2026-10-15T10:01:00Z', 'last_exit' => 0], $statuses[1]);
    }

    public function test_a_quiet_minute_writes_nothing_to_the_log(): void
    {
        $this->stopAt(400);

        $this->loop()->run();

        $this->assertCount(6, $this->runs);
        $this->assertCount(2, array_filter(explode("\n", $this->logText())), 'one line when it started and one when it stopped');
    }

    public function test_what_the_schedule_prints_is_written_down_and_a_failure_says_its_exit_code(): void
    {
        $this->stopAt(130);
        $calls = 0;

        $this->loop(runDue: function () use (&$calls): array {
            $calls++;

            return $calls === 1 ? [0, "  Running [anvil:backup]  12ms DONE\n"] : [3, "Something went wrong\n"];
        })->run();

        $log = $this->logText();
        $this->assertStringContainsString('    Running [anvil:backup]  12ms DONE', $log);
        $this->assertStringContainsString('    Something went wrong', $log);
        $this->assertStringContainsString('The schedule ended with exit code 3.', $log);
    }

    public function test_a_run_that_cannot_be_started_is_written_once_an_hour_and_the_scheduler_goes_on(): void
    {
        $this->stopAt(7500);   // a little over two hours
        $attempts = 0;

        $this->loop(runDue: function () use (&$attempts): array {
            $attempts++;

            throw new RuntimeException('no program to run');
        }, tick: 5.0)->run();

        $log = $this->logText();
        $this->assertGreaterThan(100, $attempts, 'it tried every minute');
        $this->assertSame(3, substr_count($log, 'The schedule could not be run: RuntimeException: no program to run'), 'at the start, and after each hour');
        $this->assertSame(3, substr_count($log, 'The schedule ended with exit code 1.'));
    }

    public function test_a_failure_that_is_over_is_written_again_if_it_comes_back(): void
    {
        $this->stopAt(400);
        $calls = 0;

        $this->loop(runDue: function () use (&$calls): array {
            $calls++;

            return [$calls === 1 || $calls >= 4 ? 1 : 0, ''];
        })->run();

        $this->assertSame(2, substr_count($this->logText(), 'The schedule ended with exit code 1.'));
    }

    // Time ------------------------------------------------------------------------------------------------------------------

    public function test_the_minute_comes_from_the_clock_and_not_from_counting_ticks(): void
    {
        // Ticks of 7 seconds never land exactly on a minute; the run is at the first look in each new minute.
        $this->stopAt(190);

        $this->loop(tick: 7.0)->run();

        $this->assertCount(3, $this->runs);

        foreach ($this->runSeconds() as $second) {
            $this->assertLessThan(7, $second);
        }
    }
}
