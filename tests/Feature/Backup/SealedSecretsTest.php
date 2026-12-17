<?php

namespace Tests\Feature\Backup;

use Anvil\Platform\Backup\BackupOpener;
use Anvil\Platform\Backup\BackupService;
use Anvil\Platform\Backup\KeySource;
use Anvil\Platform\Backup\SealedSecrets;
use Anvil\Platform\InstallState;
use Anvil\Platform\Transfer\Exporter;
use Anvil\Platform\Transfer\ExportFormat;
use Anvil\Platform\Transfer\Importer;
use Anvil\Platform\Transfer\TransferException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\MakesBackups;
use Tests\Support\MovesAnInstall;
use Tests\Support\RecordingSecretKeeper;
use Tests\TestCase;

/**
 * The "secrets" entry of a backup: named byte strings an application keeps
 * (Keep's wrapped vault key, say) that travel inside the backup's own
 * encryption, come back to the application through its keeper on a restore,
 * and are never in an export.
 *
 * Books keeps none, so these tests register a keeper that exists only in the
 * tests (RecordingSecretKeeper).
 */
class SealedSecretsTest extends TestCase
{
    use MakesBackups;
    use MovesAnInstall;
    use RunsOnEngines;

    /** 32 bytes like a key: every byte value that could trip text handling is in it. */
    private const SECRET = "\x00\xffvault-key\x00\r\n\"\\/\x80\xc3(\xe2\x82\xacend\x01\x02\x03\x04\x05\x06\x07";

    protected function setUp(): void
    {
        parent::setUp();

        RecordingSecretKeeper::reset();
    }

    protected function tearDown(): void
    {
        RecordingSecretKeeper::reset();

        parent::tearDown();
    }

    private function keepTheSecret(?string $secret = self::SECRET): void
    {
        config(['anvil.backup_secrets' => ['vault_key' => RecordingSecretKeeper::class]]);
        RecordingSecretKeeper::$give = $secret;
    }

    /**
     * A filled install backed up with a key file; the backup and a copy of the key are kept out
     * of the data folder, which the wipe empties.
     *
     * @return array{backup: string, key: string, rows: array}
     */
    private function backedUp(): array
    {
        $key = $this->useKeyFile();
        $this->makeTransferTables();
        $this->fillInstall();
        $rows = $this->snapshot();

        [$exit, $output] = $this->artisanRun('anvil:backup');
        $this->assertSame(0, $exit, $output);

        return [
            'backup' => $this->copyOut($this->backupsFolder().DIRECTORY_SEPARATOR.$this->backupNames()[0]),
            'key' => $this->copyOut($key),
            'rows' => $rows,
        ];
    }

    /** The archive inside a backup, decrypted, as entry name => contents. @return array<string, string> */
    private function archiveInside(string $backup, string $key): array
    {
        $opener = new BackupOpener;
        $block = $opener->inspect($backup);
        $dataKey = $opener->unlock($block, $this->secretFromKeyFile($key));
        $archive = $this->scratch().DIRECTORY_SEPARATOR.'inside-'.bin2hex(random_bytes(4)).'.zip';
        $opener->decryptTo($block, $dataKey, $archive);

        return $this->zipEntries($archive);
    }

    /**
     * What a refused restore must leave as it was: every table, the state tables, every file in the data
     * folder (without the empty lock file every restore attempt makes first).
     *
     * @return array<string, mixed>
     */
    private function installState(): array
    {
        $state = $this->stateOfInstall();
        unset($state['files']['backups/.anvil-backup.lock']);

        return $state;
    }

    // A backup with a secret -------------------------------------------------------------------------

