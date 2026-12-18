<?php

namespace Tests\Feature\Backup;

use Anvil\Platform\Backup\KeySource;
use Anvil\Platform\Branding;
use Anvil\Platform\InstallState;
use Anvil\Platform\SettingsStore;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\MakesBackups;
use Tests\Support\MovesAnInstall;
use Tests\TestCase;

/**
 * Back up, wipe, restore: the install that comes out is the install that went
 * in. Runs on whichever engine ANVIL_TEST_DB selects, with the same two
 * test-only tables as the export tests, so what is proven holds for any table
 * a migration adds later.
 */
class BackupRoundTripTest extends TestCase
{
    use MakesBackups;
    use MovesAnInstall;
    use RunsOnEngines;

    /**
     * Fill the install, back it up, and keep what a restore must bring back.
     *
     * @return array{rows: array, accent: string, logo: string, settings: array, backup: string}
     */
    private function backedUp(): array
    {
        $this->makeTransferTables();
        $this->fillInstall();

        $branding = app(Branding::class);

        $before = [
            'rows' => $this->snapshot(),
            'accent' => (string) file_get_contents($branding->path()),
            'logo' => (string) file_get_contents($branding->logoPath()),
            'settings' => app(SettingsStore::class)->read(),
        ];

        $this->assertSame([3, 4, 10], [count($before['rows']['users']), count($before['rows']['zz_test_accounts']), count($before['rows']['aa_test_entries'])]);

        [$exit, $output] = $this->artisanRun('anvil:backup');
        $this->assertSame(0, $exit, $output);

        $names = $this->backupNames();
        $this->assertCount(1, $names);

        // Out of the data folder, which the wipe empties: the file is what survives a lost computer.
        $before['backup'] = $this->copyOut($this->backupsFolder().DIRECTORY_SEPARATOR.$names[0]);

        return $before;
    }

    /** @param  array{rows: array, accent: string, logo: string, settings: array, backup: string}  $before */
    private function assertRestoredInFull(array $before): void
    {
        // Every row of every table, compared as text, in primary key order.
        $this->assertSame($before['rows'], $this->snapshot());

        // The data files, byte for byte.
        $branding = app(Branding::class);
        $this->assertSame($before['accent'], file_get_contents($branding->path()));
        $this->assertSame($before['logo'], file_get_contents($branding->logoPath()));

        // The settings: this install's own database section, and the business and chart of the backup.
        $saved = app(SettingsStore::class)->read();
        $this->assertSame($this->ownDatabaseSection(), $saved['database']);
        $this->assertSame($before['settings']['business'], $saved['business']);
        $this->assertSame($before['settings']['chart_of_accounts'], $saved['chart_of_accounts']);
        $this->assertSame('America/Chicago', $saved['timezone'], 'a restore keeps the time zone the backup carries');

        $this->assertTrue(app(InstallState::class)->isInstalled());

        // Nothing is left lying around: no decrypted archive, no half-made file.
        $this->assertSame([], $this->workFilesLeft());
        $this->assertSame([], glob($this->dataDirectory().DIRECTORY_SEPARATOR.'.*.tmp') ?: []);
    }

    public function test_every_row_and_file_comes_back_after_a_backup_a_wipe_and_a_restore_with_a_key_file(): void
    {
        $key = $this->useKeyFile();
        $before = $this->backedUp();
        $keyCopy = $this->copyOut($key);

        $this->wipeInstall();

        // The new install is empty, and not yet installed.
        $this->assertSame([], array_filter(array_map('count', $this->snapshot())), 'every table is empty');
        $this->assertFalse(app(InstallState::class)->isInstalled());
        $this->assertFileDoesNotExist(app(Branding::class)->logoPath());

        [$exit, $output] = $this->artisanRun('anvil:backup:restore', ['file' => $before['backup'], '--key-file' => $keyCopy]);

        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('Restored 17 rows into '.$this->exportedTableCount().' tables.', $output);
        $this->assertStringContainsString('Sign in with an account from the install it came from.', $output);
        $this->assertRestoredInFull($before);
    }

    public function test_the_same_with_a_passphrase_that_is_set_for_the_install(): void
    {
        $this->usePassphrase();
        $before = $this->backedUp();

        $this->wipeInstall();

        // The passphrase is in the environment of the new install too: nothing to give.
        [$exit, $output] = $this->artisanRun('anvil:backup:restore', ['file' => $before['backup']]);

        $this->assertSame(0, $exit, $output);
        $this->assertRestoredInFull($before);
    }

    public function test_the_same_with_a_passphrase_in_a_file_on_a_new_computer(): void
    {
        $this->usePassphrase();
        $before = $this->backedUp();

        // A new computer: nothing is set.
        config(['anvil.backup.passphrase' => null]);
        $this->wipeInstall();

        $phraseFile = $this->scratch().DIRECTORY_SEPARATOR.'phrase.txt';
        file_put_contents($phraseFile, self::BACKUP_PASSPHRASE."\n");

        [$exit, $output] = $this->artisanRun('anvil:backup:restore', ['file' => $before['backup'], '--passphrase-file' => $phraseFile]);

        $this->assertSame(0, $exit, $output);
        $this->assertRestoredInFull($before);
    }

