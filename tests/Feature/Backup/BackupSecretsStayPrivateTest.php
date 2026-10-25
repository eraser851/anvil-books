<?php

namespace Tests\Feature\Backup;

use Anvil\Platform\Backup\BackupKeyFile;
use App\Models\User;
use FilesystemIterator;
use Illuminate\Support\Facades\DB;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\MakesBackups;
use Tests\Support\MovesAnInstall;
use Tests\TestCase;

/**
 * The passphrase and the key are never written anywhere: not in what a command
 * prints, not in the application log, not in the run log, not in a backup's
 * header (or anywhere else in the file), not in the database, not on a page, and
 * not in any file in the data folder other than the key file itself.
 *
 * Each test runs a whole working day of backups: making, checking, restoring,
 * the page, and the failures (a wrong key, a damaged key, a short passphrase),
 * and then looks for the secret in everything that was produced.
 */
class BackupSecretsStayPrivateTest extends TestCase
{
    use MakesBackups;
    use MovesAnInstall;
    use RunsOnEngines;

    private string $logFile;

    protected function setUp(): void
    {
        parent::setUp();

        $this->logFile = $this->scratch().DIRECTORY_SEPARATOR.'application.log';

        // The log is written to a file this test can read, at the most talkative level.
        config([
            'logging.default' => 'secrets-test',
            'logging.channels.secrets-test' => ['driver' => 'single', 'path' => $this->logFile, 'level' => 'debug'],
        ]);
    }

    /**
     * Everything a day of backups produces, as text to search.
     *
     * @return array<string, string>
     */
    private function aDayOfBackups(string $keyArgument, ?string $secretFile): array
    {
        DB::table('users')->delete();
        $this->makeTransferTables();
        $this->fillInstall();

        // Keep both backups, so there is a first one to open and a second the page made.
        config(['anvil.backup.prune' => false]);

        $this->actingAs(User::query()->findOrFail(1));
        $texts = [];

        // A backup by command, one by the page, and the page itself.
        [$exit, $texts['backup command']] = $this->artisanRun('anvil:backup', ['--no-prune' => true]);
        $this->assertSame(0, $exit, $texts['backup command']);

        $this->travelTo(now()->addMinute());
        $this->post('/settings/backups')->assertRedirect(route('backups.show'));
        $texts['page after back up now'] = $this->get('/settings/backups')->assertOk()->getContent();

        $names = $this->backupNames();
        $this->assertCount(2, $names);
        $first = $this->backupsFolder().DIRECTORY_SEPARATOR.$names[0];

        // Verify, and the failures: a wrong key and a damaged key.
        [$exit, $texts['verify']] = $this->artisanRun('anvil:backup:verify', ['file' => $first]);
        $this->assertSame(0, $exit, $texts['verify']);

        $wrong = $this->scratch().DIRECTORY_SEPARATOR.'wrong.key';
        BackupKeyFile::create($wrong);
        [, $texts['wrong key']] = $this->artisanRun('anvil:backup:verify', ['file' => $first, '--key-file' => $wrong]);

        $damaged = $this->scratch().DIRECTORY_SEPARATOR.'damaged.key';
        file_put_contents($damaged, "anvil-backup-key:1:AAAA\n");
        [, $texts['damaged key']] = $this->artisanRun('anvil:backup:verify', ['file' => $first, '--key-file' => $damaged]);

        $short = $this->scratch().DIRECTORY_SEPARATOR.'short.txt';
        file_put_contents($short, 'short');
        [, $texts['short passphrase']] = $this->artisanRun('anvil:backup:verify', ['file' => $first, '--passphrase-file' => $short]);

        $changed = $this->changedCopy($first, fn (string $original): string => self::flipped($original, intdiv(strlen($original), 2)));
        [, $texts['damaged backup']] = $this->artisanRun('anvil:backup:verify', ['file' => $changed]);

        // A failed backup goes in the run log too.
        file_put_contents($this->dataDirectory().DIRECTORY_SEPARATOR.'settings.json', '{ damaged');
        [, $texts['failed backup']] = $this->artisanRun('anvil:backup');

        // The data folder as it is before the wipe empties it: the run log, the settings, the backups.
        foreach ($this->filesUnder($this->dataDirectory()) as $relative => $contents) {
            $texts['data folder before the wipe: '.$relative] = $contents;
        }

        // Restore into a new install, with the secret given the way a new computer would be given it.
        $copy = $this->copyOut($first);
        $secret = $secretFile === null ? null : $this->copyOut($secretFile, 'copy-of-the-secret');
        $this->wipeInstall();

        $arguments = ['file' => $copy];

        if ($secret !== null) {
            $arguments[$keyArgument] = $secret;
        }

        [$exit, $texts['restore']] = $this->artisanRun('anvil:backup:restore', $arguments);
        $this->assertSame(0, $exit, $texts['restore']);

        // Then the files: the application log, the run log, the data folder, the backups, the database.
        $texts['application log'] = is_file($this->logFile) ? (string) file_get_contents($this->logFile) : '';
        $texts['database'] = json_encode($this->snapshot() + ['sessions' => DB::table('sessions')->get()->all()], JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE) ?: '';

        foreach ($this->filesUnder($this->dataDirectory()) as $relative => $contents) {
            $texts['data folder after the restore: '.$relative] = $contents;
        }

        // (The first backup is gone with the wiped data folder; the copy is the same file.)
        foreach ([$copy] as $backup) {
            $bytes = (string) file_get_contents($backup);
            $texts['whole backup '.basename($backup)] = $bytes;
            $texts['header of '.basename($backup)] = substr($bytes, 0, 12 + 1024 + 72);
        }

        return $texts;
    }

