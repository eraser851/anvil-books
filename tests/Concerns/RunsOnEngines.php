<?php

namespace Tests\Concerns;

use Illuminate\Support\Facades\Artisan;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * For tests that need a migrated database on whichever engine ANVIL_TEST_DB
 * selected (sqlite, mysql or mariadb; see tests/bootstrap.php).
 *
 * Before each test it runs "migrate:fresh". On SQLite that is a new in-memory
 * database every time. On MySQL and MariaDB it DROPS EVERY TABLE in the
 * database named by DB_DATABASE, so it refuses to run unless the database name
 * contains "test" or ANVIL_TEST_DB_ALLOW_WIPE=1 says that this database may be
 * wiped (scripts/ci-local sets it for its own CI database).
 *
 * When the selected engine has no connection values, tests/TestCase.php skips
 * the test with a message that names what to set, before anything here runs.
 *
 * The helpers requireEngine() and requireMysqlFamily() skip a test that makes
 * sense on one kind of engine only, for example a guard pack test.
 */
trait RunsOnEngines
{
    /** Laravel calls this before each test, because of the trait's name. */
    protected function setUpRunsOnEngines(): void
    {
        $this->refuseToWipeARealDatabase();
        $this->migrateFreshOnTheSelectedEngine();
    }

    /** The engine the tests run on: sqlite, mysql or mariadb. */
    protected function engine(): string
    {
        return (string) ($_ENV['ANVIL_TEST_DB_ENGINE'] ?? 'sqlite');
    }

    /** Whether the engine is MySQL or MariaDB. */
    protected function onMysqlFamily(): bool
    {
        return in_array($this->engine(), ['mysql', 'mariadb'], true);
    }

    /** Skip the test unless it runs on one of the named engines. */
    protected function requireEngine(string ...$engines): void
    {
        if (! in_array($this->engine(), $engines, true)) {
            $this->markTestSkipped(sprintf(
                'This test needs %s; the engine is %s. Set ANVIL_TEST_DB to run it.',
                implode(' or ', $engines),
                $this->engine()
            ));
        }
    }

    /** Skip the test on SQLite: it needs MySQL or MariaDB (ANVIL_TEST_DB=mysql or mariadb). */
    protected function requireMysqlFamily(): void
    {
        if (! $this->onMysqlFamily()) {
            $this->markTestSkipped(
                'This test needs MySQL or MariaDB. Set ANVIL_TEST_DB=mysql or mariadb, with DB_HOST, DB_DATABASE and DB_USERNAME, to run it.'
            );
        }
    }

    /**
     * Run an Artisan command and return its exit code and everything it printed.
     * (Artisan::output() can be read only once and is replaced by any command
     * that the first one runs inside itself, so tests use this instead.)
     *
     * @param  array<string, mixed>  $options
     * @return array{int, string}
     */
    protected function artisanRun(string $command, array $options = []): array
    {
        $output = new BufferedOutput;
        $exit = Artisan::call($command, $options, $output);

        return [$exit, $output->fetch()];
    }

    /** Drop every table and run all migrations again. */
    protected function migrateFreshOnTheSelectedEngine(): void
    {
        [$exit, $output] = $this->artisanRun('migrate:fresh', ['--force' => true]);

        if ($exit !== 0) {
            $this->fail("migrate:fresh failed on {$this->engine()}:\n{$output}");
        }
    }

    private function refuseToWipeARealDatabase(): void
    {
        if (! $this->onMysqlFamily()) {
            return;
        }

        $database = (string) config('database.connections.'.config('database.default').'.database');

        if (str_contains(strtolower($database), 'test') || getenv('ANVIL_TEST_DB_ALLOW_WIPE') === '1') {
            return;
        }

        $this->fail(
            "These tests drop every table in the {$this->engine()} database \"{$database}\". "
            .'Use a database whose name contains "test", or set ANVIL_TEST_DB_ALLOW_WIPE=1 to say that this one may be wiped.'
        );
    }
}