    public function test_the_passphrase_can_be_typed_when_nothing_gives_it(): void
    {
        $this->usePassphrase();
        $before = $this->backedUp();

        config(['anvil.backup.passphrase' => null]);
        $this->wipeInstall();

        $this->artisan('anvil:backup:restore', ['file' => $before['backup']])
            ->expectsQuestion('The passphrase this backup was made with (what you type is not shown)', self::BACKUP_PASSPHRASE)
            ->expectsOutputToContain('Restored 17 rows into '.$this->exportedTableCount().' tables.')
            ->assertExitCode(0);

        $this->assertRestoredInFull($before);
    }

    public function test_the_command_uses_the_key_the_install_is_set_up_with_when_it_fits_the_backup(): void
    {
        $this->useKeyFile();
        $before = $this->backedUp();

        // The wipe empties the data folder, key file included; a key file named by the environment survives it.
        $named = $this->copyOut(app(KeySource::class)->defaultKeyFilePath(), 'named.key');
        config(['anvil.backup.key_file' => $named]);
        $this->wipeInstall();

        [$exit, $output] = $this->artisanRun('anvil:backup:restore', ['file' => $before['backup']]);

        $this->assertSame(0, $exit, $output);
        $this->assertRestoredInFull($before);
    }

    public function test_accounts_from_the_backup_can_sign_in_after_the_restore(): void
    {
        $this->useKeyFile();
        $before = $this->backedUp();
        $keyCopy = $this->copyOut(app(KeySource::class)->defaultKeyFilePath());
        $this->wipeInstall();

        $this->artisanRun('anvil:backup:restore', ['file' => $before['backup'], '--key-file' => $keyCopy]);

        auth()->logout();
        $this->post('/login', ['email' => 'zoe@example.test', 'password' => 'Known password one'])->assertRedirect(route('home'));
        $this->assertAuthenticated();
        $this->assertTrue(Hash::check('Known password three', (string) DB::table('users')->where('id', 7)->value('password')));
    }

    public function test_text_that_looks_like_numbers_and_bytes_that_are_not_text_survive(): void
    {
        $this->useKeyFile();
        $this->makeTransferTables();
        $this->fillInstall();

        $bytes = "\xff\xfe\x00\x80binary\xc3";
        DB::table('zz_test_accounts')->where('id', 2)->update(['stamp' => $bytes]);
        $rows = $this->snapshot();

        $this->artisanRun('anvil:backup');
        $backup = $this->copyOut($this->backupsFolder().DIRECTORY_SEPARATOR.$this->backupNames()[0]);
        $key = $this->copyOut(app(KeySource::class)->defaultKeyFilePath());

        $this->wipeInstall();
        [$exit, $output] = $this->artisanRun('anvil:backup:restore', ['file' => $backup, '--key-file' => $key]);

        $this->assertSame(0, $exit, $output);
        $this->assertSame($rows, $this->snapshot());
        $this->assertSame(bin2hex($bytes), bin2hex((string) DB::table('zz_test_accounts')->where('id', 2)->value('stamp')));
        $this->assertSame(['0012', '1.50', ' 12 ', '1e3', '+7', '-0', '', 'null', '(none)', '0x1A'], DB::table('aa_test_entries')->orderBy('id')->pluck('reference')->all());
    }

    public function test_the_state_of_one_install_is_not_carried_over(): void
    {
        $keyCopy = $this->copyOut($this->useKeyFile());
        $before = $this->backedUp();

        // The sessions and cache tables were filled before the backup.
        $this->assertSame(1, DB::table('sessions')->count());

        $this->wipeInstall();
        [$exit, $output] = $this->artisanRun('anvil:backup:restore', ['file' => $before['backup'], '--key-file' => $keyCopy]);

        $this->assertSame(0, $exit, $output);
        $this->assertSame(0, DB::table('sessions')->count());
        $this->assertSame(0, DB::table('cache')->count());

        // Nor the key, nor the backups, nor the database password of the install the backup came from.
        $this->assertFileDoesNotExist(app(KeySource::class)->defaultKeyFilePath());
        $this->assertSame([], $this->backupNames());
        $this->assertStringNotContainsString(self::SOURCE_DATABASE_PASSWORD, (string) file_get_contents($this->dataDirectory().DIRECTORY_SEPARATOR.'settings.json'));
    }

    public function test_a_restored_install_can_make_its_next_backup(): void
    {
        $key = $this->useKeyFile();
        $before = $this->backedUp();
        $keyCopy = $this->copyOut($key);

        $this->wipeInstall();
        $this->artisanRun('anvil:backup:restore', ['file' => $before['backup'], '--key-file' => $keyCopy]);

        // Its own key file is gone with the wiped folder; a new one is made, and a backup follows.
        $this->assertSame(0, $this->artisanRun('anvil:backup:key')[0]);
        [$exit, $output] = $this->artisanRun('anvil:backup');

        $this->assertSame(0, $exit, $output);
        $this->assertCount(1, $this->backupNames());
    }
}
