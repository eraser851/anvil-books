<?php

namespace Tests\Feature\Transfer;

use Anvil\Platform\Backup\KeySource;
use Anvil\Platform\Files\FileStore;
use Anvil\Platform\Files\FileStores;
use Anvil\Platform\InstallState;
use Anvil\Platform\StorageException;
use Anvil\Platform\Transfer\ExportFormat;
use Anvil\Platform\Transfer\Importer;
use Anvil\Platform\Transfer\TransferException;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\MakesBackups;
use Tests\Support\MovesAnInstall;
use Tests\TestCase;

/**
 * Stored files in an export and a backup (the export format's version 2): a
 * product registers a store (these tests register one that exists only here,
 * in place of Books' own), its files travel as files/<store>/<sha256>, and an
 * import or a restore puts every one back byte for byte, checked against its
 * name, refusing any that does not match. An archive in version 1 still
 * imports and restores.
 */
class StoredFilesTransferTest extends TestCase
{
    use MakesBackups;
    use MovesAnInstall;
    use RunsOnEngines;

    private const STORE = 'test_receipts';

    protected function setUp(): void
    {
        parent::setUp();

        config(['anvil.transfer.file_stores' => [self::STORE => ['max_bytes' => 1048576]]]);
    }

    private function store(): FileStore
    {
        $store = FileStores::find(self::STORE);
        $this->assertNotNull($store);

        return $store;
    }

    /**
     * Three files, as a receipt would be: a picture, a PDF and a bigger file
     * that crosses the 64 KiB blocks things are copied in. Returns hash => bytes.
     *
     * @return array<string, string>
     */
    private function storeThreeFiles(): array
    {
        $files = [
            "\x89PNG\r\n\x1a\n".random_bytes(300),
            "%PDF-1.7\n".str_repeat("line of a receipt\n", 40)."%%EOF\n",
            random_bytes(200000),
        ];

        $stored = [];

        foreach ($files as $bytes) {
            $hash = $this->store()->put($bytes);
            $this->assertSame(hash('sha256', $bytes), $hash);
            $stored[$hash] = $bytes;
        }

        // The same bytes again are stored once.
        $this->assertSame(array_key_first($stored), $this->store()->put($files[0]));
        $this->assertCount(3, $this->store()->hashes());

        ksort($stored);

        return $stored;
    }

    /** @param array<string, string> $files */
    private function assertStoredByteForByte(array $files): void
    {
        $this->assertSame(array_keys($files), $this->store()->hashes());

        foreach ($files as $hash => $bytes) {
            $this->assertSame($bytes, file_get_contents($this->dataDirectory().DIRECTORY_SEPARATOR.self::STORE.DIRECTORY_SEPARATOR.$hash), 'a stored file did not come back byte for byte');
        }

        // No half-written file is left behind.
        $this->assertSame([], glob($this->dataDirectory().DIRECTORY_SEPARATOR.self::STORE.DIRECTORY_SEPARATOR.'.anvil-file-*') ?: []);
    }

    /** Fill the install, store three files, export, wipe. Returns [zip, files, rows]. */
    private function exportedWithFiles(): array
    {
        $this->makeTransferTables();
        $this->fillInstall();
        $files = $this->storeThreeFiles();
        $rows = $this->snapshot();

        $zip = $this->exportInstall();
        $this->wipeInstall();

        $this->assertSame([], $this->store()->hashes(), 'the wipe empties the data folder');

        return [$zip, $files, $rows];
    }

    public function test_an_export_with_three_files_imports_them_byte_for_byte(): void
    {
        [$zip, $files, $rows] = $this->exportedWithFiles();

        $entries = $this->zipEntries($zip);
        $manifest = $this->manifestOf($entries);

        $this->assertSame(2, $manifest['format_version']);
        $this->assertSame([self::STORE => array_keys($files)], $manifest['stored_files']);

        foreach ($files as $hash => $bytes) {
            $this->assertSame($bytes, $entries['files/'.self::STORE.'/'.$hash]);
            $this->assertArrayNotHasKey('files/'.self::STORE.'/'.$hash, $manifest['files'], 'a stored file is named by its checksum, not listed again');
        }

        [$exit, $output] = $this->artisanRun('anvil:import', ['file' => $zip]);

        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('Stored files: '.self::STORE, $output);
        $this->assertSame($rows, $this->snapshot());
        $this->assertStoredByteForByte($files);
        $this->assertTrue(app(InstallState::class)->isInstalled());
    }