    public function test_a_secret_goes_into_the_backup_sealed_and_comes_back_to_its_keeper_on_a_restore_into_an_empty_install(): void
    {
        $this->keepTheSecret();
        $before = $this->backedUp();
        $this->assertSame(1, RecordingSecretKeeper::$asked, 'the backup asks the keeper once');

        // Sealed: neither the bytes nor their base64 are anywhere in the file.
        $sealed = (string) file_get_contents($before['backup']);
        $this->assertStringNotContainsString(self::SECRET, $sealed);
        $this->assertStringNotContainsString(base64_encode(self::SECRET), $sealed);
        $this->assertStringNotContainsString('vault_key', $sealed);

        // Inside: format version 3, the entry with its checksum in the manifest.
        $inside = $this->archiveInside($before['backup'], $before['key']);
        $manifest = $this->manifestOf($inside);
        $this->assertSame(ExportFormat::SECRETS_VERSION, $manifest['format_version']);
        $this->assertSame('{"vault_key":"'.base64_encode(self::SECRET).'"}'."\n", $inside[ExportFormat::SECRETS]);
        $this->assertSame(hash('sha256', $inside[ExportFormat::SECRETS]), $manifest['files'][ExportFormat::SECRETS]);

        // The check of a backup names the secret and never shows it.
        $verified = app(BackupService::class)->verify($before['backup'], $this->secretFromKeyFile($before['key']));
        $this->assertSame(['vault_key'], $verified->secrets);

        // A new, empty install with the same keeper.
        $this->wipeInstall();
        RecordingSecretKeeper::reset();
        $this->keepTheSecret(null);

        [$exit, $output] = $this->artisanRun('anvil:backup:restore', ['file' => $before['backup'], '--key-file' => $before['key']]);

        $this->assertSame(0, $exit, $output);
        $this->assertSame($before['rows'], $this->snapshot());
        $this->assertTrue(app(InstallState::class)->isInstalled());
        $this->assertStringNotContainsString(self::SECRET, $output);
        $this->assertStringNotContainsString(base64_encode(self::SECRET), $output);

        // Handed over once, byte for byte, inside the import's transaction, with every row already in place.
        $this->assertCount(1, RecordingSecretKeeper::$received);
        $received = RecordingSecretKeeper::$received[0];
        $this->assertSame(bin2hex(self::SECRET), bin2hex((string) $received['secret']));
        $this->assertSame(DB::connection()->getName(), $received['connection']);
        $this->assertGreaterThanOrEqual(1, $received['transaction_level']);
        $this->assertSame(3, $received['users']);

        // No decrypted archive, no half-made file is left, and the secret is in no file of the data folder.
        $this->assertSame([], $this->workFilesLeft());
        foreach (array_keys($this->dataFolderFiles()) as $file) {
            $contents = (string) file_get_contents($this->dataDirectory().DIRECTORY_SEPARATOR.$file);
            $this->assertStringNotContainsString(base64_encode(self::SECRET), $contents, $file);
            $this->assertStringNotContainsString(self::SECRET, $contents, $file);
        }
    }

    public function test_a_file_the_keeper_writes_during_the_restore_stays(): void
    {
        $this->keepTheSecret();
        $before = $this->backedUp();

        $this->wipeInstall();
        RecordingSecretKeeper::$writeFile = $this->dataDirectory().DIRECTORY_SEPARATOR.'vault'.DIRECTORY_SEPARATOR.'key.txt';

        [$exit, $output] = $this->artisanRun('anvil:backup:restore', ['file' => $before['backup'], '--key-file' => $before['key']]);

        $this->assertSame(0, $exit, $output);
        $this->assertSame('restored '.bin2hex(self::SECRET)."\n", file_get_contents(RecordingSecretKeeper::$writeFile));
    }

    // Without a secret -------------------------------------------------------------------------------

    public function test_a_backup_without_secrets_is_the_same_archive_as_before_and_its_keeper_gets_null(): void
    {
        // No keeper at all: what this version wrote before the secrets entry existed.
        $plain = $this->backedUp();
        $plainInside = $this->archiveInside($plain['backup'], $plain['key']);

        // The same install again, with a keeper that has nothing to carry yet.
        $this->migrateFreshOnTheSelectedEngine();
        $this->clearDataFolder(['install.json']);
        $this->keepTheSecret(null);
        $empty = $this->backedUp();
        $emptyInside = $this->archiveInside($empty['backup'], $empty['key']);

        $this->assertSame(1, RecordingSecretKeeper::$asked);

        foreach ([$plainInside, $emptyInside] as $inside) {
            $manifest = $this->manifestOf($inside);
            $this->assertSame(2, $manifest['format_version']);
            $this->assertArrayNotHasKey(ExportFormat::SECRETS, $inside);
            $this->assertArrayNotHasKey(ExportFormat::SECRETS, $manifest['files']);
        }

        // The same entries, and the same manifest but for the moment it was made and the users' file
        // (the test's password hashes are made again, with new salts, for each fill).
        $this->assertSame(array_keys($plainInside), array_keys($emptyInside));
        $withoutTime = static function (array $manifest): array {
            unset($manifest['created_at'], $manifest['files']['tables/users.jsonl']);

            return $manifest;
        };
        $this->assertSame($withoutTime($this->manifestOf($plainInside)), $withoutTime($this->manifestOf($emptyInside)));

        $verified = app(BackupService::class)->verify($empty['backup'], $this->secretFromKeyFile($empty['key']));
        $this->assertSame([], $verified->secrets);

        // Restored where a keeper is registered: the restore goes ahead and the keeper hears "none".
        $this->wipeInstall();
        [$exit, $output] = $this->artisanRun('anvil:backup:restore', ['file' => $empty['backup'], '--key-file' => $empty['key']]);

        $this->assertSame(0, $exit, $output);
        $this->assertSame($empty['rows'], $this->snapshot());
        $this->assertCount(1, RecordingSecretKeeper::$received);
        $this->assertNull(RecordingSecretKeeper::$received[0]['secret']);
    }

