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

    public function test_it_tells_laravel_its_own_name_so_the_commands_artisan_starts_are_started_the_same_way(): void
    {
        $code = 'register_shutdown_function(function () { echo "\nBINARY=", defined("ARTISAN_BINARY") ? ARTISAN_BINARY : "unset", "\n"; }); $_SERVER["argv"] = ["artisan.php", "list", "--raw"]; $_SERVER["argc"] = 3; require "artisan.php";';

        $result = $this->runPhp([PHP_BINARY, '-r', $code]);

        $this->assertSame(0, $result->exitCode(), $result->errorOutput());
        $this->assertStringContainsString("BINARY=artisan.php\n", str_replace("\r\n", "\n", $result->output()));
    }

    public function test_the_command_string_laravel_builds_for_a_scheduled_command_runs_artisan_php_with_the_php_it_was_given(): void
    {
        // With PHP_BINARY in the environment (the runner points it at a script that runs the program's php-cli),
        // the "php" in a command Laravel builds is that script.
        $code = 'register_shutdown_function(function () { echo "\nCOMMAND=", Illuminate\Console\Application::formatCommandString("schedule:run"), "\n"; }); $_SERVER["argv"] = ["artisan.php", "list", "--raw"]; $_SERVER["argc"] = 3; require "artisan.php";';

        $result = Process::path(base_path())->env(['PHP_BINARY' => PHP_BINARY])->timeout(60)->run([PHP_BINARY, '-r', $code]);

        $this->assertSame(0, $result->exitCode(), $result->errorOutput());
        $output = str_replace("\r\n", "\n", $result->output());
        $this->assertMatchesRegularExpression('~\nCOMMAND=.*php.* .artisan\.php. schedule:run\n~i', $output);
    }

    public function test_an_unknown_command_still_fails(): void
    {
        $result = $this->runPhp([PHP_BINARY, 'artisan.php', 'no-such-command']);

        $this->assertNotSame(0, $result->exitCode());
    }
}
