<?php

namespace Tests\Feature;

use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\Process;
use Tests\TestCase;

/**
 * artisan.php, the artisan command line the Linux desktop runner uses. Each
 * test runs it as a separate PHP process, as the runner does.
 */
class DesktopArtisanEntryTest extends TestCase
{
    /** @param  list<string>  $command */
    private function runPhp(array $command): ProcessResult
    {
        return Process::path(base_path())->timeout(60)->run($command);
    }

    public function test_it_runs_a_command_like_artisan(): void
    {
        $result = $this->runPhp([PHP_BINARY, 'artisan.php', 'list', '--raw']);

        $this->assertSame(0, $result->exitCode(), $result->errorOutput());
        $this->assertStringContainsString('anvil:setup-code', $result->output());
    }

    public function test_it_reads_a_command_line_shifted_by_the_program_name(): void
    {
        // What FrankenPHP 1.13.0 on PHP 8.5 passes: its own name first, then the script.
        $code = '$_SERVER["argv"] = ["frankenphp", "artisan.php", "list", "--raw"]; $_SERVER["argc"] = 4; require "artisan.php";';

        $result = $this->runPhp([PHP_BINARY, '-r', $code]);

        $this->assertSame(0, $result->exitCode(), $result->errorOutput());
        $this->assertStringContainsString('anvil:setup-code', $result->output());
    }

    public function test_an_unknown_command_still_fails(): void
    {
        $result = $this->runPhp([PHP_BINARY, 'artisan.php', 'no-such-command']);

        $this->assertNotSame(0, $result->exitCode());
    }
}
