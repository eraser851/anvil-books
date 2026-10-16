<?php

namespace Tests\Unit;

use Anvil\Core\GuardPack;
use Illuminate\Database\Connection;
use Illuminate\Database\MariaDbConnection;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\SQLiteConnection;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Tests of how a guard pack chooses its files and which engine it runs on.
 * They use a temporary folder and stand-in connections, so no database server
 * is involved.
 */
class GuardPackTest extends TestCase
{
    use MockeryPHPUnitIntegration;

    private string $base;

    protected function setUp(): void
    {
        parent::setUp();

        $this->base = sys_get_temp_dir().DIRECTORY_SEPARATOR.'anvil-guards-'.bin2hex(random_bytes(6));
        mkdir($this->base);
    }

    protected function tearDown(): void
    {
        $this->removeFolder($this->base);

        parent::tearDown();
    }

    public function test_only_the_two_server_engines_have_a_pack(): void
    {
        $this->assertTrue(GuardPack::supports('mysql'));
        $this->assertTrue(GuardPack::supports('mariadb'));
        $this->assertFalse(GuardPack::supports('sqlite'));
        $this->assertFalse(GuardPack::supports('pgsql'));
        $this->assertFalse(GuardPack::supports(''));
        $this->assertFalse(GuardPack::supports('..'));
    }

    public function test_sql_files_are_selected_in_name_order(): void
    {
        $this->put('mysql/0010_last.sql', 'select 10;');
        $this->put('mysql/0002_second.sql', 'select 2;');
        $this->put('mysql/0001_first.sql', 'select 1;');
        $this->put('mysql/0003_UPPER.SQL', 'select 3;');

        $files = (new GuardPack($this->base))->files('mysql');

        $this->assertSame(
            ['0001_first.sql', '0002_second.sql', '0003_UPPER.SQL', '0010_last.sql'],
            array_map('basename', $files)
        );
        $this->assertSame($this->base.DIRECTORY_SEPARATOR.'mysql', dirname($files[0]));
    }

    public function test_names_are_compared_byte_by_byte_so_numbers_need_padding(): void
    {
        $this->put('mysql/10_ten.sql', 'select 10;');
        $this->put('mysql/2_two.sql', 'select 2;');

        $this->assertSame(
            ['10_ten.sql', '2_two.sql'],
            array_map('basename', (new GuardPack($this->base))->files('mysql'))
        );
    }

    public function test_other_files_and_folders_are_ignored(): void
    {
        $this->put('mysql/README.md', 'text');
        $this->put('mysql/notes.txt', 'text');
        $this->put('mysql/sql', 'a file called sql, with no extension');
        $this->put('mysql/nested/0001_deep.sql', 'select 1;');
        $this->put('mysql/0001_real.sql', 'select 1;');
        mkdir($this->base.'/mysql/folder.sql');

        $this->assertSame(
            ['0001_real.sql'],
            array_map('basename', (new GuardPack($this->base))->files('mysql'))
        );
    }

    public function test_a_missing_or_empty_folder_gives_no_files(): void
    {
        $pack = new GuardPack($this->base);

        $this->assertSame([], $pack->files('mysql'));

        mkdir($this->base.'/mariadb');

        $this->assertSame([], $pack->files('mariadb'));
    }

    public function test_each_engine_sees_only_its_own_folder(): void
    {
        $this->put('mysql/0001_mysql.sql', 'select 1;');
        $this->put('mariadb/0001_mariadb.sql', 'select 2;');
        $this->put('sqlite/0001_sqlite.sql', 'select 3;');
        $this->put('0001_loose.sql', 'select 4;');

        $pack = new GuardPack($this->base);

        $this->assertSame(['0001_mysql.sql'], array_map('basename', $pack->files('mysql')));
        $this->assertSame(['0001_mariadb.sql'], array_map('basename', $pack->files('mariadb')));
        $this->assertSame([], $pack->files('sqlite'));
        $this->assertSame([], $pack->files('pgsql'));
        $this->assertSame([], $pack->files('..'));
        $this->assertNull($pack->directory('sqlite'));
    }

    public function test_applying_to_sqlite_runs_nothing_even_when_other_folders_have_sql(): void
    {
        $this->put('mysql/0001_mysql.sql', 'create table crossed_mysql (id integer);');
        $this->put('mariadb/0001_mariadb.sql', 'create table crossed_mariadb (id integer);');
        $this->put('sqlite/0001_sqlite.sql', 'create table crossed_sqlite (id integer);');

        $pdo = new PDO('sqlite::memory:');
        $connection = new SQLiteConnection($pdo, ':memory:', '', ['driver' => 'sqlite']);

        $this->assertSame([], (new GuardPack($this->base))->apply($connection));
        $this->assertSame([], $pdo->query("select name from sqlite_master where name like 'crossed%'")->fetchAll());
    }

