<?php

namespace Tests\Feature;

use Anvil\Platform\DatabaseConnection;
use Anvil\Platform\Support\SqliteSafety;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * SQLite's safety settings. Every SQLite connection waits up to five seconds for
 * another writer instead of failing at once (the desktop app's scheduler and a
 * page can write at the same moment). On this computer's own disk it also uses
 * write-ahead logging, which lets a reader and a writer work together. In a
 * container, and with the database on a network drive or in a synced folder,
 * write-ahead logging stays off: its extra files need a real local disk.
 */
class SqliteSafetyTest extends TestCase
{
    private function file(): string
    {
        $path = $this->dataDirectory().DIRECTORY_SEPARATOR.'books.sqlite';
        touch($path);

        return $path;
    }

    /** A connection on a database file, set up as the platform sets one up, by this name. */
    private function connect(string $name, array $settings): void
    {
        config(['database.connections.'.$name => $settings]);
        DB::purge($name);

        $this->beforeApplicationDestroyed(static fn () => DB::purge($name));
    }

    private function pragma(string $connection, string $name): mixed
    {
        return array_values((array) DB::connection($connection)->selectOne('pragma '.$name))[0];
    }

    public function test_a_database_on_this_computers_disk_waits_five_seconds_and_uses_write_ahead_logging(): void
    {
        $settings = SqliteSafety::settings(['driver' => 'sqlite', 'database' => $this->file(), 'busy_timeout' => null, 'journal_mode' => null]);

        $this->assertSame(5000, $settings['busy_timeout']);
        $this->assertSame('wal', $settings['journal_mode']);

        $this->connect('safety', [...$settings, 'prefix' => '', 'foreign_key_constraints' => true]);
        DB::connection('safety')->statement('create table notes (id integer primary key, body text)');
        DB::connection('safety')->table('notes')->insert(['body' => 'written']);

        $this->assertSame(5000, (int) $this->pragma('safety', 'busy_timeout'));
        $this->assertSame('wal', $this->pragma('safety', 'journal_mode'));
        $this->assertFileExists($this->file().'-wal', 'write-ahead logging keeps its log beside the database');
    }

    public function test_the_database_setup_chose_gets_the_same_settings(): void
    {
        $this->file();

        $settings = DatabaseConnection::config(['driver' => 'sqlite', 'file' => 'books.sqlite'], (array) config('database.connections.sqlite'));

        $this->assertSame(5000, $settings['busy_timeout']);
        $this->assertSame('wal', $settings['journal_mode']);
        $this->assertSame($this->file(), $settings['database']);

        $this->connect('chosen', $settings);
        $this->assertSame('wal', $this->pragma('chosen', 'journal_mode'));
        $this->assertSame(5000, (int) $this->pragma('chosen', 'busy_timeout'));
    }

    public function test_the_database_the_environment_names_gets_them_when_the_application_starts(): void
    {
        $this->assertSame(5000, config('database.connections.sqlite.busy_timeout'));

        // On the SQLite leg the tests' own database is in memory: it waits, and has no log to
        // keep. On the MySQL and MariaDB legs the "sqlite" connection is not the tests' database
        // and names a file, so its journal mode is whatever that file's place allows.
        if (config('database.default') === 'sqlite' && config('database.connections.sqlite.database') === ':memory:') {
            $this->assertNull(config('database.connections.sqlite.journal_mode'));
            $this->assertSame(5000, (int) $this->pragma('sqlite', 'busy_timeout'));
        }

        // The same connection on a file, as the desktop app has it.
        config(['database.connections.sqlite.database' => $this->file()]);
        SqliteSafety::apply();
        $this->assertSame('wal', config('database.connections.sqlite.journal_mode'));
    }

    public function test_a_transaction_takes_the_write_lock_when_it_begins_so_a_second_writer_waits_its_turn(): void
    {
        $this->file();
        $settings = DatabaseConnection::config(['driver' => 'sqlite', 'file' => 'books.sqlite'], (array) config('database.connections.sqlite'));

        $this->assertSame('IMMEDIATE', config('database.connections.sqlite.transaction_mode'));
        $this->assertSame('IMMEDIATE', $settings['transaction_mode'], 'the database setup chose begins its transactions the same way');

        // Two requests: the second one's wait is cut to nothing, so that it shows the wait and nothing after it.
        $this->connect('first', $settings);
        $this->connect('second', [...$settings, 'busy_timeout' => 0]);
        // Every installed database has this table; on PHP 8.3 the lock is taken through it (WriteLockSqliteConnection).
        DB::connection('first')->statement('create table migrations (id integer primary key, migration text, batch integer)');
        DB::connection('first')->statement('create table notes (id integer primary key, body text)');
        DB::connection('first')->table('notes')->insert(['body' => 'one']);

        // The first has only read so far, as a writer has that holds the ledger's lock and has not written yet.
        DB::connection('first')->beginTransaction();
        $this->assertSame(1, DB::connection('first')->table('notes')->count());

        try {
            DB::connection('second')->beginTransaction();
            $this->fail('The second writer began while the first held the database.');
        } catch (\PDOException $locked) {
            $this->assertStringContainsString('locked', $locked->getMessage());
        }

        // Begun deferred, both would have read here, and the first one's write or the second's would have failed
        // at once. The first writes and is done; the second then begins, sees what it wrote, and writes too.
        DB::connection('first')->table('notes')->insert(['body' => 'two']);
        DB::connection('first')->commit();

        DB::connection('second')->transaction(function (): void {
            $this->assertSame(2, DB::connection('second')->table('notes')->count());
            DB::connection('second')->table('notes')->insert(['body' => 'three']);
        });

        $this->assertSame(['one', 'two', 'three'], DB::connection('first')->table('notes')->orderBy('id')->pluck('body')->all());
    }