    public function test_a_backup_made_before_the_application_kept_a_secret_still_restores(): void
    {
        // The backup is made by an install with no keeper, as every backup before this change was.
        $old = $this->backedUp();
        $this->assertSame(0, RecordingSecretKeeper::$asked);

        $this->wipeInstall();
        $this->keepTheSecret();

        [$exit, $output] = $this->artisanRun('anvil:backup:restore', ['file' => $old['backup'], '--key-file' => $old['key']]);

        $this->assertSame(0, $exit, $output);
        $this->assertSame($old['rows'], $this->snapshot());
        $this->assertSame([null], array_column(RecordingSecretKeeper::$received, 'secret'));
    }

    public function test_an_install_with_no_keeper_restores_a_backup_without_secrets_as_before(): void
    {
        $old = $this->backedUp();
        $this->wipeInstall();

        [$exit, $output] = $this->artisanRun('anvil:backup:restore', ['file' => $old['backup'], '--key-file' => $old['key']]);

        $this->assertSame(0, $exit, $output);
        $this->assertSame($old['rows'], $this->snapshot());
        $this->assertSame([], RecordingSecretKeeper::$received);
    }

    // Refusals that change nothing ---------------------------------------------------------------------

    public function test_a_backup_with_a_secret_this_install_keeps_no_keeper_for_is_refused_before_anything_changes(): void
    {
        $this->keepTheSecret();
        $before = $this->backedUp();

        $this->wipeInstall();
        config(['anvil.backup_secrets' => []]);
        $state = $this->installState();

        [$exit, $output] = $this->artisanRun('anvil:backup:restore', ['file' => $before['backup'], '--key-file' => $before['key']]);

        $this->assertNotSame(0, $exit);
        $this->assertStringContainsString('holds a secret of a kind ("vault_key")', $output);
        $this->assertStringContainsString('nothing was restored', $output);
        $this->assertSame($state, $this->installState());
        $this->assertFalse(app(InstallState::class)->isInstalled());
        $this->assertSame([], $this->workFilesLeft());
    }

    public function test_a_keeper_that_fails_undoes_the_whole_restore_and_the_file_it_wrote(): void
    {
        $this->keepTheSecret();
        $before = $this->backedUp();

        $this->wipeInstall();
        $state = $this->installState();
        RecordingSecretKeeper::$writeFile = $this->dataDirectory().DIRECTORY_SEPARATOR.'vault'.DIRECTORY_SEPARATOR.'key.txt';
        RecordingSecretKeeper::$failWith = new TransferException('The vault key could not be kept, so nothing was restored.');

        [$exit, $output] = $this->artisanRun('anvil:backup:restore', ['file' => $before['backup'], '--key-file' => $before['key']]);

        $this->assertNotSame(0, $exit);
        $this->assertStringContainsString('The vault key could not be kept', $output);
        $this->assertCount(1, RecordingSecretKeeper::$received, 'the keeper was reached');
        $this->assertFileDoesNotExist(RecordingSecretKeeper::$writeFile);
        $this->assertDirectoryDoesNotExist(dirname(RecordingSecretKeeper::$writeFile));
        $this->assertSame($state, $this->installState());
        $this->assertFalse(app(InstallState::class)->isInstalled());
    }

