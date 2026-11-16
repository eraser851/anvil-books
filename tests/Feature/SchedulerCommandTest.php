<?php

namespace Tests\Feature;

use Anvil\Platform\Console\ScheduleRunProcess;
use Anvil\Platform\Scheduler\SchedulerFiles;
use Anvil\Platform\Scheduler\SchedulerLock;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * "php artisan anvil:scheduler", the command the desktop app starts beside its
 * server. The loop itself is tested with a fast clock (tests/Unit/Scheduler); these
 * tests start the real command as its own process, as a launcher does, and look at
 * what it does to the data folder: it starts, writes itself down, stops when asked,
 * ends with the server it belongs to, and never runs twice.
 */
class SchedulerCommandTest extends TestCase
{
    /** @var list<Process> */
    private array $started = [];

    protected function tearDown(): void
    {
        foreach ($this->started as $process) {
            if ($process->isRunning()) {
                $process->stop(2);
            }
        }

        parent::tearDown();
    }

    private function files(): SchedulerFiles
    {
        return new SchedulerFiles($this->dataDirectory());
    }

    /** Start the command as its own process, with this test's data folder. @param  list<string>  $options */
    private function start(array $options = []): Process
    {
        $process = new Process([PHP_BINARY, 'artisan', 'anvil:scheduler', '--tick=0.2', ...$options], base_path(), [
            'ANVIL_DATA_DIR' => $this->dataDirectory(),
            'APP_ENV' => 'testing',
            'DB_CONNECTION' => 'sqlite',
            'DB_DATABASE' => ':memory:',
        ]);
        $process->setTimeout(60);
        $process->start();
        $this->started[] = $process;

        return $process;
    }

    /** Wait until the check is true, up to a time limit. @param  callable(): bool  $check */
    private function waitFor(callable $check, float $seconds = 20.0): bool
    {
        $deadline = microtime(true) + $seconds;

        while (microtime(true) < $deadline) {
            if ($check()) {
                return true;
            }

            usleep(100_000);
        }

        return $check();
    }

    private function logText(): string
    {
        $path = $this->files()->path(SchedulerFiles::LOG);

        return is_file($path) ? (string) file_get_contents($path) : '';
    }

    public function test_it_starts_writes_itself_down_and_stops_when_the_stop_file_appears(): void
    {
        $process = $this->start();

        $this->assertTrue($this->waitFor(fn (): bool => $this->files()->readStatus() !== null), 'it wrote scheduler.json: '.$process->getOutput().$process->getErrorOutput());

        $status = $this->files()->readStatus();
        $this->assertGreaterThan(0, $status['pid']);
        $this->assertNull($status['port']);
        $this->assertNull($status['last_run_at']);
        $this->assertTrue($process->isRunning());

        $this->files()->requestStop();

        $this->assertTrue($this->waitFor(fn (): bool => ! $process->isRunning(), 15), 'it stopped');
        $this->assertSame(0, $process->getExitCode(), $process->getOutput().$process->getErrorOutput());
        $this->assertNull($this->files()->readStatus(), 'scheduler.json is gone');
        $this->assertFalse($this->files()->stopRequested(), 'the request is taken away');

        $log = $this->logText();
        $this->assertStringContainsString('The scheduler started (process ', $log);
        $this->assertStringContainsString('The scheduler stopped: it was asked to stop.', $log);
    }

    public function test_a_second_one_for_the_same_data_folder_says_so_and_ends_and_the_first_goes_on(): void
    {
        $first = $this->start();
        $this->assertTrue($this->waitFor(fn (): bool => $this->files()->readStatus() !== null));
        $pid = $this->files()->readStatus()['pid'];

        $second = $this->start();
        $this->assertTrue($this->waitFor(fn (): bool => ! $second->isRunning(), 15), 'the second one ended');
        $this->assertSame(0, $second->getExitCode(), 'it is not an error: there is one already');

        $this->assertTrue($first->isRunning(), 'the first one goes on');
        $this->assertSame($pid, $this->files()->readStatus()['pid'], 'and is still the one written down');
        $this->assertStringContainsString('Another scheduler is already running', $this->logText());

        $this->files()->requestStop();
        $this->assertTrue($this->waitFor(fn (): bool => ! $first->isRunning(), 15));
    }

    public function test_it_ends_by_itself_when_the_server_it_watches_goes_away(): void
    {
        // The "server" is a process of its own that listens on a free port, so ending it really closes the port
        // (a socket held in this process would be inherited by the scheduler that is started from it).
        $server = new Process([PHP_BINARY, '-r', "\$s = stream_socket_server('tcp://127.0.0.1:0'); \$n = stream_socket_get_name(\$s, false); echo substr(\$n, strrpos(\$n, ':') + 1), PHP_EOL; sleep(120);"]);
        $server->start();
        $this->started[] = $server;

        $this->assertTrue($this->waitFor(fn (): bool => trim($server->getOutput()) !== '', 20), 'the stand-in server is listening');
        $port = (int) trim($server->getOutput());
        $this->assertGreaterThan(0, $port);

        $process = $this->start(['--port='.$port, '--look=1']);

        $this->assertTrue($this->waitFor(fn (): bool => $this->files()->readStatus() !== null));
        $this->assertSame($port, $this->files()->readStatus()['port']);

        // It goes on while the server is there.
        sleep(3);
        $this->assertTrue($process->isRunning(), 'it stays while the server answers');

        $server->stop(0);

        $this->assertTrue($this->waitFor(fn (): bool => ! $process->isRunning(), 30), 'it ended after the server went away');
        $this->assertSame(0, $process->getExitCode());
        $this->assertStringContainsString('The scheduler stopped: the server is gone.', $this->logText());
        $this->assertNull($this->files()->readStatus());
    }