    public function test_applying_to_mysql_runs_only_the_mysql_folder_in_name_order(): void
    {
        $this->put('mysql/0002_b.sql', "select 'b';\n");
        $this->put('mysql/0001_a.sql', "\xEF\xBB\xBFselect 'a';\n");
        $this->put('mysql/0003_blank.sql', "  \n");
        $this->put('mariadb/0001_other.sql', "select 'other';\n");

        $connection = Mockery::mock(MySqlConnection::class);
        $connection->shouldReceive('getDriverName')->andReturn('mysql');
        $connection->shouldReceive('isMaria')->andReturn(false);
        $connection->shouldReceive('unprepared')->once()->ordered()->with("select 'a';\n");
        $connection->shouldReceive('unprepared')->once()->ordered()->with("select 'b';\n");

        $seen = [];
        $applied = (new GuardPack($this->base))->apply($connection, function (string $name) use (&$seen): void {
            $seen[] = $name;
        });

        $this->assertSame(['0001_a.sql', '0002_b.sql'], $applied);
        $this->assertSame(['0001_a.sql', '0002_b.sql'], $seen);
    }

    public function test_applying_to_mariadb_runs_only_the_mariadb_folder(): void
    {
        $this->put('mysql/0001_other.sql', "select 'other';\n");
        $this->put('mariadb/0001_a.sql', "select 'a';\n");

        $connection = Mockery::mock(MariaDbConnection::class);
        $connection->shouldReceive('getDriverName')->andReturn('mariadb');
        $connection->shouldReceive('unprepared')->once()->with("select 'a';\n");

        $this->assertSame(['0001_a.sql'], (new GuardPack($this->base))->apply($connection));
    }

    public function test_a_failing_file_stops_the_run_and_is_named(): void
    {
        $this->put('mysql/0001_ok.sql', 'select 1;');
        $this->put('mysql/0002_bad.sql', 'select oops;');
        $this->put('mysql/0003_never.sql', 'select 3;');

        $connection = Mockery::mock(MySqlConnection::class);
        $connection->shouldReceive('getDriverName')->andReturn('mysql');
        $connection->shouldReceive('isMaria')->andReturn(false);
        $connection->shouldReceive('unprepared')->once()->with('select 1;');
        $connection->shouldReceive('unprepared')->once()->with('select oops;')->andThrow(new RuntimeException('syntax error'));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Guard file 0002_bad.sql failed: syntax error');

        (new GuardPack($this->base))->apply($connection);
    }

    public function test_the_mysql_driver_on_a_mariadb_server_is_refused(): void
    {
        $this->put('mysql/0001_a.sql', 'select 1;');
        $this->put('mariadb/0001_a.sql', 'select 1;');

        $connection = Mockery::mock(MySqlConnection::class);
        $connection->shouldReceive('getDriverName')->andReturn('mysql');
        $connection->shouldReceive('isMaria')->andReturn(true);
        $connection->shouldNotReceive('unprepared');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('DB_CONNECTION=mariadb');

        (new GuardPack($this->base))->apply($connection);
    }

    public function test_the_engine_of_a_connection_is_its_driver_when_that_has_a_pack(): void
    {
        $this->assertNull(GuardPack::engineOf($this->connectionWithDriver('sqlite')));
        $this->assertNull(GuardPack::engineOf($this->connectionWithDriver('pgsql')));
        $this->assertSame('mariadb', GuardPack::engineOf($this->connectionWithDriver('mariadb')));
    }

    private function connectionWithDriver(string $driver): Connection
    {
        $connection = Mockery::mock(Connection::class);
        $connection->shouldReceive('getDriverName')->andReturn($driver);

        return $connection;
    }

    private function put(string $relative, string $contents): void
    {
        $path = $this->base.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $relative);

        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0777, true);
        }

        file_put_contents($path, $contents);
    }

    private function removeFolder(string $folder): void
    {
        if (! is_dir($folder)) {
            return;
        }

        foreach (scandir($folder) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $path = $folder.DIRECTORY_SEPARATOR.$entry;

            is_dir($path) ? $this->removeFolder($path) : unlink($path);
        }

        rmdir($folder);
    }
}
