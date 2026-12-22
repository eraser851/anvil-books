<?php

namespace Tests\Feature\Expenses;

use Anvil\Platform\SettingsStore;
use Anvil\Platform\Transfer\Importer;
use Anvil\Platform\Transfer\TransferException;
use App\Expenses\Receipts;
use App\Expenses\ReceiptStore;
use App\Expenses\StoredReceipts;
use App\Models\Receipt;
use Illuminate\Support\Facades\DB;
use PDOException;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\MakesBackups;
use Tests\Support\MakesReceiptFiles;
use Tests\Support\MovesAnInstall;
use Tests\Support\RecordsExpenses;
use Tests\TestCase;

/**
 * Receipts the service made travel: a backup restored, and an export
 * imported, into a new install give back the same rows and files, every
 * receipt opens there, and both checks pass. A receipt's file changed on the
 * way is refused, as an issued invoice's PDF is. On MySQL and MariaDB the
 * restore works with the guard pack applied. (ExpensesTransferTest moves a row
 * of every table of expenses, written straight.)
 */
class ReceiptsTransferTest extends TestCase
{
    use MakesBackups;
    use MakesReceiptFiles;
    use MovesAnInstall;
    use RecordsExpenses;
    use RunsOnEngines;

    /** @var array<int, string> receipts id => its bytes as stored */
    private array $kept = [];

    /** Books with four receipts, one of them taken off, two of one file. @return array<string, mixed> every exported table's rows */
    private function booksWithReceipts(): array
    {
        app(SettingsStore::class)->write(['business' => ['name' => 'Larkspur Piano Service', 'address' => null], 'timezone' => 'America/Chicago', 'chart_of_accounts' => 'empty']);
        $this->startExpenseBooks();

        $this->recordExpense($this->expenseForm(['receipts' => [['name' => 'parts.pdf', 'bytes' => $this->receiptPdf()], ['name' => 'photo.jpg', 'bytes' => $this->receiptPhoto()]]]), 'expense');
        $transfer = $this->recordTransfer($this->transferForm(), 'transfer');
        app(Receipts::class)->attach($transfer, 'the same.pdf', $this->receiptPdf(), md5('same'));
        app(Receipts::class)->remove(app(Receipts::class)->attach($transfer, 'wrong.pdf', $this->receiptPdf('Another'), md5('wrong')), 'Another purchase', md5('remove'));

        foreach (Receipt::query()->orderBy('id')->get() as $receipt) {
            $this->kept[$receipt->id] = app(StoredReceipts::class)->read($receipt)->bytes;
        }

        $this->assertCount(4, $this->kept);

        return $this->snapshot();
    }

    private function aNewInstall(): void
    {
        $this->migrateFreshOnTheSelectedEngine();
        $this->clearDataFolder();
        app(SettingsStore::class)->write(['database' => $this->ownDatabaseSection()]);
        $this->assertSame([], ReceiptStore::store()->hashes());
    }

    /** @param array<string, mixed> $before */
    private function assertEverythingCameBack(array $before): void
    {
        $this->assertSame($before, $this->snapshot());
        $this->assertSame($this->kept, Receipt::query()->orderBy('id')->get()->mapWithKeys(static fn (Receipt $receipt): array => [$receipt->id => app(StoredReceipts::class)->read($receipt)->bytes])->all());
        $this->assertCount(3, ReceiptStore::store()->hashes());

        [$exit, $output] = $this->artisanRun('anvil:documents:check');
        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('PASS: 4 receipts checked', $output);
        $this->assertStringNotContainsString('NOTE', $output);
        [$exit, $output] = $this->artisanRun('anvil:ledger:check');
        $this->assertSame(0, $exit, $output);
    }

    /** @return array{0: array<string, mixed>, 1: string, 2: string} the rows, the backup and its key, both copied out of the data folder */
    private function backedUp(): array
    {
        $key = $this->useKeyFile();
        $before = $this->booksWithReceipts();
        [$exit, $output] = $this->artisanRun('anvil:backup');
        $this->assertSame(0, $exit, $output);

        return [$before, $this->copyOut($this->backupsFolder().DIRECTORY_SEPARATOR.$this->backupNames()[0]), $this->copyOut($key)];
    }

