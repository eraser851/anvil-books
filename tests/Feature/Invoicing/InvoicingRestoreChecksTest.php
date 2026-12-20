<?php

namespace Tests\Feature\Invoicing;

use Anvil\Platform\SettingsStore;
use App\Invoicing\DocumentStore;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\ChecksInvoicingInvariants;
use Tests\Support\MakesBackups;
use Tests\Support\MovesAnInstall;
use Tests\Support\ReplaysLarkspurInvoicing;
use Tests\TestCase;

/**
 * "A backup restored into a new install holds the same documents and PDFs,
 * anvil:documents:check and anvil:ledger:check pass" (the invoicing plan's
 * "Done when"), on books the services wrote: the invoicing fixture replayed,
 * with every PDF rendered and stored at issue, backed up, and restored into a
 * new, empty install. (InvoicingTransferTest moves a row of every table and
 * proves the rows and files come back byte for byte; this proves the
 * restored books pass both checks and every invariant.)
 */
class InvoicingRestoreChecksTest extends TestCase
{
    use ChecksInvoicingInvariants;
    use MakesBackups;
    use MovesAnInstall;
    use ReplaysLarkspurInvoicing;
    use RunsOnEngines;

    public function test_the_replayed_fixture_backed_up_and_restored_into_a_new_install_passes_both_checks(): void
    {
        $key = $this->useKeyFile();
        $this->replayLarkspurInvoicing();
        $books = $this->invoicingBooks();
        $files = DocumentStore::store()->hashes();
        sort($files);
        $this->assertCount(count(array_filter($books['invoices'], static fn (array $i): bool => $i['kind'] === 'invoice')) + count(array_filter($books['credit_notes'], static fn (array $n): bool => $n['kind'] === 'credit_note')), $files);

        [$exit, $output] = $this->artisanRun('anvil:backup');
        $this->assertSame(0, $exit, $output);
        $backup = $this->copyOut($this->backupsFolder().DIRECTORY_SEPARATOR.$this->backupNames()[0]);
        $keyCopy = $this->copyOut($key);

        // A new install: a fresh database, an empty data folder.
        $this->migrateFreshOnTheSelectedEngine();
        $this->clearDataFolder();
        app(SettingsStore::class)->write(['database' => $this->ownDatabaseSection()]);
        $this->assertSame([], DocumentStore::store()->hashes());

        [$exit, $output] = $this->artisanRun('anvil:backup:restore', ['file' => $backup, '--key-file' => $keyCopy]);
        $this->assertSame(0, $exit, $output);

        $restored = DocumentStore::store()->hashes();
        sort($restored);
        $this->assertSame($files, $restored, 'the same PDFs, under the same names');
        $this->assertSame($books, $this->invoicingBooks(), 'the same documents, applications, voids and entries');

        foreach (['anvil:documents:check', 'anvil:ledger:check'] as $command) {
            [$exit, $output] = $this->artisanRun($command);
            $this->assertSame(0, $exit, "{$command} after the restore: {$output}");
        }

        $this->assertTheInvoicingInvariantsHold('after the restore', ['2027-02-28', '2027-03-31', '2027-04-30']);
    }
}
