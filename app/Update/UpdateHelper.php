<?php

namespace App\Update;

/**
 * Starts the update helper of the desktop app's launcher, for "Install now" on
 * the Updates page.
 *
 * The app cannot put a new version in its own place: it is served by the program
 * that has to be stopped and replaced, and on Windows a running program and its
 * libraries cannot even be overwritten. The launcher has a mode for it (Windows
 * "launcher.ps1 -ApplyUpdate", Linux "<runner> --apply-update"): stop the
 * scheduler and the server, make the backup, swap the program folders, start the
 * new version and check it, and put the old one back if it does not work. This
 * class starts that mode, and the mode's "detach" option makes it a process of
 * its own, outside the server's (Windows: started through WMI, so it is not the
 * server's child and inherits none of its handles; Linux: under systemd through
 * systemd-run, as a unit of its own, since stopping a unit the server belongs to
 * would otherwise end the helper with it, and one that leaves the new version
 * running when it ends; setsid otherwise). The launcher's first process ends as
 * soon as the helper is on its way, and this waits only for that.
 *
 * Not final, so tests can stand in for it: nothing here can run in a test.
 */
class UpdateHelper
{
    /** How long the launcher may take to hand over to the detached helper. */
    private const HAND_OVER_SECONDS = 60;

    /**
     * The command that starts the helper for an install folder.
     *
     * @return list<string>
     */
    public function command(string $platform, string $installDir, ?int $port): array
    {
        if ($platform === 'windows') {
            $system = getenv('SystemRoot');
            $powershell = is_string($system) && $system !== ''
                ? $system.'\\System32\\WindowsPowerShell\\v1.0\\powershell.exe'
                : 'powershell.exe';

            $command = [$powershell, '-NoProfile', '-NonInteractive', '-ExecutionPolicy', 'Bypass', '-WindowStyle', 'Hidden',
                '-File', rtrim($installDir, '\\/').'\\launcher.ps1', '-ApplyUpdate', '-Detach'];

            return $port === null ? $command : [...$command, '-Port', (string) $port];
        }

        return [rtrim($installDir, '/').'/'.UpdateFormat::PLATFORM_FILES['linux'][0], '--apply-update', '--detach'];
    }

    /**
     * Start the helper and wait for the launcher to hand over to it.
     *
     * @throws UpdateException the helper could not be started
     */
    public function start(string $platform, string $installDir, ?int $port, string $workingDirectory): void
    {
        $command = $this->command($platform, $installDir, $port);

        if (! is_file($command[$platform === 'windows' ? 8 : 0])) {
            throw new UpdateException('The launcher is not in the program folder, so the update cannot be installed from here. Run the launcher\'s update option instead (see docs/updates.md).');
        }

        $pipes = [];
        $process = @proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $workingDirectory, null, ['bypass_shell' => true]);

        if (! is_resource($process)) {
            throw new UpdateException('The update helper could not be started.');
        }

        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        $output = '';
        $deadline = microtime(true) + self::HAND_OVER_SECONDS;
        $status = proc_get_status($process);

        while ($status['running'] && microtime(true) < $deadline) {
            $output .= (string) stream_get_contents($pipes[1]).(string) stream_get_contents($pipes[2]);
            usleep(100_000);
            $status = proc_get_status($process);
        }

        $output .= (string) stream_get_contents($pipes[1]).(string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        if ($status['running']) {
            proc_terminate($process);
            proc_close($process);

            throw new UpdateException('The update helper did not start in time. Nothing was changed; try again, or use the launcher\'s update option.');
        }

        proc_close($process);

        if ($status['exitcode'] !== 0) {
            $said = trim((string) preg_replace('/\s+/', ' ', mb_substr($output, 0, 400)));

            throw new UpdateException('The update helper could not be started'.($said === '' ? '' : ' ('.$said.')').'. Nothing was changed.');
        }
    }
}