    /**
     * Archives a backup could hold, each with its secrets entry changed in a way that keeps the manifest's
     * checksum honest, so the only thing wrong is the entry itself: sealed with the right key, they open
     * and pass every other check.
     *
     * @return array<string, array{0: string|null, 1: string}>
     */
    public static function damagedEntries(): array
    {
        $good = base64_encode(self::SECRET);

        return [
            'not JSON' => ['{"vault_key":', 'not valid JSON'],
            'a list, not names' => ['["'.$good.'"]'."\n", 'not a list of secrets by name'],
            'empty' => ['{}'."\n", 'not a list of secrets by name'],
            'a name that cannot be one' => ['{"Vault Key":"'.$good.'"}'."\n", 'a name that cannot be one'],
            'a name that leaves the folder' => ['{"../key":"'.$good.'"}'."\n", 'a name that cannot be one'],
            'not base64' => ['{"vault_key":"not base64!"}'."\n", 'is not base64'],
            'base64 without its padding' => ['{"vault_key":"'.rtrim(base64_encode(str_repeat('k', 32)), '=').'"}'."\n", 'is not base64'],
            'a number, not bytes' => ['{"vault_key":12}'."\n", 'is not base64'],
            'an empty secret' => ['{"vault_key":""}'."\n", 'empty or larger'],
            'too large a secret' => ['{"vault_key":"'.base64_encode(str_repeat('k', SealedSecrets::MAX_SECRET_BYTES + 1)).'"}'."\n", 'empty or larger'],
            'too many secrets' => [json_encode((object) array_combine(array_map(static fn (int $i): string => 's'.str_pad((string) $i, 2, '0', STR_PAD_LEFT), range(1, SealedSecrets::MAX_SECRETS + 1)), array_fill(0, SealedSecrets::MAX_SECRETS + 1, $good)))."\n", 'more secrets than a backup carries'],
            'names out of order' => ['{"zeta":"'.$good.'","vault_key":"'.$good.'"}'."\n", 'not written the way a backup writes it'],
            'spaces added' => ['{ "vault_key": "'.$good.'" }'."\n", 'not written the way a backup writes it'],
            'the same name twice' => ['{"vault_key":"'.$good.'","vault_key":"'.$good.'"}'."\n", 'not written the way a backup writes it'],
            'nested' => ['{"vault_key":{"a":"b"}}'."\n", 'not valid JSON'],
            // Stopped as it is read, at the entry's limit, before it is parsed.
            'too large an entry' => [str_repeat(' ', SealedSecrets::MAX_ENTRY_BYTES + 1), 'The file "data/secrets.json" in this export is larger than it should be'],
        ];
    }

    #[DataProvider('damagedEntries')]
    public function test_a_damaged_secrets_entry_is_refused_and_nothing_is_restored(string $entry, string $expected): void
    {
        $this->useKeyFile();
        $key = $this->copyOut(app(KeySource::class)->defaultKeyFilePath());
        $this->makeTransferTables();
        $this->fillInstall();
        $this->keepTheSecret();
        $archive = app(Exporter::class)->export($this->scratch().DIRECTORY_SEPARATOR.'inside.zip', null, ['vault_key' => self::SECRET])->path;

        $changed = $this->rewriteZip($archive, function (array &$entries) use ($entry): void {
            $this->replaceFile($entries, ExportFormat::SECRETS, $entry);
        });
        $backup = $this->sealArchive($changed, $this->secretFromKeyFile($key));

        $this->wipeInstall();
        $state = $this->installState();

        [$exit, $output] = $this->artisanRun('anvil:backup:restore', ['file' => $backup, '--key-file' => $key]);

        $this->assertNotSame(0, $exit);
        $this->assertStringContainsString($expected, $output);

        if (! str_starts_with($expected, 'The file')) {
            $this->assertStringContainsString('The secrets in this backup (data/secrets.json) are damaged', $output);
            $this->assertStringContainsString('nothing was restored', $output);
        }

        $this->assertSame([], RecordingSecretKeeper::$received, 'the keeper never hears of a damaged entry');
        $this->assertSame($state, $this->installState());
        $this->assertFalse(app(InstallState::class)->isInstalled());
        $this->assertSame([], $this->workFilesLeft());
    }

