<?php

namespace Tests\Unit\Scheduler;

use Anvil\Platform\Scheduler\LoopbackProbe;
use Anvil\Platform\Scheduler\SchedulerFiles;
use Anvil\Platform\Scheduler\SchedulerLock;
use Anvil\Platform\Scheduler\SchedulerLog;
use Tests\TestCase;

/**
 * The small parts the desktop scheduler is made of: its files in the data
 * folder, the lock, the log and the look at the server's port.
 */
class SchedulerFilesTest extends TestCase
{
    private function files(): SchedulerFiles
    {
        return new SchedulerFiles($this->dataDirectory());
    }

    /** A file's text with Windows line endings made plain, so one test reads the same on every system. */
    private function read(string $path): string
    {
        return str_replace("\r\n", "\n", (string) file_get_contents($path));
    }

    // The files ---------------------------------------------------------------------------------------

    public function test_the_files_are_in_the_data_folder_by_default_and_in_the_given_folder_otherwise(): void
    {
        $default = new SchedulerFiles;
        $given = new SchedulerFiles('/some/folder/');

        $this->assertSame($this->dataDirectory().DIRECTORY_SEPARATOR.'scheduler.json', $default->path(SchedulerFiles::STATUS));
        $this->assertSame($this->dataDirectory().DIRECTORY_SEPARATOR.'logs'.DIRECTORY_SEPARATOR.'scheduler.log', $default->path(SchedulerFiles::LOG));
        $this->assertSame('/some/folder'.DIRECTORY_SEPARATOR.'scheduler.stop', $given->path(SchedulerFiles::STOP));
        $this->assertSame('scheduler.lock', SchedulerFiles::LOCK);
    }

    public function test_a_stop_is_asked_for_by_a_file_and_taken_away_again(): void
    {
        $files = $this->files();

        $this->assertFalse($files->stopRequested());

        $files->requestStop();
        $this->assertTrue($files->stopRequested());
        $this->assertFileExists($this->dataDirectory().DIRECTORY_SEPARATOR.'scheduler.stop');

        $files->clearStop();
        $this->assertFalse($files->stopRequested());

        $files->clearStop();   // nothing to take away: no harm
        $this->assertFalse($files->stopRequested());
    }

    public function test_the_status_is_written_and_read_back(): void
    {
        $files = $this->files();
        $status = ['pid' => 321, 'port' => 48080, 'started_at' => '2026-10-22T08:00:00Z', 'last_run_at' => '2026-10-22T08:01:00Z', 'last_exit' => 0];

        $this->assertNull($files->readStatus());
        $this->assertTrue($files->writeStatus($status));
        $this->assertSame($status, $files->readStatus());

        $this->assertTrue($files->writeStatus(['pid' => 321, 'port' => null, 'started_at' => '2026-10-22T08:00:00Z', 'last_run_at' => null, 'last_exit' => null]));
        $this->assertNull($files->readStatus()['port']);

        $files->forgetStatus();
        $this->assertNull($files->readStatus());
        $files->forgetStatus();
    }

    public function test_a_damaged_or_foreign_status_file_reads_as_nothing(): void
    {
        $files = $this->files();
        $path = $files->path(SchedulerFiles::STATUS);

        foreach (['{ damaged', '[]', '"text"', '{"pid":"12","started_at":"x"}', '{"pid":12}', str_repeat('x', 10000)] as $contents) {
            file_put_contents($path, $contents);
            $this->assertNull($files->readStatus(), $contents);
        }

        file_put_contents($path, '{"pid":5,"started_at":"2026-10-22T08:00:00Z","port":"high","last_run_at":7,"last_exit":"ok","extra":1}');
        $this->assertSame(['pid' => 5, 'port' => null, 'started_at' => '2026-10-22T08:00:00Z', 'last_run_at' => null, 'last_exit' => null], $files->readStatus());
    }

    public function test_the_status_holds_no_secret_and_leaves_no_temporary_file(): void
    {
        $files = $this->files();
        $files->writeStatus(['pid' => 1, 'port' => 48080, 'started_at' => '2026-10-22T08:00:00Z', 'last_run_at' => null, 'last_exit' => null]);

        $this->assertSame(['last_exit', 'last_run_at', 'pid', 'port', 'started_at'], (function () use ($files): array {
            $keys = array_keys(json_decode((string) file_get_contents($files->path(SchedulerFiles::STATUS)), true));
            sort($keys);

            return $keys;
        })());
        $this->assertSame([], glob($this->dataDirectory().DIRECTORY_SEPARATOR.'.*.tmp') ?: []);
    }

    // The lock --------------------------------------------------------------------------------------------

    public function test_only_one_holder_at_a_time_and_the_lock_is_free_again_once_it_is_let_go(): void
    {
        $path = $this->dataDirectory().DIRECTORY_SEPARATOR.'scheduler.lock';
        $first = new SchedulerLock($path);
        $second = new SchedulerLock($path);

        $this->assertTrue($first->acquire());
        $this->assertTrue($first->held());
        $this->assertTrue($first->acquire(), 'asking again while it holds it is no harm');
        $this->assertFalse($second->acquire(), 'a second holder is refused, without waiting');
        $this->assertFalse($second->held());

        $first->release();
        $this->assertFalse($first->held());
        $this->assertTrue($second->acquire());
        $second->release();
        $second->release();   // letting go of a lock that is not held: no harm
    }

