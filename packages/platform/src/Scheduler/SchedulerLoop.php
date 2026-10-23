<?php

namespace Anvil\Platform\Scheduler;

use Closure;
use Throwable;

/**
 * The desktop app's own scheduler: what runs Laravel's scheduler (the daily
 * backup, the hourly catch-up check) on a computer that has no cron, beside the
 * app's web server and for as long as that server runs.
 *
 * Once a minute, on the minute, it runs the schedule ("schedule:run") and writes
 * down what that printed, if anything. Beyond that it makes sure of four things:
 *
 *  - Never two at once. It takes a file lock (SchedulerLock) first; if another
 *    scheduler holds it, this one says so and ends, so a launcher can start one
 *    at every start without checking.
 *  - It stops when it is asked to: the file scheduler.stop in the data folder
 *    (the Windows launcher makes it when it stops the app), seen within a second.
 *    A run in progress is given a short time to finish (a backup is not cut off
 *    in the middle for nothing), and is then ended; a backup that is ended is
 *    safe, because nothing is put under a real name until it is complete.
 *  - It stops when the server it belongs to is gone. Given the server's port, it
 *    watches for the server to answer: it waits for it to come up (the runner
 *    starts the scheduler before the server), and ends after the server has not
 *    answered three looks in a row. So a server that is closed or crashes does not
 *    leave a scheduler running behind it, whatever closed it.
 *  - It says what it does, in logs/scheduler.log, and keeps scheduler.json
 *    (process, start, last run) for whoever needs to find it.
 *
 * It does not run the minute it is started in, as "schedule:work" does not, so
 * starting it twice in a minute never runs a task twice. A computer that was
 * asleep for an hour runs the schedule once when it wakes, not sixty times; what
 * the sleep made it miss is the catch-up check's job.
 *
 * Everything that touches the clock, the system or Laravel is given to it as a
 * function, so the whole loop is tested with a clock that runs as fast as the
 * test does (see tests/Unit/SchedulerLoopTest.php).
 */
final class SchedulerLoop
{
    /** The exit code when it ended because it was asked to, or because the server went away. */
    public const STOPPED = 0;

    /** The exit code when another scheduler already holds the lock: not an error, nothing to do. */
    public const ALREADY_RUNNING = 0;

    /** The same problem is written to the log at most once in this many seconds. */
    private const REPEAT_AFTER = 3600;

    /**
     * @param  Closure(): float  $now  seconds since 1970, with fractions
     * @param  Closure(float): void  $sleep  wait this many seconds
     * @param  Closure(Closure(): bool): array{0: int, 1: string}  $runDue  run the schedule once and return its exit code and output; it is given a function that says whether to stop
     * @param  (Closure(): bool)|null  $serverIsUp  whether the server answers; null means the server is not watched
     * @param  int  $waitForServer  seconds to wait for the server to answer for the first time before giving up
     * @param  int  $probeEvery  seconds between looks at the server
     * @param  int  $downLimit  how many looks in a row without an answer mean the server is gone
     * @param  float  $tick  seconds between looks at the stop file and the clock
     * @param  int  $graceSeconds  how long a run in progress is given after a stop was asked for (used by the function that runs it)
     */
    public function __construct(
        private readonly SchedulerFiles $files,
        private readonly SchedulerLog $log,
        private readonly Closure $now,
        private readonly Closure $sleep,
        private readonly Closure $runDue,
        private readonly ?Closure $serverIsUp = null,
        private readonly ?int $port = null,
        private readonly int $pid = 0,
        private readonly int $waitForServer = 180,
        private readonly int $probeEvery = 5,
        private readonly int $downLimit = 3,
        private readonly float $tick = 1.0,
    ) {}