    public function test_it_ends_when_the_server_never_comes_up(): void
    {
        $process = $this->start(['--port=1', '--wait=2', '--look=1']);

        $this->assertTrue($this->waitFor(fn (): bool => ! $process->isRunning(), 20));
        $this->assertSame(0, $process->getExitCode());
        $this->assertStringContainsString('did not come up within 2 seconds', $this->logText());
    }

    public function test_a_port_that_is_not_a_port_is_an_error(): void
    {
        foreach (['0', '65536', 'abc', '80x', '-5'] as $port) {
            $this->artisan('anvil:scheduler', ['--port' => $port])
                ->expectsOutputToContain('--port must be a port number from 1 to 65535.')
                ->assertExitCode(1);
        }

        $this->assertNull($this->files()->readStatus(), 'nothing was started');
    }

    public function test_the_command_does_not_start_while_the_lock_is_held_by_this_process(): void
    {
        $lock = new SchedulerLock($this->files()->path(SchedulerFiles::LOCK));
        $this->assertTrue($lock->acquire());

        $this->artisan('anvil:scheduler')->assertExitCode(0);

        $this->assertStringContainsString('Another scheduler is already running', $this->logText());
        $this->assertNull($this->files()->readStatus());
        $lock->release();
    }

    // The process that runs the schedule ----------------------------------------------------------------

    /**
     * "schedule:run --whisper" as ScheduleRunProcess runs it, with the child's clock pinned (see
     * tests/Fixtures/artisan-at.php). With the default backup time (02:30) the hourly catch-up check is due
     * at minute 0 of every hour, so on the real clock this test failed whenever it ran then. At twenty
     * past, nothing in the schedule is due, whatever the time of day the suite runs.
     */
    private const NOTHING_DUE_AT = '2026-11-16 14:20:00';

    private function scheduleRunAt(string $at): string
    {
        return implode(' ', array_map('escapeshellarg', [
            PHP_BINARY, base_path('tests/Fixtures/artisan-at.php'), $at, $this->dataDirectory(),
        ])).' schedule:run --whisper';
    }

    public function test_the_schedule_is_run_as_its_own_process_and_its_exit_code_and_output_come_back(): void
    {
        [$exit, $output] = (new ScheduleRunProcess($this->scheduleRunAt(self::NOTHING_DUE_AT)))(fn (): bool => false);

        $this->assertSame(0, $exit, $output);
        $this->assertSame('', trim($output), 'nothing is due, and --whisper says nothing about it');
    }

    public function test_a_run_that_prints_and_fails_gives_back_both(): void
    {
        // (Single quotes inside the PHP code: on Windows escapeshellarg() turns a double quote into a space.)
        $command = escapeshellarg(PHP_BINARY).' -r '.escapeshellarg("echo 'printed'; fwrite(STDERR, 'complained'); exit(3);");

        [$exit, $output] = (new ScheduleRunProcess($command))(fn (): bool => false);

        $this->assertSame(3, $exit);
        $this->assertStringContainsString('printed', $output);
        $this->assertStringContainsString('complained', $output);
    }

    public function test_a_run_in_progress_gets_its_grace_time_after_a_stop_and_is_then_ended(): void
    {
        $command = escapeshellarg(PHP_BINARY).' -r '.escapeshellarg('sleep(60);');
        $stopAsked = false;
        $started = microtime(true);

        [$exit] = (new ScheduleRunProcess($command, graceSeconds: 1, pollSeconds: 0.05))(function () use (&$stopAsked): bool {
            $stopAsked = true;

            return true;
        });

        $took = microtime(true) - $started;
        $this->assertTrue($stopAsked);
        $this->assertNotSame(0, $exit);
        $this->assertGreaterThanOrEqual(1.0, $took, 'it was given the grace time');
        $this->assertLessThan(20.0, $took, 'and then it was ended');
    }

    public function test_a_run_that_finishes_inside_the_grace_time_is_left_to_finish(): void
    {
        $command = escapeshellarg(PHP_BINARY).' -r '.escapeshellarg("usleep(400000); echo 'finished';");

        [$exit, $output] = (new ScheduleRunProcess($command, graceSeconds: 10, pollSeconds: 0.05))(fn (): bool => true);

        $this->assertSame(0, $exit);
        $this->assertSame('finished', $output);
    }
}
