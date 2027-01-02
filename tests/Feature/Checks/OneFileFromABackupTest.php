<?php

namespace Tests\Feature\Checks;

use Anvil\Platform\SettingsStore;
use App\Invoicing\DocumentStore;
use App\Models\Invoice;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\ChecksInvoicingInvariants;
use Tests\Support\MakesBackups;
use Tests\Support\MovesAnInstall;
use Tests\Support\ReplaysLarkspurInvoicing;
use Tests\TestCase;

/**
 * "Putting back one file from a backup" (docs/backup-restore.md), step by
 * step on a made-up backup: an invoice's stored PDF is damaged after it, the
 * backup is restored into an empty install, its copy of the file is put in
 * place of the damaged one, and the check passes with the books as they were.
 */
class OneFileFromABackupTest extends TestCase
{
    use ChecksInvoicingInvariants;
    use MakesBackups;
    use MovesAnInstall;
    use ReplaysLarkspurInvoicing;
    use RunsOnEngines;

    public function test_a_damaged_pdf_is_put_back_from_a_backup_restored_into_another_install(): void
    {
        $key = $this->copyOut($this->useKeyFile());
        $this->replayLarkspurInvoicing();
        $this->assertSame(0, $this->artisanRun('anvil:backup')[0]);
        $backup = $this->copyOut($this->backupsFolder().DIRECTORY_SEPARATOR.$this->backupNames()[0]);
        $this->assertStringStartsNotWith('PK', (string) file_get_contents($backup), 'not a ZIP anyone can open');

        $name = (string) Invoice::query()->where('number', 'INV-1046')->sole()->pdf_sha256;
        file_put_contents(DocumentStore::store()->path($name), 'damaged');
        $this->assertSame(1, $this->artisanRun('anvil:documents:check')[0]);
        $books = $this->invoicingBooks();

        // The other install: an empty database, an empty data folder.
        $this->migrateFreshOnTheSelectedEngine();
        $this->clearDataFolder();
        app(SettingsStore::class)->write(['database' => $this->ownDatabaseSection()]);
        [$exit, $output] = $this->artisanRun('anvil:backup:restore', ['file' => $backup, '--key-file' => $key]);
        $this->assertSame(0, $exit, $output);

        foreach (['anvil:documents:check', 'anvil:ledger:check'] as $command) {
            $this->assertSame(0, $this->artisanRun($command)[0], $command);
        }

        $whole = $this->copyOut(DocumentStore::store()->path($name));
        $this->assertSame($name, hash_file('sha256', $whole), 'the file is named by what is in it');

        // The damaged install again (its rows are the same), and the one file copied into it.
        file_put_contents(DocumentStore::store()->path($name), 'damaged');
        $this->assertSame(1, $this->artisanRun('anvil:documents:check')[0]);
        $this->assertTrue(copy($whole, DocumentStore::store()->path($name)));
        [$exit, $output] = $this->artisanRun('anvil:documents:check');
        $this->assertSame(0, $exit, $output);
        $this->assertSame($books, $this->invoicingBooks(), 'the books are as they were');
    }
}