    public function test_a_backup_with_three_files_restores_them_byte_for_byte(): void
    {
        $this->useKeyFile();
        $this->makeTransferTables();
        $this->fillInstall();
        $files = $this->storeThreeFiles();
        $rows = $this->snapshot();

        $result = $this->makeBackup();
        $backup = $this->copyOut($result->path);
        $key = $this->copyOut(app(KeySource::class)->defaultKeyFilePath());

        // The backup's own check, with the key, sees and checks the files.
        [$exit, $output] = $this->artisanRun('anvil:backup:verify', ['file' => $backup, '--key-file' => $key]);
        $this->assertSame(0, $exit, $output);
        $this->assertMatchesRegularExpression('/Stored files: '.self::STORE.'\W+3/', $output);

        $this->wipeInstall();

        [$exit, $output] = $this->artisanRun('anvil:backup:restore', ['file' => $backup, '--key-file' => $key]);

        $this->assertSame(0, $exit, $output);
        $this->assertSame($rows, $this->snapshot());
        $this->assertStoredByteForByte($files);
        $this->assertSame([], $this->workFilesLeft());
    }

    public function test_a_stored_file_whose_bytes_do_not_match_its_name_is_refused_and_nothing_changes(): void
    {
        [$zip, $files] = $this->exportedWithFiles();
        $hash = array_key_first($files);

        $spoiled = $this->rewriteZip($zip, function (array &$entries) use ($hash): void {
            $entries['files/'.self::STORE.'/'.$hash] .= 'one more byte';
        });

        $this->assertImportRefused($spoiled, 'does not match its checksum');
    }

    public function test_a_stored_file_swapped_for_another_under_its_name_is_refused(): void
    {
        [$zip, $files] = $this->exportedWithFiles();
        [$first, $second] = array_keys($files);

        $spoiled = $this->rewriteZip($zip, function (array &$entries) use ($first, $second): void {
            $entries['files/'.self::STORE.'/'.$first] = $entries['files/'.self::STORE.'/'.$second];
        });

        $this->assertImportRefused($spoiled, 'does not match its checksum');
    }

    public function test_a_wrong_hash_in_a_backup_is_refused_by_verify_and_by_restore(): void
    {
        [$zip, $files] = $this->exportedWithFiles();
        $hash = array_key_last($files);

        $spoiled = $this->rewriteZip($zip, function (array &$entries) use ($hash): void {
            $entries['files/'.self::STORE.'/'.$hash] = 'not the receipt';
        });

        $key = $this->useKeyFile();
        $backup = $this->sealArchive($spoiled, $this->secretFromKeyFile($key));
        $before = $this->stateOfInstall();

        [$exit, $output] = $this->artisanRun('anvil:backup:verify', ['file' => $backup, '--key-file' => $key]);
        $this->assertSame(1, $exit, $output);
        $this->assertStringContainsString('does not match its checksum', $output);

        [$exit, $output] = $this->artisanRun('anvil:backup:restore', ['file' => $backup, '--key-file' => $key]);
        $this->assertSame(1, $exit, $output);
        $this->assertStringContainsString('does not match its checksum', $output);

        // Only the restore's lock file is new (a restore holds it, as before).
        $after = $this->stateOfInstall();
        unset($after['files']['backups/.anvil-backup.lock']);
        $this->assertSame($before, $after);
        $this->assertSame([], $this->store()->hashes());
    }

    public function test_a_stored_file_the_manifest_does_not_list_or_a_listed_one_that_is_missing_is_refused(): void
    {
        [$zip, $files] = $this->exportedWithFiles();

        $extra = $this->rewriteZip($zip, function (array &$entries): void {
            $bytes = 'an extra file';
            $entries['files/'.self::STORE.'/'.hash('sha256', $bytes)] = $bytes;
        });

        $this->assertImportRefused($extra, 'not the files its manifest lists');

        $missing = $this->rewriteZip($zip, function (array &$entries) use ($files): void {
            unset($entries['files/'.self::STORE.'/'.array_key_first($files)]);
        });

        $this->assertImportRefused($missing, 'not the files its manifest lists');
    }

    public function test_files_of_a_store_this_install_does_not_keep_are_refused(): void
    {
        [$zip] = $this->exportedWithFiles();

        config(['anvil.transfer.file_stores' => []]);

        $this->assertImportRefused($zip, 'stored files of a kind ("'.self::STORE.'")');
    }

    public function test_a_file_over_todays_limit_restores(): void
    {
        [$zip, $files, $rows] = $this->exportedWithFiles();

        // The store's limit was lowered after the export: its 200,000-byte file is over it now.
        config(['anvil.transfer.file_stores' => [self::STORE => ['max_bytes' => 100000]]]);

        [$exit, $output] = $this->artisanRun('anvil:import', ['file' => $zip]);

        $this->assertSame(0, $exit, $output);
        $this->assertSame($rows, $this->snapshot());
        $this->assertStoredByteForByte($files);
    }

