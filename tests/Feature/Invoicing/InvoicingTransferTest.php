<?php

namespace Tests\Feature\Invoicing;

use Anvil\Platform\SettingsStore;
use Anvil\Platform\Transfer\Importer;
use App\Invoicing\DocumentStore;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\MakesBackups;
use Tests\Support\MovesAnInstall;
use Tests\Support\WritesInvoicingRows;
use Tests\Support\WritesTheLarkspurLedger;
use Tests\TestCase;

/**
 * Invoicing travels: a backup of an install holding the fixture's ledger, a
 * row in every invoicing table and two PDFs in the "documents" file store
 * (registered in config/anvil.php, as Books ships it), restored into a new,
 * empty install, holds exactly the same rows in every table and the same
 * bytes under the same names; so does an export imported into one. On MySQL
 * and MariaDB the same holds with the guard pack applied before the restore,
 * and the pack still refuses a change after it.
 */
class InvoicingTransferTest extends TestCase
{
    use MakesBackups;
    use MovesAnInstall;
    use RunsOnEngines;
    use WritesInvoicingRows;
    use WritesTheLarkspurLedger;

    /** @var array<string, string> each stored PDF's SHA-256 => its bytes */
    private array $documents = [];

    /** An installed Books with the ledger fixture, invoicing rows and two stored PDFs. Returns every exported table's rows. */
    private function anInvoicingInstall(): array
    {
        app(SettingsStore::class)->write([
            'business' => ['name' => 'Larkspur Piano Service', 'address' => null],
            'timezone' => 'America/Chicago',
            'chart_of_accounts' => 'empty',
        ]);
        DB::table('users')->insert(['id' => 1, 'name' => 'Owner', 'email' => 'owner@example.test', 'password' => 'not-a-real-hash', 'created_at' => '2026-01-01 12:00:00', 'updated_at' => '2026-01-01 12:00:00']);

        $this->writeTheLarkspurLedger();
        $counts = $this->writeInvoicingRows();

        foreach (["%PDF-1.7\nINV-1045 for the tests\n%%EOF\n", "%PDF-1.7\nCN-0001 for the tests\n%%EOF\n"] as $bytes) {
            $this->documents[DocumentStore::store()->put($bytes)] = $bytes;
        }

        DB::table('invoices')->where('number', 'INV-1045')->update(['pdf_sha256' => array_keys($this->documents)[0]]);
        DB::table('credit_notes')->where('number', 'CN-0001')->update(['pdf_sha256' => array_keys($this->documents)[1]]);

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
        $this->assertSame([], DocumentStore::store()->hashes(), 'and has no documents');
    }

    private function assertTheDocumentsCameBack(): void
    {
        $store = DocumentStore::store();
        $this->assertEqualsCanonicalizing(array_keys($this->documents), $store->hashes());

        foreach ($this->documents as $hash => $bytes) {
            $this->assertSame($bytes, $store->read($hash));
            $this->assertTrue($store->matches($hash));
        }

        $this->assertSame(array_keys($this->documents)[0], DB::table('invoices')->where('number', 'INV-1045')->value('pdf_sha256'));
    }

    public function test_books_keeps_a_documents_store(): void
    {
        $this->assertSame(['documents', 'receipts'], array_keys((array) config('anvil.transfer.file_stores')));
        $this->assertSame(10485760, config('anvil.transfer.file_stores.documents.max_bytes'));
        $this->assertSame(DocumentStore::NAME, DocumentStore::store()->name);
    }

    public function test_a_backup_restored_into_a_new_install_holds_identical_invoicing_rows_and_documents(): void
    {
        $key = $this->useKeyFile();
        $before = $this->anInvoicingInstall();

        [$exit, $output] = $this->artisanRun('anvil:backup');
        $this->assertSame(0, $exit, $output);

        $backup = $this->copyOut($this->backupsFolder().DIRECTORY_SEPARATOR.$this->backupNames()[0]);
        $keyCopy = $this->copyOut($key);

        $this->aNewInstall();

        [$exit, $output] = $this->artisanRun('anvil:backup:restore', ['file' => $backup, '--key-file' => $keyCopy]);

        $this->assertSame(0, $exit, $output);
        $this->assertSame($before, $this->snapshot());
        $this->assertTheDocumentsCameBack();
    }

    public function test_an_export_imported_into_a_new_install_holds_identical_invoicing_rows_and_documents(): void
    {
        $before = $this->anInvoicingInstall();
        $zip = $this->exportInstall();

        $this->assertContains('files/documents/'.array_keys($this->documents)[0], array_keys($this->zipEntries($zip)));

        $this->aNewInstall();

        app(Importer::class)->importFile($zip, $this->ownDatabaseSection());

        $this->assertSame($before, $this->snapshot());
        $this->assertTheDocumentsCameBack();
    }

    public function test_a_restore_works_with_the_guard_pack_applied_and_the_pack_still_holds_after_it(): void
    {
        $this->requireMysqlFamily();

        $key = $this->useKeyFile();
        $before = $this->anInvoicingInstall();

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
            DB::table('invoices')->where('number', 'INV-1045')->update(['memo' => 'Changed']);
            $this->fail('The pack should still refuse a change to an issued invoice.');
        } catch (QueryException $e) {
            $this->assertStringContainsString('insert-only', $e->getMessage());
        }
    }
}