    public function test_a_backup_restored_into_a_new_install_opens_every_receipt(): void
    {
        [$before, $backup, $key] = $this->backedUp();
        $this->aNewInstall();
        [$exit, $output] = $this->artisanRun('anvil:backup:restore', ['file' => $backup, '--key-file' => $key]);
        $this->assertSame(0, $exit, $output);
        $this->assertEverythingCameBack($before);
    }

    public function test_an_export_imported_into_a_new_install_opens_every_receipt(): void
    {
        $before = $this->booksWithReceipts();
        $zip = $this->exportInstall();
        $this->aNewInstall();
        app(Importer::class)->importFile($zip, $this->ownDatabaseSection());
        $this->assertEverythingCameBack($before);
    }

    public function test_a_receipts_file_changed_on_the_way_is_refused_and_nothing_is_written(): void
    {
        $this->booksWithReceipts();
        $hash = ReceiptStore::store()->hashes()[0];
        $spoiled = $this->rewriteZip($this->exportInstall(), static function (array &$entries) use ($hash): void {
            $entries['files/receipts/'.$hash] .= ' ';
        });
        $key = $this->copyOut($this->useKeyFile());
        $backup = $this->sealArchive($spoiled, $this->secretFromKeyFile($key));
        $this->aNewInstall();
        $empty = $this->snapshot();

        try {
            app(Importer::class)->importFile($spoiled, $this->ownDatabaseSection());
            $this->fail('the import went ahead');
        } catch (TransferException $refused) {
            $this->assertStringContainsString('does not match its checksum', $refused->getMessage());
        }

        [$exit, $output] = $this->artisanRun('anvil:backup:restore', ['file' => $backup, '--key-file' => $key]);
        $this->assertSame(1, $exit, $output);
        $this->assertStringContainsString('does not match its checksum', $output);
        $this->assertSame([$empty, []], [$this->snapshot(), ReceiptStore::store()->hashes()]);
    }

    public function test_no_backup_is_made_while_a_receipts_file_is_damaged(): void
    {
        $this->useKeyFile();
        $this->booksWithReceipts();
        $path = ReceiptStore::store()->path(ReceiptStore::store()->hashes()[0]);
        file_put_contents($path, 'damaged');
        [$exit, $output] = $this->artisanRun('anvil:backup');
        $this->assertSame([1, []], [$exit, $this->backupNames()], $output);
        $this->assertSame('damaged', file_get_contents($path));
    }

    public function test_a_restore_works_with_the_guard_pack_applied_and_the_pack_keeps_the_receipts(): void
    {
        $this->requireMysqlFamily();
        [$before, $backup, $key] = $this->backedUp();
        $this->aNewInstall();
        [$exit, $output] = $this->artisanRun('anvil:guards:apply');
        $this->assertSame(0, $exit, $output);
        [$exit, $output] = $this->artisanRun('anvil:backup:restore', ['file' => $backup, '--key-file' => $key]);
        $this->assertSame(0, $exit, $output);
        $this->assertEverythingCameBack($before);

        foreach (['receipts' => 'name', 'receipt_removals' => 'reason'] as $table => $column) {
            foreach ([static fn () => DB::table($table)->update([$column => 'Changed']), static fn () => DB::table($table)->delete()] as $change) {
                try {
                    $change();
                    $this->fail("The pack should refuse a change to {$table}.");
                } catch (PDOException $error) {
                    $this->assertStringContainsString('insert-only', $error->getMessage());
                }
            }
        }

        // The service still writes with the pack in place.
        $this->signInTheInvoicingOwner();
        $receipt = Receipt::query()->orderBy('id')->firstOrFail();
        $this->assertTrue(app(Receipts::class)->remove($receipt, null, md5('after'))->wasRecentlyCreated);
    }
}