    public function test_a_file_over_todays_limit_is_still_backed_up_and_restored(): void
    {
        $this->useKeyFile();
        $this->makeTransferTables();
        $this->fillInstall();
        $files = $this->storeThreeFiles();
        $rows = $this->snapshot();

        // Stored under the old limit; the limit is lower now. New files over it are refused...
        config(['anvil.transfer.file_stores' => [self::STORE => ['max_bytes' => 100000]]]);

        try {
            $this->store()->put(random_bytes(100001));
            $this->fail('A new file over the limit was stored.');
        } catch (StorageException $exception) {
            $this->assertStringContainsString('larger than', $exception->getMessage());
        }

        $this->assertSame(array_keys($files), $this->store()->hashes());

        // ...but the one already in the store goes into the backup, and comes back.
        [$exit, $output] = $this->artisanRun('anvil:backup');
        $this->assertSame(0, $exit, $output);

        $backup = $this->copyOut($this->backupsFolder().DIRECTORY_SEPARATOR.$this->backupNames()[0]);
        $key = $this->copyOut(app(KeySource::class)->defaultKeyFilePath());
        $this->wipeInstall();

        [$exit, $output] = $this->artisanRun('anvil:backup:restore', ['file' => $backup, '--key-file' => $key]);

        $this->assertSame(0, $exit, $output);
        $this->assertSame($rows, $this->snapshot());
        $this->assertStoredByteForByte($files);
    }

    public function test_a_damaged_copy_already_in_the_data_folder_is_refused_before_anything_changes(): void
    {
        [$zip, $files] = $this->exportedWithFiles();
        $hash = array_key_first($files);

        $folder = $this->dataDirectory().DIRECTORY_SEPARATOR.self::STORE;
        @mkdir($folder, 0700, true);
        file_put_contents($folder.DIRECTORY_SEPARATOR.$hash, 'damaged');

        $this->assertImportRefused($zip, 'damaged copy');
        $this->assertSame('damaged', file_get_contents($folder.DIRECTORY_SEPARATOR.$hash));
    }

    public function test_a_good_copy_already_in_the_data_folder_is_left_as_it_is(): void
    {
        [$zip, $files, $rows] = $this->exportedWithFiles();
        $hash = array_key_first($files);
        $this->store()->put($files[$hash]);

        $this->assertSame(0, $this->artisanRun('anvil:import', ['file' => $zip])[0]);

        $this->assertSame($rows, $this->snapshot());
        $this->assertStoredByteForByte($files);
    }

    public function test_a_failure_while_the_files_are_written_undoes_the_rows_and_the_files(): void
    {
        [$zip, $files] = $this->exportedWithFiles();

        // The last file's place is taken by a folder, so it cannot be put there once the
        // first two are written and the rows are in.
        $folder = $this->dataDirectory().DIRECTORY_SEPARATOR.self::STORE;
        mkdir($folder.DIRECTORY_SEPARATOR.array_key_last($files), 0700, true);

        $before = $this->stateOfInstall();

        try {
            app(Importer::class)->importFile($zip, $this->ownDatabaseSection());
            $this->fail('The import went ahead.');
        } catch (TransferException $exception) {
            $this->assertStringContainsString('Nothing was imported', $exception->getMessage());
        }

        $this->assertSame($before, $this->stateOfInstall());
        $this->assertSame([], $this->store()->hashes(), 'the files written before the failure were removed');
        $this->assertFalse(app(InstallState::class)->isInstalled());
    }

    public function test_an_export_refuses_a_damaged_file_in_the_data_folder_and_leaves_nothing(): void
    {
        $this->makeTransferTables();
        $this->fillInstall();
        $files = $this->storeThreeFiles();
        $hash = array_key_first($files);

        file_put_contents($this->dataDirectory().DIRECTORY_SEPARATOR.self::STORE.DIRECTORY_SEPARATOR.$hash, 'changed on disk');

        [$exit, $output] = $this->artisanRun('anvil:export', ['--output' => $this->scratch().DIRECTORY_SEPARATOR.'refused.zip']);

        $this->assertSame(1, $exit, $output);
        $this->assertStringContainsString('no longer matches its checksum', $output);
        $this->assertFileDoesNotExist($this->scratch().DIRECTORY_SEPARATOR.'refused.zip');
    }

    public function test_a_backup_is_not_made_while_a_stored_file_is_damaged(): void
    {
        $this->useKeyFile();
        $this->makeTransferTables();
        $this->fillInstall();
        $files = $this->storeThreeFiles();

        file_put_contents($this->dataDirectory().DIRECTORY_SEPARATOR.self::STORE.DIRECTORY_SEPARATOR.array_key_last($files), 'changed on disk');

        [$exit, $output] = $this->artisanRun('anvil:backup');

        $this->assertSame(1, $exit, $output);
        $this->assertStringContainsString('no longer matches its checksum', $output);
        $this->assertSame([], $this->backupNames());
        $this->assertSame([], $this->workFilesLeft());
    }

