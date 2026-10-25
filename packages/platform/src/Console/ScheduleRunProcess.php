<?php

namespace Anvil\Platform\Console;

use Closure;
use Illuminate\Console\Application;
use Symfony\Component\Process\Process;

/**
 * One run of "schedule:run" as its own process, for the desktop scheduler (see
 * Anvil\Platform\Console\Commands\SchedulerCommand): what Laravel's own "schedule:work" does
 * every minute, so a PHP process that lives for days never holds old code or
 * memory.
 *
 * The process is polled and not waited for, so a stop that is asked for during a
 * long run (a backup) is seen: the run is given a short time to finish, and is then
 * ended. A backup that is ended is safe, because nothing is put under a real name
 * until it is complete and the next backup sweeps up what it left.
 *
 * The command is "schedule:run --whisper" with the PHP and artisan this process
 * was started with (php_binary() and artisan_binary(), which the launchers point at
 * the right program), run in the app's folder with this process's environment.
 */
final class ScheduleRunProcess
{
    /**
     * @param  string|null  $command  the shell command to run instead (the tests give one)
     * @param  int  $graceSeconds  how long a run in progress is given once a stop was asked for
     * @param  float  $pollSeconds  how often the process is looked at
     */
    public function __construct(
        private readonly ?string $command = null,
        private readonly int $graceSeconds = 20,
        private readonly float $pollSeconds = 0.25,
    ) {}

    /**
     * @param  Closure(): bool  $stopRequested
     * @return array{0: int, 1: string} the exit code and everything the run printed
     */
    public function __invoke(Closure $stopRequested): array
    {
        $process = Process::fromShellCommandline($this->command ?? Application::formatCommandString('schedule:run').' --whisper', base_path());
        $process->setTimeout(null);
        $process->start();

        $stopSeenAt = null;

        while ($process->isRunning()) {
            usleep((int) round($this->pollSeconds * 1_000_000));

            if ($stopRequested()) {
                $stopSeenAt ??= microtime(true);

                if (microtime(true) - $stopSeenAt >= $this->graceSeconds) {
                    $process->stop(5);

                    break;
                }
            }
        }

        return [$process->getExitCode() ?? 1, $process->getOutput().$process->getErrorOutput()];
    }
}