    public function test_a_secrets_entry_that_does_not_match_its_checksum_or_is_missing_is_refused(): void
    {
        $this->useKeyFile();
        $key = $this->copyOut(app(KeySource::class)->defaultKeyFilePath());
        $this->makeTransferTables();
        $this->fillInstall();
        $this->keepTheSecret();
        $archive = app(Exporter::class)->export($this->scratch().DIRECTORY_SEPARATOR.'inside.zip', null, ['vault_key' => self::SECRET])->path;

        // Another key put in place of the real one, the manifest left as it was.
        $swapped = $this->rewriteZip($archive, function (array &$entries): void {
            $entries[ExportFormat::SECRETS] = '{"vault_key":"'.base64_encode(str_repeat('A', 32)).'"}'."\n";
        });
        // The entry taken out (version 3 without its secrets).
        $missing = $this->rewriteZip($archive, function (array &$entries): void {
            $this->replaceFile($entries, ExportFormat::SECRETS, null);
        });
        // The entry put into a version 2 archive.
        $smuggled = $this->rewriteZip($archive, function (array &$entries): void {
            $manifest = $this->manifestOf($entries);
            $manifest['format_version'] = 2;
            $this->putManifest($entries, $manifest);
        });

        $this->wipeInstall();
        $state = $this->installState();

        foreach ([
            [$swapped, 'does not match its checksum'],
            [$missing, 'a version 3 archive always holds secrets'],
            [$smuggled, 'a version 2 export never holds secrets'],
        ] as [$zip, $expected]) {
            [$exit, $output] = $this->artisanRun('anvil:backup:restore', ['file' => $this->sealArchive($zip, $this->secretFromKeyFile($key)), '--key-file' => $key]);

            $this->assertNotSame(0, $exit, $expected);
            $this->assertStringContainsString($expected, $output);
            $this->assertSame($state, $this->installState(), $expected);
        }

        $this->assertSame([], RecordingSecretKeeper::$received);
    }

    public function test_a_changed_byte_in_the_sealed_backup_is_refused_before_any_secret_is_read(): void
    {
        $this->keepTheSecret();
        $before = $this->backedUp();
        $size = filesize($before['backup']);

        $this->wipeInstall();
        $state = $this->installState();

        // A byte near the end, inside the sealed archive, with the header's checksum made to match it again.
        $changed = $this->changedCopy($before['backup'], function (string $bytes) use ($size): string {
            $bytes = self::flipped($bytes, $size - 40);
            $header = (int) unpack('N', substr($bytes, 8, 4))[1];
            $start = 12 + $header + 72;
            $json = rtrim(substr($bytes, 12, $header));
            $json = (string) preg_replace('/"payload_sha256":"[0-9a-f]{64}"/', '"payload_sha256":"'.hash('sha256', substr($bytes, $start)).'"', $json);

            return substr($bytes, 0, 12).str_pad($json, $header, ' ').substr($bytes, 12 + $header);
        });

        [$exit, $output] = $this->artisanRun('anvil:backup:restore', ['file' => $changed, '--key-file' => $before['key']]);

        $this->assertNotSame(0, $exit, $output);
        $this->assertSame([], RecordingSecretKeeper::$received);
        $this->assertSame($state, $this->installState());
    }

    // Never in an export -----------------------------------------------------------------------------------

    public function test_an_export_never_holds_a_secret_even_when_a_keeper_has_one(): void
    {
        $this->keepTheSecret();
        $this->makeTransferTables();
        $this->fillInstall();

        // The command, and the page in the app.
        [$exit, $output] = $this->artisanRun('anvil:export', ['--output' => $this->scratch().DIRECTORY_SEPARATOR.'by-command.zip']);
        $this->assertSame(0, $exit, $output);
        $files = [$this->scratch().DIRECTORY_SEPARATOR.'by-command.zip', $this->exportInstall()];

        foreach ($files as $zip) {
            $bytes = (string) file_get_contents($zip);
            $entries = $this->zipEntries($zip);
            $manifest = $this->manifestOf($entries);

            $this->assertSame(2, $manifest['format_version']);
            $this->assertArrayNotHasKey(ExportFormat::SECRETS, $entries);
            $this->assertArrayNotHasKey(ExportFormat::SECRETS, $manifest['files']);
            $this->assertStringNotContainsString(self::SECRET, $bytes);
            $this->assertStringNotContainsString(base64_encode(self::SECRET), $bytes);
            $this->assertStringNotContainsString('vault_key', $bytes);
        }

        $this->assertSame(0, RecordingSecretKeeper::$asked, 'an export never asks a keeper');
    }

