<?php

namespace Anvil\Platform\Console\Commands;

use Anvil\Platform\Console\ScheduleRunProcess;
use Anvil\Platform\Scheduler\LoopbackProbe;
use Anvil\Platform\Scheduler\SchedulerFiles;
use Anvil\Platform\Scheduler\SchedulerLog;
use Anvil\Platform\Scheduler\SchedulerLoop;
use Closure;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Runs Laravel's scheduler once a minute, for as long as the app's server runs.
 * It is what the desktop app starts beside its server, because a computer with a
 * desktop app has no cron:
 *
 *   php artisan anvil:scheduler --port=48080
 *
 * The launchers (packages/platform/desktop) start it detached with the server's port, so it
 * ends by itself when the server does. It never runs twice for one data folder
 * (the second one says so and ends), stops when scheduler.stop appears in the
 * data folder, and writes to logs/scheduler.log. With no --port it does not watch
 * a server and runs until it is stopped. It is not for a web host: there, one cron
 * line runs "php artisan schedule:run" every minute (see docs/backup-restore.md).
 *
 * Each minute's run is a separate "schedule:run" process (see ScheduleRunProcess),
 * as Laravel's own "schedule:work" does. The loop is
 * Anvil\Platform\Scheduler\SchedulerLoop; this command only gives it the clock, the
 * server probe and the process to run.
 */
#[Signature('anvil:scheduler {--port= : The loopback port of the app server; the scheduler ends when nothing answers there} {--wait=180 : How many seconds to wait for the server to answer the first time} {--look=5 : Seconds between looks at the server} {--tick=1 : Seconds between looks at the stop file}')]
#[Description('Run the scheduler once a minute beside the desktop app server (the desktop app has no cron)')]
class SchedulerCommand extends Command
{
    public function handle(): int
    {
        $port = $this->port();

        if ($port === false) {
            $this->components->error('--port must be a port number from 1 to 65535.');

            return self::FAILURE;
        }

        $wait = max(1, (int) $this->option('wait'));
        $look = max(1, (int) $this->option('look'));
        $tick = min(10.0, max(0.05, (float) $this->option('tick')));

        if (function_exists('set_time_limit')) {
            @set_time_limit(0);
        }

        $files = new SchedulerFiles;
        $log = new SchedulerLog($files->path(SchedulerFiles::LOG));

        // A PHP warning or fatal error in this process goes to the scheduler's log, where it can be found:
        // a detached process on Windows has no console anyone can read.
        @ini_set('log_errors', '1');
        @ini_set('display_errors', '0');
        @ini_set('error_log', $log->path());

        // The single Linux program's server removes the app's unpacked files when it ends (see below), and the loop
        // takes up to three looks at the server to call it gone. A minute that starts in between has nothing to run
        // with, so it is skipped quietly instead of logged as a failed run (the desktop trial's embedded job, October 24).
        $run = new ScheduleRunProcess;
        $runDue = static fn (Closure $stopRequested): array => self::appFilesPresent() ? $run($stopRequested) : [0, ''];

        $loop = new SchedulerLoop(
            files: $files,
            log: $log,
            now: static fn (): float => microtime(true),
            sleep: static function (float $seconds): void {
                usleep((int) round($seconds * 1_000_000));
            },
            runDue: $runDue,
            serverIsUp: $port === null ? null : static fn (): bool => LoopbackProbe::isListening($port),
            port: $port,
            pid: (int) getmypid(),
            waitForServer: $wait,
            probeEvery: $look,
            tick: $tick,
        );

        $code = $loop->run();

        // The single Linux program (the app embedded in it) unpacks the app into a temporary folder that its server
        // removes when it ends. The scheduler ends because the server did, so by then the app's own files may be gone,
        // and whatever Laravel still loads on the way out (its exception handler included) fails: the desktop trial's
        // embedded job (October 23, 2026) logged two PHP fatal errors after each clean stop. With the files gone, the
        // process ends here: there is nothing left to do, and nothing more is loaded.
        if (! self::appFilesPresent()) {
            exit($code);
        }

        return $code;
    }

    /** Whether the app's own files are still there (the single program's are removed when its server ends). */
    private static function appFilesPresent(): bool
    {
        return is_file(base_path('vendor/autoload.php'));
    }

    /** The port to watch, null for none, false for one that is not a port. */
    private function port(): int|false|null
    {
        $port = $this->option('port');

        if ($port === null || $port === '') {
            return null;
        }

        if (! is_string($port) || preg_match('/^\d{1,5}$/D', $port) !== 1 || (int) $port < 1 || (int) $port > 65535) {
            return false;
        }

        return (int) $port;
    }
}
