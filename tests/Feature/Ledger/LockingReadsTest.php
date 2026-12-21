<?php

namespace Tests\Feature\Ledger;

use App\Ledger\LockingReads;
use Illuminate\Database\MySqlConnection;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RunsOnEngines;
use Tests\TestCase;

/**
 * Each connection to MariaDB turns `innodb_snapshot_isolation` off for
 * itself, so a locking read sees the newest committed rows as on MySQL (see
 * App\Ledger\LockingReads). What that is for is shown by LedgerTwoProcessTest:
 * a second writer that read, then waited, goes on once the first commits.
 */
class LockingReadsTest extends TestCase
{
    use RunsOnEngines;

    public function test_it_breaks_nothing_on_any_engine_and_mysql_has_no_such_setting(): void
    {
        LockingReads::seeNewestRows(DB::connection());

        if ($this->engine() === 'mysql') {
            $this->assertNull(LockingReads::setting(DB::connection()), 'MySQL has no such setting');
        }

        $this->assertSame(1, (int) DB::scalar('select 1'));
    }

    public function test_a_mariadb_connection_has_the_setting_off_and_the_server_keeps_its_own(): void
    {
        $this->requireEngine('mariadb');

        $connection = DB::connection();
        $this->assertInstanceOf(MySqlConnection::class, $connection);

        $rows = DB::select("show global variables like '".LockingReads::SETTING."'");

        if ($rows === []) {
            $this->assertNull(LockingReads::setting($connection));
            $this->markTestSkipped('This MariaDB is older than the setting.');
        }

        $server = strtoupper((string) (array_change_key_case((array) $rows[0])['value'] ?? ''));

        if ($server !== 'ON') {
            $this->markTestSkipped('This MariaDB server has the setting off itself.');
        }

        // The server's own value is still on: only the connection's was changed.
        $this->assertSame('OFF', LockingReads::setting($connection), 'the connection the tests use');
    }

    public function test_a_new_connection_and_a_reconnected_one_turn_it_off_too(): void
    {
        $this->requireEngine('mariadb');

        if (LockingReads::setting(DB::connection()) === null) {
            $this->markTestSkipped('This MariaDB is older than the setting.');
        }

        config(['database.connections.second' => config('database.connections.'.config('database.default'))]);

        try {
            $this->assertSame('OFF', LockingReads::setting(DB::connection('second')), 'a second connection');
        } finally {
            DB::purge('second');
        }

        DB::reconnect();

        $this->assertSame('OFF', LockingReads::setting(DB::connection()), 'the same connection, connected again');
    }
}