    public function test_the_export_page_in_the_app_never_holds_a_secret(): void
    {
        $this->keepTheSecret();
        $this->makeTransferTables();
        $this->fillInstall();

        // The person the test starts with may use the page (as Tests\Concerns\ActsAsTheOwner does).
        $person = (string) $this->signedInUser()->getAuthIdentifier();
        Gate::before(static fn (Authenticatable $user, string $ability): ?bool => $ability === 'manage-export' && (string) $user->getAuthIdentifier() === $person ? true : null);

        $response = $this->post(route('export.download'))->assertOk();
        $this->assertInstanceOf(BinaryFileResponse::class, $response->baseResponse);

        ob_start();
        $response->baseResponse->sendContent();
        $bytes = (string) ob_get_clean();

        $this->assertStringStartsWith("PK\x03\x04", $bytes);
        $this->assertStringNotContainsString('data/secrets.json', $bytes);
        $this->assertStringNotContainsString(base64_encode(self::SECRET), $bytes);
        $this->assertSame(0, RecordingSecretKeeper::$asked);
    }

    public function test_an_import_refuses_an_archive_that_carries_secrets_and_changes_nothing(): void
    {
        $this->makeTransferTables();
        $this->fillInstall();
        $this->keepTheSecret();
        $archive = app(Exporter::class)->export($this->scratch().DIRECTORY_SEPARATOR.'inside.zip', null, ['vault_key' => self::SECRET])->path;

        $this->wipeInstall();
        $state = $this->stateOfInstall();

        try {
            app(Importer::class)->importFile($archive, $this->ownDatabaseSection());
            $this->fail('An archive with secrets was imported as an export.');
        } catch (TransferException $exception) {
            $this->assertStringContainsString('format version 3', $exception->getMessage());
            $this->assertStringContainsString('reads only versions 1 and 2', $exception->getMessage());
        }

        [$exit, $output] = $this->artisanRun('anvil:import', ['file' => $archive]);
        $this->assertNotSame(0, $exit);
        $this->assertStringContainsString('format version 3', $output);

        $this->assertSame($state, $this->stateOfInstall());
        $this->assertSame([], RecordingSecretKeeper::$received);
    }

    // What an application gets wrong ----------------------------------------------------------------------

    public function test_a_keeper_that_gives_something_that_is_not_a_secret_stops_the_backup_and_it_is_recorded(): void
    {
        $this->useKeyFile();
        $this->makeTransferTables();
        $this->fillInstall();

        foreach (['', str_repeat('k', SealedSecrets::MAX_SECRET_BYTES + 1)] as $bad) {
            $this->keepTheSecret($bad);

            [$exit, $output] = $this->artisanRun('anvil:backup');

            $this->assertNotSame(0, $exit);
            $this->assertStringContainsString('unexpected error (LogicException)', $output);
        }

        $this->assertSame([], $this->backupNames());
        $this->assertSame([], $this->workFilesLeft());
    }

    public function test_a_keeper_that_is_not_one_or_a_name_that_cannot_be_one_is_a_mistake_of_the_application(): void
    {
        config(['anvil.backup_secrets' => ['vault_key' => \stdClass::class]]);
        $this->assertThrowsLogic(static fn () => SealedSecrets::keepers());

        config(['anvil.backup_secrets' => ['Vault' => RecordingSecretKeeper::class]]);
        $this->assertThrowsLogic(static fn () => SealedSecrets::keepers());

        config(['anvil.backup_secrets' => 'vault_key']);
        $this->assertThrowsLogic(static fn () => SealedSecrets::keepers());

        config(['anvil.backup_secrets' => null]);
        $this->assertSame([], SealedSecrets::keepers());

        config(['anvil.backup_secrets' => ['b_key' => RecordingSecretKeeper::class, 'a_key' => RecordingSecretKeeper::class]]);
        $this->assertSame(['a_key', 'b_key'], array_keys(SealedSecrets::keepers()));
    }

    public function test_books_keeps_no_secret(): void
    {
        $this->assertSame([], config('anvil.backup_secrets'));
        $this->assertSame([], SealedSecrets::keepers());
        $this->assertSame([], SealedSecrets::gather());
    }

    private function assertThrowsLogic(callable $call): void
    {
        try {
            $call();
            $this->fail('No LogicException was thrown.');
        } catch (\LogicException) {
            $this->addToAssertionCount(1);
        }
    }
}
