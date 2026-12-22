<?php

namespace Tests\Feature\Expenses;

use Anvil\Platform\SettingsStore;
use Anvil\Platform\Transfer\Importer;
use App\Expenses\ReceiptStore;
use Illuminate\Support\Facades\DB;
use PDOException;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\MakesBackups;
use Tests\Support\MovesAnInstall;
use Tests\Support\WritesExpenseRows;
use Tests\Support\WritesTheLarkspurLedger;
use Tests\TestCase;

/**
 * Expenses travel: a backup of an install holding the fixture's ledger, a row
 * in every table of expenses and two files in the "receipts" file store
 * (registered in config/anvil.php, as Books ships it), restored into a new,
 * empty install, holds exactly the same rows in every table and the same
 * bytes under the same names; so does an export imported into one. On MySQL
 * and MariaDB the same holds with the guard pack applied before the restore,
 * and the pack still refuses a change after it.
 */
class ExpensesTransferTest extends TestCase
{
    use MakesBackups;
    use MovesAnInstall;
    use RunsOnEngines;
    use WritesExpenseRows;
    use WritesTheLarkspurLedger;

    /** @var array<string, string> each stored receipt's SHA-256 => its bytes */
    private array $receipts = [];

    /** An installed Books with the ledger fixture, rows of expenses and two stored receipts. Returns every exported table's rows. */
    private function anInstallWithExpenses(): array
    {
        app(SettingsStore::class)->write([
            'business' => ['name' => 'Larkspur Piano Service', 'address' => null],
            'timezone' => 'America/Chicago',
            'chart_of_accounts' => 'empty',
        ]);
        DB::table('users')->insert(['id' => 1, 'name' => 'Owner', 'email' => 'owner@example.test', 'password' => 'not-a-real-hash', 'created_at' => '2026-01-01 12:00:00', 'updated_at' => '2026-01-01 12:00:00']);

        $this->writeTheLarkspurLedger();
        $counts = $this->writeExpenseRows();

        // The rows' stand-in names become the names of files that are there; the removed receipt's file stays too.
        foreach (['a' => "%PDF-1.7\nA parts receipt for the tests\n%%EOF\n", 'b' => "%PDF-1.7\nAnother receipt for the tests\n%%EOF\n"] as $standIn => $bytes) {
            $hash = ReceiptStore::store()->put($bytes);
            $this->receipts[$hash] = $bytes;
            DB::table('receipts')->where('sha256', str_repeat($standIn, 64))->update(['sha256' => $hash, 'size_bytes' => strlen($bytes)]);
        }

        $rows = $this->snapshot();

        foreach ($counts as $table => $count) {
            $this->assertCount($count, $rows[$table], "{$table} before the move");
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
        $this->assertSame([], ReceiptStore::store()->hashes(), 'and has no receipts');
    }

    private function assertTheReceiptsCameBack(): void
    {
        $store = ReceiptStore::store();
        $this->assertEqualsCanonicalizing(array_keys($this->receipts), $store->hashes());

        foreach ($this->receipts as $hash => $bytes) {
            $this->assertSame($bytes, $store->read($hash));
            $this->assertTrue($store->matches($hash));
        }

        $this->assertEqualsCanonicalizing(array_keys($this->receipts), DB::table('receipts')->distinct()->pluck('sha256')->all());
    }

    public function test_books_keeps_a_receipts_store(): void
    {
        $this->assertArrayHasKey('receipts', (array) config('anvil.transfer.file_stores'));
        $this->assertSame(10485760, config('anvil.transfer.file_stores.receipts.max_bytes'));
        $this->assertSame(ReceiptStore::NAME, ReceiptStore::store()->name);
    }

    public function test_a_backup_restored_into_a_new_install_holds_identical_rows_and_receipts(): void
    {
        $key = $this->useKeyFile();
        $before = $this->anInstallWithExpenses();

        [$exit, $output] = $this->artisanRun('anvil:backup');
        $this->assertSame(0, $exit, $output);

        $backup = $this->copyOut($this->backupsFolder().DIRECTORY_SEPARATOR.$this->backupNames()[0]);
        $keyCopy = $this->copyOut($key);

        $this->aNewInstall();

        [$exit, $output] = $this->artisanRun('anvil:backup:restore', ['file' => $backup, '--key-file' => $keyCopy]);

        $this->assertSame(0, $exit, $output);
        $this->assertSame($before, $this->snapshot());
        $this->assertTheReceiptsCameBack();
    }

    public function test_an_export_imported_into_a_new_install_holds_identical_rows_and_receipts(): void
    {
        $before = $this->anInstallWithExpenses();
        $zip = $this->exportInstall();
        $names = array_keys($this->zipEntries($zip));

        foreach (array_keys($this->receipts) as $hash) {
            $this->assertContains('files/receipts/'.$hash, $names);
        }

        $this->aNewInstall();

        app(Importer::class)->importFile($zip, $this->ownDatabaseSection());

        $this->assertSame($before, $this->snapshot());
        $this->assertTheReceiptsCameBack();
    }

    public function test_a_restore_works_with_the_guard_pack_applied_and_the_pack_still_holds_after_it(): void
    {
        $this->requireMysqlFamily();

        $key = $this->useKeyFile();
        $before = $this->anInstallWithExpenses();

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

        try {
            DB::table('expenses')->where('kind', 'expense')->update(['memo' => 'Changed']);
            $this->fail('The pack should still refuse a change to a recorded expense.');
        } catch (PDOException $e) {
            $this->assertStringContainsString('insert-only', $e->getMessage());
        }
    }
}