    /** @return array<string, array{bool, array{kind: string, reason: string}|null, bool|null, string|null}> */
    public static function places(): array
    {
        $network = ['kind' => 'network', 'reason' => 'It is on a network share.'];
        $sync = ['kind' => 'sync', 'reason' => 'It is in a folder a sync program copies (OneDrive).'];

        return [
            'this computer\'s own disk' => [false, null, null, 'wal'],
            'a container' => [true, null, null, 'delete'],
            'a network drive' => [false, $network, null, 'delete'],
            'a synced folder' => [false, $sync, null, 'delete'],
            'switched off by the person who runs it' => [false, null, false, 'delete'],
            'switched on by the person who runs it, in a container' => [true, null, true, 'wal'],
            'switched on, on a network drive' => [false, $network, true, 'wal'],
        ];
    }

    #[DataProvider('places')]
    public function test_write_ahead_logging_is_only_for_a_real_local_disk(bool $container, ?array $risk, ?bool $asked, ?string $mode): void
    {
        $this->assertSame($mode, SqliteSafety::journalMode($this->file(), $container, $risk, $asked));
    }

    public function test_a_database_in_memory_has_no_journal_to_choose(): void
    {
        $this->assertNull(SqliteSafety::journalMode(':memory:', false, null, null));
        $this->assertNull(SqliteSafety::journalMode('', false, null, true));
        $this->assertSame(['driver' => 'sqlite', 'database' => ':memory:', 'busy_timeout' => 5000], SqliteSafety::settings(['driver' => 'sqlite', 'database' => ':memory:']));
    }

    public function test_anvil_sqlite_wal_is_how_it_is_switched_off_or_on_by_hand(): void
    {
        config(['anvil.sqlite.wal' => 'false']);
        $this->assertSame('delete', SqliteSafety::settings(['driver' => 'sqlite', 'database' => $this->file()])['journal_mode']);

        config(['anvil.sqlite.wal' => true]);
        $this->assertSame('wal', SqliteSafety::settings(['driver' => 'sqlite', 'database' => $this->file()])['journal_mode']);

        // Anything else means "decide": here, a local disk.
        config(['anvil.sqlite.wal' => '']);
        $this->assertSame('wal', SqliteSafety::settings(['driver' => 'sqlite', 'database' => $this->file()])['journal_mode']);
    }

    public function test_a_database_that_was_using_write_ahead_logging_goes_back_when_it_must_not(): void
    {
        $file = $this->file();

        $this->connect('first', [...SqliteSafety::settings(['driver' => 'sqlite', 'database' => $file]), 'prefix' => '', 'foreign_key_constraints' => true]);
        DB::connection('first')->statement('create table notes (id integer primary key, body text)');
        $this->assertSame('wal', $this->pragma('first', 'journal_mode'));
        DB::purge('first');

        // The same file, opened where write-ahead logging must stay off (the mode is kept in the file itself).
        config(['anvil.sqlite.wal' => false]);
        $this->connect('second', [...SqliteSafety::settings(['driver' => 'sqlite', 'database' => $file]), 'prefix' => '', 'foreign_key_constraints' => true]);

        $this->assertSame('delete', $this->pragma('second', 'journal_mode'));
        $this->assertSame(5000, (int) $this->pragma('second', 'busy_timeout'));
    }

    public function test_settings_that_were_chosen_on_purpose_are_left_alone(): void
    {
        $chosen = ['driver' => 'sqlite', 'database' => $this->file(), 'busy_timeout' => 1000, 'journal_mode' => 'truncate'];

        $this->assertSame($chosen, SqliteSafety::settings($chosen));

        $server = ['driver' => 'mariadb', 'host' => 'db.example.test', 'database' => 'books'];
        $this->assertSame($server, SqliteSafety::settings($server));
    }

    public function test_the_docker_image_keeps_write_ahead_logging_off(): void
    {
        $dockerfile = str_replace("\r\n", "\n", (string) file_get_contents(base_path('build/docker/Dockerfile.template')));

        $this->assertMatchesRegularExpression('/^ENV (?:[A-Z_]+=\S+ \\\\\n\s+)*ANVIL_SQLITE_WAL=false\b/m', $dockerfile);
    }

    public function test_the_docs_tell_people_to_move_the_two_extra_files_with_the_database(): void
    {
        $updates = (string) file_get_contents(base_path('docs/updates.md'));

        // Both places that say to move the database away by hand.
        $this->assertSame(2, preg_match_all('/^\d\. Move `database\.sqlite`.*$/m', $updates, $lines));

        foreach ($lines[0] as $line) {
            $this->assertStringContainsString('`database.sqlite-wal`', $line);
            $this->assertStringContainsString('`database.sqlite-shm`', $line);
        }

        // The plain warning, where the databases are described; and the setting, with the others.
        $databases = (string) file_get_contents(base_path('docs/databases.md'));
        $configuration = (string) file_get_contents(base_path('docs/configuration.md'));

        $this->assertStringContainsString('**Do not keep the data folder on a network drive, or in a folder that a sync program copies** (OneDrive, Dropbox,', $databases);
        $this->assertStringContainsString('`database.sqlite-wal`', $databases);
        $this->assertStringContainsString('no warning does not mean the folder is safe', $databases);
        $this->assertStringContainsString('ANVIL_SQLITE_WAL', $configuration);
    }
}