    public function run(): int
    {
        $lock = new SchedulerLock($this->files->path(SchedulerFiles::LOCK));

        if (! $lock->acquire()) {
            $this->log->write('Another scheduler is already running for this data folder, so this one did not start.', (int) ($this->now)());

            return self::ALREADY_RUNNING;
        }

        $reason = 'it was asked to stop';
        $status = ['pid' => $this->pid, 'port' => $this->port, 'started_at' => '', 'last_run_at' => null, 'last_exit' => null];

        try {
            // A stop that was asked for before this scheduler existed was meant for one that is gone.
            $this->files->clearStop();

            $started = ($this->now)();
            $status['started_at'] = self::time($started);
            $this->files->writeStatus($status);
            $this->log->write('The scheduler started (process '.$this->pid.($this->port === null ? ', the server is not watched' : ', watching the server on port '.$this->port).').', (int) $started);

            // The minute it starts in is not run: the next one is.
            $lastMinute = intdiv((int) $started, 60);
            $lastProbe = null;
            $seenUp = false;
            $down = 0;
            $problems = [];

            while (true) {
                $now = ($this->now)();

                if ($this->files->stopRequested()) {
                    $reason = 'it was asked to stop';
                    break;
                }

                if ($this->serverIsUp !== null && ($lastProbe === null || $now - $lastProbe >= $this->probeEvery)) {
                    $lastProbe = $now;
                    $verdict = $this->lookAtTheServer($seenUp, $down, $now - $started);

                    if ($verdict !== null) {
                        $reason = $verdict;
                        break;
                    }
                }

                $minute = intdiv((int) $now, 60);

                if ($minute === $lastMinute) {
                    ($this->sleep)($this->tick);

                    continue;
                }

                $lastMinute = $minute;
                $this->runTheSchedule($status, $problems);
            }
        } finally {
            $this->files->clearStop();
            $this->files->forgetStatus();
            $this->log->write('The scheduler stopped: '.$reason.'.', (int) ($this->now)());
            $lock->release();
        }

        return self::STOPPED;
    }

    /**
     * Look at the server and update the counts. Returns why to stop, or null.
     *
     * @param  bool  $seenUp  set to true once the server has answered
     * @param  int  $down  the looks in a row without an answer, since it was last up
     */
    private function lookAtTheServer(bool &$seenUp, int &$down, float $sinceStart): ?string
    {
        try {
            $up = ($this->serverIsUp)();
        } catch (Throwable) {
            $up = false;
        }

        if ($up) {
            $seenUp = true;
            $down = 0;

            return null;
        }

        if (! $seenUp) {
            return $sinceStart >= $this->waitForServer ? 'the server did not come up within '.$this->waitForServer.' seconds' : null;
        }

        return ++$down >= $this->downLimit ? 'the server is gone' : null;
    }

    /**
     * Run the schedule once and write down what is worth writing: a failure, or anything it printed.
     *
     * @param  array{pid: int, port: int|null, started_at: string, last_run_at: string|null, last_exit: int|null}  $status
     * @param  array<string, float>  $problems  when each problem was last written, so one that repeats every minute is not
     */
    private function runTheSchedule(array &$status, array &$problems): void
    {
        $at = ($this->now)();

        try {
            [$exit, $output] = ($this->runDue)(fn (): bool => $this->files->stopRequested());
        } catch (Throwable $exception) {
            $exit = 1;
            $output = '';
            $this->problem($problems, 'The schedule could not be run: '.$exception::class.': '.$exception->getMessage(), $at);
        }

        $output = trim($output);

        if ($exit !== 0) {
            $this->problem($problems, 'The schedule ended with exit code '.$exit.'.', $at);
        } else {
            $problems = [];
        }

        if ($output !== '') {
            $this->log->writeOutput($output, (int) $at);
        }

        $status['last_run_at'] = self::time($at);
        $status['last_exit'] = $exit;
        $this->files->writeStatus($status);
    }

    /**
     * @param  array<string, float>  $problems
     */
    private function problem(array &$problems, string $message, float $at): void
    {
        if (isset($problems[$message]) && $at - $problems[$message] < self::REPEAT_AFTER) {
            return;
        }

        $problems[$message] = $at;
        $this->log->write($message, (int) $at);
    }

    private static function time(float $at): string
    {
        return gmdate('Y-m-d\TH:i:s\Z', (int) $at);
    }
}
