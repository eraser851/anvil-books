<?php

namespace Tests\Feature\Ledger;

use Anvil\Platform\SettingsStore;
use Anvil\Platform\Transfer\Importer;
use Anvil\Platform\Transfer\TableCatalog;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\MakesBackups;
use Tests\Support\MovesAnInstall;
use Tests\Support\WritesTheLarkspurLedger;
use Tests\TestCase;

/**
 * The ledger travels: a backup of an install holding the whole fixture year,
 * restored into a new, empty install, holds exactly the same rows in every
 * table, and so does an export imported into one. The rows are written
 * straight into the tables (the posting engine does not exist yet). Runs on
 * whichever engine ANVIL_TEST_DB selects. With the guard pack applied before
 * the restore, the same holds on MySQL and MariaDB: the pack's triggers refuse
 * updates and deletes, and a restore only inserts.
 */
class LedgerTransferTest extends TestCase
{
    use MakesBackups;
    use MovesAnInstall;
    use RunsOnEngines;
    use WritesTheLarkspurLedger;

    private const LEDGER_TABLES = ['activity_history', 'contacts', 'journal_draft_lines', 'journal_drafts', 'ledger_accounts', 'ledger_entries', 'ledger_lines', 'lock_changes', 'sequences'];

    /** An installed Books with the fixture's ledger in it. Returns every exported table's rows. */
    private function aLedgerInstall(): array
    {
        app(SettingsStore::class)->write([
            'business' => ['name' => 'Larkspur Piano Service', 'address' => null],
            'timezone' => 'America/Chicago',
            'chart_of_accounts' => 'empty',
        ]);

        DB::table('users')->insert(['id' => 1, 'name' => 'Owner', 'email' => 'owner@example.test', 'password' => 'not-a-real-hash', 'created_at' => '2026-01-01 12:00:00', 'updated_at' => '2026-01-01 12:00:00']);

        $counts = $this->writeTheLarkspurLedger();
        $rows = $this->snapshot();

        foreach ($counts as $table => $count) {
            $this->assertCount($count, $rows[$table], "{$table} before the backup");
        }

        return $rows;
    }

    /** A new install: a fresh database with the migrations run, and an empty data folder. */
    private function aNewInstall(): void
    {
        $this->migrateFreshOnTheSelectedEngine();
        $this->clearDataFolder();
        app(SettingsStore::class)->write(['database' => $this->ownDatabaseSection()]);

        $this->assertSame([], array_filter(array_map('count', $this->snapshot())), 'the new install is empty');
    }

    public function test_the_ledger_tables_travel_in_foreign_key_order(): void
    {
        $order = TableCatalog::read(DB::connection())->names();

        foreach (self::LEDGER_TABLES as $table) {
            $this->assertContains($table, $order, "{$table} travels in exports and backups");
        }

        $before = static fn (string $first, string $then): bool => array_search($first, $order, true) < array_search($then, $order, true);

        $this->assertTrue($before('ledger_accounts', 'ledger_lines'));
        $this->assertTrue($before('contacts', 'ledger_lines'));
        $this->assertTrue($before('ledger_entries', 'ledger_lines'));
        $this->assertTrue($before('ledger_entries', 'journal_drafts'));
        $this->assertTrue($before('journal_drafts', 'journal_draft_lines'));
    }

    public function test_a_backup_restored_into_a_new_install_holds_identical_ledger_rows(): void
    {
        $key = $this->useKeyFile();
        $before = $this->aLedgerInstall();

        [$exit, $output] = $this->artisanRun('anvil:backup');
        $this->assertSame(0, $exit, $output);

        $backup = $this->copyOut($this->backupsFolder().DIRECTORY_SEPARATOR.$this->backupNames()[0]);
        $keyCopy = $this->copyOut($key);

        $this->aNewInstall();

        [$exit, $output] = $this->artisanRun('anvil:backup:restore', ['file' => $backup, '--key-file' => $keyCopy]);

        $this->assertSame(0, $exit, $output);
        $this->assertSame($before, $this->snapshot());
    }

    public function test_an_export_imported_into_a_new_install_holds_identical_ledger_rows(): void
    {
        $before = $this->aLedgerInstall();
        $zip = $this->exportInstall();

        $this->aNewInstall();

        app(Importer::class)->importFile($zip, $this->ownDatabaseSection());

        $this->assertSame($before, $this->snapshot());
    }

    public function test_a_restore_works_with_the_guard_pack_applied_and_the_pack_still_holds_after_it(): void
    {
        $this->requireMysqlFamily();

        $key = $this->useKeyFile();
        $before = $this->aLedgerInstall();

        [$exit, $output] = $this->artisanRun('anvil:backup');
        $this->assertSame(0, $exit, $output);

        $backup = $this->copyOut($this->backupsFolder().DIRECTORY_SEPARATOR.$this->backupNames()[0]);
        $keyCopy = $this->copyOut($key);

        $this->aNewInstall();

        [$exit, $output] = $this->artisanRun('anvil:guards:apply');
        $this->assertSame(0, $exit, $output);

        [$exit, $output] = $this->artisanRun('anvil:backup:restore', ['file' => $backup, '--key-file' => $keyCopy]);

        $this->assertSame(0, $exit, $output);
        $this->assertSame($before, $this->snapshot());

        $refused = false;

        try {
            DB::table('ledger_lines')->where('id', 1)->update(['amount_minor' => 1]);
        } catch (QueryException) {
            $refused = true;
        }

        $this->assertTrue($refused, 'the triggers are still there after the restore');
    }

    public function test_an_import_works_with_the_guard_pack_applied(): void
    {
        $this->requireMysqlFamily();

        $before = $this->aLedgerInstall();
        $zip = $this->exportInstall();

        $this->aNewInstall();

        [$exit, $output] = $this->artisanRun('anvil:guards:apply');
        $this->assertSame(0, $exit, $output);

        app(Importer::class)->importFile($zip, $this->ownDatabaseSection());

        $this->assertSame($before, $this->snapshot());
    }
}