    public function test_the_lock_makes_its_folder_and_a_lock_that_cannot_be_made_is_refused(): void
    {
        $nested = new SchedulerLock($this->dataDirectory().DIRECTORY_SEPARATOR.'new'.DIRECTORY_SEPARATOR.'folder'.DIRECTORY_SEPARATOR.'scheduler.lock');
        $this->assertTrue($nested->acquire());
        $nested->release();

        // A folder where the lock file should be cannot be locked.
        $blocked = $this->dataDirectory().DIRECTORY_SEPARATOR.'blocked';
        mkdir($blocked);
        $this->assertFalse((new SchedulerLock($blocked))->acquire());
    }

    public function test_the_lock_file_is_private_where_the_platform_has_modes(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('Windows has no file modes.');
        }

        $path = $this->dataDirectory().DIRECTORY_SEPARATOR.'scheduler.lock';
        $lock = new SchedulerLock($path);
        $lock->acquire();

        $this->assertSame('0600', substr(sprintf('%o', fileperms($path)), -4));
        $lock->release();
    }

    // The log ----------------------------------------------------------------------------------------------

    public function test_a_line_has_the_time_and_the_sentence_and_the_folder_is_made(): void
    {
        $path = $this->dataDirectory().DIRECTORY_SEPARATOR.'logs'.DIRECTORY_SEPARATOR.'scheduler.log';
        $log = new SchedulerLog($path);

        $log->write('It started.', 1792058420);
        $log->write('It stopped.', 1792058480);

        $this->assertSame("2026-10-15T10:00:20Z  It started.\n2026-10-15T10:01:20Z  It stopped.\n", $this->read($path));
        $this->assertSame($path, $log->path());
    }

    public function test_a_message_is_one_clean_line_of_a_sensible_length(): void
    {
        $path = $this->dataDirectory().DIRECTORY_SEPARATOR.'scheduler.log';
        $log = new SchedulerLog($path);

        $log->write("two\nlines\r\nand a \x07 bell and a\ttab", 1792058420);
        $log->write(str_repeat('x', 2000), 1792058420);

        $lines = explode("\n", rtrim($this->read($path)));
        $this->assertCount(2, $lines);
        $this->assertSame("2026-10-15T10:00:20Z  two lines and a ? bell and a\ttab", $lines[0]);
        $this->assertLessThanOrEqual(22 + 500, strlen($lines[1]), 'the time and at most 500 characters');
        $this->assertStringEndsWith('...', $lines[1]);
    }

    public function test_the_file_is_moved_aside_when_it_passes_its_limit_and_only_one_old_file_is_kept(): void
    {
        $path = $this->dataDirectory().DIRECTORY_SEPARATOR.'scheduler.log';
        $log = new SchedulerLog($path, 300);

        for ($line = 1; $line <= 40; $line++) {
            $log->write('line number '.$line, 1792058420);
        }

        $this->assertFileExists($path.'.1');
        $this->assertFileDoesNotExist($path.'.2');
        $this->assertLessThan(500, filesize($path));
        $this->assertLessThan(500, filesize($path.'.1'));
        $this->assertStringContainsString('line number 40', (string) file_get_contents($path));
    }

    public function test_the_output_of_a_run_is_written_line_by_line_and_a_long_one_is_cut(): void
    {
        $path = $this->dataDirectory().DIRECTORY_SEPARATOR.'scheduler.log';
        $log = new SchedulerLog($path);

        $log->writeOutput("first\n\n  second  \n", 1792058420);
        // Each line is set in by four spaces, and keeps its own indentation; the space at its end is dropped.
        $this->assertSame("2026-10-15T10:00:20Z      first\n2026-10-15T10:00:20Z        second\n", $this->read($path));

        unlink($path);
        $log->writeOutput(implode("\n", array_map(static fn (int $n): string => 'line '.$n, range(1, 30))), 1792058420);

        $text = $this->read($path);
        $this->assertStringContainsString('(the first 10 lines of the output are left out)', $text);
        $this->assertStringNotContainsString('line 10'."\n", $text);
        $this->assertStringContainsString('line 30', $text);
        $this->assertSame(21, substr_count($text, "\n"));
    }

    public function test_a_log_that_cannot_be_written_never_stops_the_scheduler(): void
    {
        $blocked = $this->dataDirectory().DIRECTORY_SEPARATOR.'blocked';
        mkdir($blocked);

        (new SchedulerLog($blocked))->write('nowhere to go');

        $this->assertDirectoryExists($blocked);
    }

    // The look at the server ----------------------------------------------------------------------------

    public function test_the_probe_sees_a_listening_port_and_a_closed_one(): void
    {
        $server = stream_socket_server('tcp://127.0.0.1:0', $code, $message);
        $this->assertNotFalse($server, (string) $message);
        $port = (int) substr((string) strrchr((string) stream_socket_get_name($server, false), ':'), 1);

        $this->assertTrue(LoopbackProbe::isListening($port));

        fclose($server);
        $this->assertFalse(LoopbackProbe::isListening($port, 0.5));
    }

    public function test_the_probe_refuses_numbers_that_are_not_ports(): void
    {
        $this->assertFalse(LoopbackProbe::isListening(0));
        $this->assertFalse(LoopbackProbe::isListening(-1));
        $this->assertFalse(LoopbackProbe::isListening(65536));
    }
}