    /**
     * Every file under a folder, as relative path => contents, apart from the key file itself.
     *
     * @return array<string, string>
     */
    private function filesUnder(string $folder): array
    {
        $files = [];
        $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($folder, FilesystemIterator::SKIP_DOTS));

        foreach ($items as $item) {
            $relative = str_replace('\\', '/', substr($item->getPathname(), strlen($folder) + 1));

            if ($item->isFile() && $relative !== 'backup.key') {
                $files[$relative] = (string) file_get_contents($item->getPathname());
            }
        }

        unset($items, $item);

        return $files;
    }

    /**
     * @param  array<string, string>  $needles  what to look for => a name for it in a failure message
     * @param  array<string, string>  $texts
     */
    private function assertNoneOf(array $needles, array $texts): void
    {
        $this->assertNotSame([], $texts);

        foreach ($texts as $where => $text) {
            foreach ($needles as $needle => $what) {
                $this->assertStringNotContainsString((string) $needle, $text, "the {$what} is in: {$where}");
            }
        }
    }

    public function test_a_key_file_is_never_written_anywhere_but_the_key_file(): void
    {
        $path = $this->useKeyFile();
        $key = BackupKeyFile::read($path);
        $line = trim(substr((string) file_get_contents($path), (int) strrpos((string) file_get_contents($path), "\n", -2)));

        $texts = $this->aDayOfBackups('--key-file', $path);

        $this->assertNoneOf([
            $key => 'raw key',
            base64_encode($key) => 'key in base64',
            bin2hex($key) => 'key in hex',
            rtrim(strtr(base64_encode($key), '+/', '-_'), '=') => 'key in url-safe base64',
            $line => 'key line',
            'anvil-backup-key:1:' => 'key file prefix',
        ], $texts);

        // The whole run is there to be searched: more than the commands' output.
        $this->assertArrayHasKey('application log', $texts);
        $this->assertArrayHasKey('data folder before the wipe: backup-runs.json', $texts);
        $this->assertStringContainsString('verified', $texts['data folder before the wipe: backup-runs.json']);
    }

    public function test_a_passphrase_is_never_written_anywhere(): void
    {
        $this->usePassphrase();
        $file = $this->scratch().DIRECTORY_SEPARATOR.'passphrase.txt';
        file_put_contents($file, self::BACKUP_PASSPHRASE."\n");

        // The restore is given the passphrase in a file, as a new computer would be.
        $texts = $this->aDayOfBackups('--passphrase-file', $file);

        $this->assertNoneOf([
            self::BACKUP_PASSPHRASE => 'passphrase',
            base64_encode(self::BACKUP_PASSPHRASE) => 'passphrase in base64',
            bin2hex(self::BACKUP_PASSPHRASE) => 'passphrase in hex',
            'correct horse battery' => 'start of the passphrase',
        ], $texts);

        $this->assertStringContainsString('verified', $texts['data folder before the wipe: backup-runs.json']);
    }

    public function test_a_header_has_the_same_few_fields_whatever_the_secret_is(): void
    {
        $this->usePassphrase();
        DB::table('users')->delete();
        $this->makeTransferTables();
        $this->fillInstall();

        $backup = $this->makeBackup();
        $bytes = (string) file_get_contents($backup->path);
        $header = json_decode(rtrim(substr($bytes, 12, 1024)), true, 8, JSON_THROW_ON_ERROR);

        $this->assertSame(['type', 'id', 'kdf', 'salt', 'opslimit', 'memlimit'], array_keys($header['key']));

        // A key identifier is a short hash of the wrapping key: not the key, and not the passphrase.
        $this->assertMatchesRegularExpression('/^[0-9a-f]{16}$/', $header['key']['id']);
        $this->assertStringNotContainsString($header['key']['id'], self::BACKUP_PASSPHRASE);
    }

    public function test_the_secret_is_not_in_the_exception_trace_of_a_refused_backup(): void
    {
        $this->usePassphrase();
        DB::table('users')->delete();
        $this->makeTransferTables();
        $this->fillInstall();
        file_put_contents($this->dataDirectory().DIRECTORY_SEPARATOR.'settings.json', '{ damaged');

        try {
            $this->makeBackup();
            $this->fail('the backup was not refused');
        } catch (\Throwable $exception) {
            // Stack traces of PHP list arguments by type only; make sure that holds here.
            $this->assertStringNotContainsString(self::BACKUP_PASSPHRASE, $exception->getMessage().$exception->getTraceAsString());
        }
    }
}