    public function test_names_in_the_store_that_are_not_a_checksum_do_not_travel(): void
    {
        $this->makeTransferTables();
        $this->fillInstall();
        $files = $this->storeThreeFiles();

        $folder = $this->dataDirectory().DIRECTORY_SEPARATOR.self::STORE;
        file_put_contents($folder.DIRECTORY_SEPARATOR.'notes.txt', 'not a stored file');
        file_put_contents($folder.DIRECTORY_SEPARATOR.str_repeat('AB', 32), 'upper case is not a checksum name');
        file_put_contents($folder.DIRECTORY_SEPARATOR.array_key_first($files).'.copy', 'nor is a longer name');

        $entries = $this->zipEntries($this->exportInstall());

        $stored = array_values(array_filter(array_keys($entries), static fn (string $name): bool => str_starts_with($name, 'files/')));
        sort($stored);

        $this->assertSame(array_map(static fn (string $hash): string => 'files/'.self::STORE.'/'.$hash, array_keys($files)), $stored);
    }

    public function test_a_registered_store_with_no_files_writes_an_empty_list(): void
    {
        $this->makeTransferTables();
        $this->fillInstall();

        $zip = $this->exportInstall();
        $manifest = $this->manifestOf($this->zipEntries($zip));

        $this->assertSame([self::STORE => []], $manifest['stored_files']);

        $this->wipeInstall();
        $this->assertSame(0, $this->artisanRun('anvil:import', ['file' => $zip])[0]);
    }

    public function test_an_install_with_no_store_writes_what_version_1_wrote_apart_from_the_version(): void
    {
        config(['anvil.transfer.file_stores' => []]);
        $this->makeTransferTables();
        $this->fillInstall();

        $manifest = $this->manifestOf($this->zipEntries($this->exportInstall()));

        $this->assertSame(ExportFormat::VERSION, $manifest['format_version']);
        $this->assertSame(2, ExportFormat::VERSION);
        $this->assertSame(
            ['format', 'format_version', 'product', 'app_version', 'schema_fingerprint', 'schema_format', 'database_driver', 'created_at', 'migrations', 'tables', 'files'],
            array_keys($manifest)
        );
    }

    public function test_an_export_in_version_1_still_imports(): void
    {
        config(['anvil.transfer.file_stores' => []]);
        $this->makeTransferTables();
        $this->fillInstall();
        $rows = $this->snapshot();

        $zip = $this->asVersionOne($this->exportInstall());
        $this->wipeInstall();

        [$exit, $output] = $this->artisanRun('anvil:import', ['file' => $zip]);

        $this->assertSame(0, $exit, $output);
        $this->assertSame($rows, $this->snapshot());
    }

    public function test_a_backup_of_a_version_1_archive_still_restores(): void
    {
        config(['anvil.transfer.file_stores' => []]);
        $key = $this->useKeyFile();
        $this->makeTransferTables();
        $this->fillInstall();
        $rows = $this->snapshot();

        $backup = $this->sealArchive($this->asVersionOne($this->exportInstall()), $this->secretFromKeyFile($key));
        $keyCopy = $this->copyOut($key);
        $this->wipeInstall();

        [$exit, $output] = $this->artisanRun('anvil:backup:restore', ['file' => $backup, '--key-file' => $keyCopy]);

        $this->assertSame(0, $exit, $output);
        $this->assertSame($rows, $this->snapshot());
    }

    public function test_a_version_1_export_that_holds_stored_files_is_refused_as_damaged(): void
    {
        [$zip] = $this->exportedWithFiles();

        $spoiled = $this->rewriteZip($zip, function (array &$entries): void {
            $manifest = $this->manifestOf($entries);
            $manifest['format_version'] = 1;
            $this->putManifest($entries, $manifest);
        });

        $this->assertImportRefused($spoiled, 'a version 1 export never holds stored files');
    }

    /** The same export, its manifest saying version 1 (what an install before version 2 wrote). */
    private function asVersionOne(string $zip): string
    {
        return $this->rewriteZip($zip, function (array &$entries): void {
            $manifest = $this->manifestOf($entries);
            $this->assertArrayNotHasKey('stored_files', $manifest);
            $manifest['format_version'] = 1;
            $this->putManifest($entries, $manifest);
        });
    }

    private function assertImportRefused(string $zip, string $phrase): void
    {
        $before = $this->stateOfInstall();

        try {
            app(Importer::class)->importFile($zip, $this->ownDatabaseSection());
            $this->fail('The import went ahead.');
        } catch (TransferException $exception) {
            $this->assertStringContainsString($phrase, $exception->getMessage());
        }

        $this->assertSame($before, $this->stateOfInstall(), 'a refused import changed something');
        $this->assertFalse(app(InstallState::class)->isInstalled());
    }
}
