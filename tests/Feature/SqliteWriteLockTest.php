<?php

namespace Tests\Feature;

use Anvil\Platform\DatabaseConnection;
use Anvil\Platform\Support\WriteLockSqliteConnection;
use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\MariaDbConnection;
use Illuminate\Database\MySqlConnection;
use Illuminate\Support\Facades\DB;
use PDOException;
use Symfony\Component\Process\Process;
use Tests\Support\ForcedWriteLockConnection;
use Tests\TestCase;

/**
 * How a SQLite transaction takes the write lock on PHP 8.3, where Laravel does not
 * apply transaction_mode: Anvil\Platform\Support\WriteLockSqliteConnection updates no
 * row straight after BEGIN. Tests\Support\ForcedWriteLockConnection takes that path on
 * every PHP, so it runs on PHP 8.4 too. (SqliteSafetyTest has the same two writers
 * with the connection as the app hands it out, whichever PHP runs it.)
 */
class SqliteWriteLockTest extends TestCase
{
    private ?Closure $resolver = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->resolver = Connection::getResolver('sqlite');
        touch($this->dataDirectory().DIRECTORY_SEPARATOR.'books.sqlite');
    }

    protected function tearDown(): void
    {
        if ($this->resolver !== null) {
            Connection::resolverFor('sqlite', $this->resolver);
        }

        parent::tearDown();
    }

    /**
     * A connection to the test's database file as setup would make it, on the path for PHP 8.3.
     *
     * @param  array<string, mixed>  $settings
     */
    private function forced(string $name, array $settings = []): ForcedWriteLockConnection
    {
        Connection::resolverFor('sqlite', static fn (...$arguments): ForcedWriteLockConnection => new ForcedWriteLockConnection(...$arguments));
        config(['database.connections.'.$name => [...$this->settings(), ...$settings]]);
        DB::purge($name);
        $this->beforeApplicationDestroyed(static fn () => DB::purge($name));

        $connection = DB::connection($name);
        $this->assertInstanceOf(ForcedWriteLockConnection::class, $connection);

        return $connection;
    }

    /** @return array<string, mixed> */
    private function settings(): array
    {
        return DatabaseConnection::config(['driver' => 'sqlite', 'file' => 'books.sqlite'], (array) config('database.connections.sqlite'));
    }

    private function makeTables(Connection $connection, string $migrations = 'migrations'): void
    {
        $connection->statement("create table {$migrations} (id integer primary key, migration text, batch integer)");
        $connection->statement('create table notes (id integer primary key, number integer, writer integer)');
    }

    private function errorOf(Closure $do): string
    {
        try {
            $do();
        } catch (PDOException $error) {
            return $error->getMessage();
        }

        return 'no error';
    }

    public function test_a_second_writer_is_kept_out_from_the_beginning_and_goes_on_after_the_commit(): void
    {
        $first = $this->forced('first');
        $second = $this->forced('second', ['busy_timeout' => 0]);
        $this->makeTables($first);

        // Nothing read and nothing written yet: beginning is enough.
        $first->beginTransaction();
        $this->assertStringContainsString('database is locked', $this->errorOf(static fn () => $second->beginTransaction()));

        $first->table('notes')->insert(['number' => 1]);
        $first->commit();

        $second->transaction(function () use ($second): void {
            $this->assertSame(1, $second->table('notes')->count());
            $second->table('notes')->insert(['number' => 2]);
        });
        $this->assertSame([1, 2], $first->table('notes')->orderBy('id')->pluck('number')->all());
    }

    public function test_the_second_waits_as_long_as_its_busy_timeout_says(): void
    {
        $first = $this->forced('first');
        $second = $this->forced('second', ['busy_timeout' => 400]);
        $this->makeTables($first);

        $first->beginTransaction();
        $second->getPdo();
        $started = hrtime(true);
        $this->assertStringContainsString('database is locked', $this->errorOf(static fn () => $second->beginTransaction()));

        // At once is what a transaction that had read would get.
        $this->assertGreaterThanOrEqual(300, intdiv(hrtime(true) - $started, 1_000_000));
        $first->rollBack();
    }

    public function test_a_transaction_that_cannot_have_the_lock_leaves_nothing_open(): void
    {
        $first = $this->forced('first');
        $second = $this->forced('second', ['busy_timeout' => 0]);
        $this->makeTables($first);
        $first->beginTransaction();

        $this->assertStringContainsString('database is locked', $this->errorOf(static fn () => $second->beginTransaction()));
        $this->assertSame(0, $second->transactionLevel());
        $this->assertFalse($second->getPdo()->inTransaction());

        $first->commit();

        $second->beginTransaction();
        $this->assertSame(1, $second->transactionLevel());
        $second->table('notes')->insert(['number' => 1]);
        $second->commit();
        $this->assertSame(1, $first->table('notes')->count());
    }

    public function test_a_database_before_its_first_migration_begins_without_the_lock(): void
    {
        $first = $this->forced('first');
        $second = $this->forced('second', ['busy_timeout' => 0]);

        $second->beginTransaction();
        $first->beginTransaction();
        $first->commit();
        $second->statement('create table early (id integer primary key)');
        $second->commit();
        $this->assertSame(1, $second->table('sqlite_master')->where('name', 'early')->count());

        // Once the other connection has made the table, the lock is taken here too.
        $this->makeTables($first);
        $second->beginTransaction();
        $this->assertStringContainsString('database is locked', $this->errorOf(static fn () => $first->getPdo()->exec('pragma busy_timeout = 0; insert into notes (number) values (1)')));
        $second->commit();
    }

    public function test_a_database_that_cannot_be_written_to_is_still_read_in_a_transaction(): void
    {
        $connection = $this->forced('first');
        $this->makeTables($connection);
        $connection->table('notes')->insert(['number' => 1]);

        // As a read-only file answers: every write is refused, the update of no row too.
        $connection->statement('pragma query_only = 1');
        $this->assertStringContainsString('readonly', $this->errorOf(static fn () => $connection->getPdo()->exec('update migrations set id = id where 1 = 0')));

        $seen = $connection->transaction(static fn (): int => $connection->table('notes')->count());

        $this->assertSame(1, $seen);
        $this->assertSame(1, $connection->locksAskedFor);
        $this->assertSame(0, $connection->transactionLevel());
        $this->assertFalse($connection->getPdo()->inTransaction());
    }

    public function test_any_other_error_is_not_taken_for_a_missing_table(): void
    {
        $connection = $this->forced('first');
        $connection->statement('create table migrations (migration text)');

        $this->assertStringContainsString('no such column: id', $this->errorOf(static fn () => $connection->beginTransaction()));
        $this->assertSame(0, $connection->transactionLevel());
        $this->assertFalse($connection->getPdo()->inTransaction());
    }

    public function test_the_migrations_table_is_found_by_its_configured_name_and_prefix(): void
    {
        config(['database.migrations.table' => 'steps']);
        $first = $this->forced('first', ['prefix' => 'av_']);
        $second = $this->forced('second', ['prefix' => 'av_', 'busy_timeout' => 0]);
        $this->makeTables($first, 'av_steps');

        $first->beginTransaction();
        $this->assertStringContainsString('database is locked', $this->errorOf(static fn () => $second->beginTransaction()));
        $first->commit();
    }

    /** This is also the fault itself: without the lock at BEGIN, a full busy timeout does not help the second writer. */
    public function test_a_connection_that_does_not_ask_for_immediate_begins_deferred(): void
    {
        foreach (['DEFERRED', null] as $mode) {
            $first = $this->forced('first', ['transaction_mode' => $mode]);
            $second = $this->forced('second', ['transaction_mode' => $mode]);
            $first->statement('drop table if exists migrations');
            $first->statement('drop table if exists notes');
            $this->makeTables($first);

            $first->beginTransaction();
            $second->beginTransaction();
            $this->assertSame([0, 0], [$first->table('notes')->count(), $second->table('notes')->count()]);

            $first->table('notes')->insert(['number' => 1]);
            $started = hrtime(true);
            $this->assertStringContainsString('database is locked', $this->errorOf(static fn () => $second->table('notes')->insert(['number' => 2])));
            $this->assertLessThan(2_500, intdiv(hrtime(true) - $started, 1_000_000), 'it did not wait its five seconds');

            $second->rollBack();
            $first->commit();
            $this->assertSame([0, 0], [$first->locksAskedFor, $second->locksAskedFor]);
        }
    }

    public function test_a_transaction_inside_another_is_a_savepoint_and_takes_no_second_lock(): void
    {
        $connection = $this->forced('first');
        $this->makeTables($connection);

        $connection->transaction(function () use ($connection): void {
            $connection->table('notes')->insert(['number' => 1]);

            $connection->beginTransaction();
            $this->assertSame(2, $connection->transactionLevel());
            $connection->table('notes')->insert(['number' => 2]);
            $connection->rollBack();

            $connection->transaction(static fn () => $connection->table('notes')->insert(['number' => 3]));
        });

        $this->assertSame(1, $connection->locksAskedFor);
        $this->assertSame(0, $connection->transactionLevel());
        $this->assertSame([1, 3], $connection->table('notes')->orderBy('id')->pluck('number')->all());
    }

    public function test_every_sqlite_connection_is_the_platforms_and_the_other_engines_are_laravels(): void
    {
        config([
            'database.connections.chosen' => $this->settings(),
            'database.connections.by_hand' => ['driver' => 'sqlite', 'database' => ':memory:'],
        ]);

        // On the MySQL and MariaDB legs the default connection is not a SQLite one.
        $names = config('database.default') === 'sqlite' ? [null, 'sqlite', 'chosen', 'by_hand'] : ['sqlite', 'chosen', 'by_hand'];

        foreach ($names as $name) {
            $this->assertSame(WriteLockSqliteConnection::class, DB::connection($name)::class);
        }

        // Straight from the factory: DB::connection() would go looking for a server (see AppServiceProvider).
        $this->assertSame(MySqlConnection::class, app('db.factory')->make(config('database.connections.mysql'), 'mysql')::class);
        $this->assertSame(MariaDbConnection::class, app('db.factory')->make(config('database.connections.mariadb'), 'mariadb')::class);
        $this->assertNull(config('database.connections.mysql.transaction_mode'));
        $this->assertNull(config('database.connections.mariadb.transaction_mode'));

        DB::purge('chosen');
        DB::purge('by_hand');
    }

    /** Two processes (tests/Support/sqlite-writer.php), each reading and then writing, over and over, from the same moment on. */
    public function test_two_processes_that_read_and_then_write_at_the_same_moment_both_succeed(): void
    {
        $rounds = 20;
        $connection = $this->forced('first');
        $this->makeTables($connection);
        $signal = $this->dataDirectory().DIRECTORY_SEPARATOR.'start';
        $writers = [];

        try {
            foreach ([0, 1] as $writer) {
                $writers[$writer] = new Process(
                    [PHP_BINARY, base_path('tests/Support/sqlite-writer.php'), 'books.sqlite', $signal, (string) $rounds],
                    base_path(),
                    ['APP_ENV' => 'testing', 'ANVIL_DATA_DIR' => $this->dataDirectory()],
                );
                $writers[$writer]->setTimeout(120);
                $writers[$writer]->start();
            }

            $deadline = microtime(true) + 60;

            foreach ($writers as $process) {
                while (! str_contains($process->getOutput(), "READY\n")) {
                    if (! $process->isRunning() || microtime(true) > $deadline) {
                        $this->fail("A writer did not start:\n".$process->getOutput().$process->getErrorOutput());
                    }

                    usleep(20_000);
                }
            }

            touch($signal);

            foreach ($writers as $process) {
                $process->wait();
                $this->assertSame(
                    ['written' => $rounds, 'error' => null, 'locks' => $rounds],
                    json_decode(trim(str_replace('READY', '', $process->getOutput())), true),
                    $process->getOutput().$process->getErrorOutput(),
                );
            }
        } finally {
            foreach ($writers as $process) {
                $process->stop(0);
            }
        }

        // Each read the number the one before it wrote, so none was read twice and none is missing.
        $this->assertSame(range(1, 2 * $rounds), $connection->table('notes')->orderBy('id')->pluck('number')->all());
        $this->assertSame(2, $connection->table('notes')->distinct()->count('writer'));
    }
}
