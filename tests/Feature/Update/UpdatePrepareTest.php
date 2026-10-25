<?php

namespace Tests\Feature\Update;

use Anvil\Platform\Backup\BackupKeyFile;
use Anvil\Platform\Backup\KeySource;
use Anvil\Platform\InstallState;
use Anvil\Platform\Update\UpdateException;
use Anvil\Platform\Update\UpdateService;
use Anvil\Platform\Update\UpdateSignature;
use Anvil\Platform\Update\UpdateState;
use Anvil\Platform\Update\UpdateTarget;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\MakesBackups;
use Tests\Support\MakesUpdates;
use Tests\Support\MovesAnInstall;
use Tests\TestCase;

/**
 * Preparing an update: every check before anything changes, and the one change
 * it makes when they all pass (the new version unpacked beside the program
 * folder, and the record). A refused update leaves the program folder, the data
 * folder and the folder beside the program exactly as they were.
 */
class UpdatePrepareTest extends TestCase
{
    use MakesBackups;
    use MakesUpdates;
    use MovesAnInstall;
    use RunsOnEngines;

    private function service(): UpdateService
    {
        return app(UpdateService::class);
    }

    /** The program folder, the data folder and the staging place, for "nothing changed". */
    private function snapshot(): array
    {
        return [$this->treeOf($this->installFolder()), $this->treeOf($this->dataDirectory()), file_exists($this->stagingFolder())];
    }

    private function assertRefusedAndNothingChanged(callable $attempt, string $expected): void
    {
        $before = $this->snapshot();

        try {
            $attempt();
            $this->fail('The update was prepared; expected: '.$expected);
        } catch (UpdateException $exception) {
            $this->assertStringContainsString($expected, $exception->getMessage());
        }

        $this->assertSame($before, $this->snapshot(), 'A refused update changed something.');
        $this->assertNull(app(UpdateState::class)->read());
    }

    public function test_a_newer_signed_package_is_unpacked_beside_the_program_folder_and_recorded(): void
    {
        $this->useKeyFile();
        $installBefore = $this->treeOf($this->installFolder());
        $package = $this->makePackage('0.3.1');

        $record = $this->service()->prepare($package);

        $this->assertSame('prepared', $record['state']);
        $this->assertSame('0.3.0', $record['from']);
        $this->assertSame('0.3.1', $record['to']);
        $this->assertSame(realpath($this->installFolder()), $record['install_dir']);
        $this->assertSame(realpath($this->installFolder()).'.next', $record['staging_dir']);
        $this->assertSame(realpath($this->installFolder()).'.previous', $record['previous_dir']);
        $this->assertSame('anvil-books-0.3.1-linux-x86_64.zip', $record['package']);
        $this->assertSame(UpdateSignature::keyId((string) UpdateSignature::decodePublic(UpdateSignature::publicKeyFor($this->signingKey()))), $record['key_id']);
        $this->assertNotNull($record['prepared_at']);
        $this->assertNull($record['backup_file']);

        // The new version is beside the program folder, whole; the program folder has not changed.
        $this->assertSame('{"version":"0.3.1"}'."\n", file_get_contents($this->stagingFolder().DIRECTORY_SEPARATOR.'app'.DIRECTORY_SEPARATOR.'RELEASE.json'));
        $this->assertFileExists($this->stagingFolder().DIRECTORY_SEPARATOR.'anvil-update.sig');
        $this->assertSame($installBefore, $this->treeOf($this->installFolder()));

        // No backup is made when preparing: it is made by the old version once the app has stopped.
        $this->assertDirectoryDoesNotExist($this->backupsFolder());
        $this->assertSame($record, app(UpdateState::class)->read());
    }

    public function test_the_program_folder_comes_from_the_launcher_or_the_command_line(): void
    {
        $this->useKeyFile();
        config(['anvil.update.install_dir' => null]);

        $this->assertRefusedAndNothingChanged(fn () => $this->service()->prepare($this->makePackage('0.3.1')), 'No program folder is known');

        $record = $this->service()->prepare($this->makePackage('0.3.1'), $this->installFolder());
        $this->assertSame('prepared', $record['state']);
    }

    public function test_without_a_backup_key_nothing_is_prepared_and_the_message_says_how_to_make_one(): void
    {
        $this->assertRefusedAndNothingChanged(fn () => $this->service()->prepare($this->makePackage('0.3.1')), 'No backup key is set');

        try {
            $this->service()->prepare($this->makePackage('0.3.1'));
        } catch (UpdateException $exception) {
            $this->assertStringContainsString('Settings > Backups', $exception->getMessage());
            $this->assertStringContainsString('-Artisan anvil:backup:key', $exception->getMessage());
            $this->assertStringContainsString('--artisan anvil:backup:key', $exception->getMessage());
        }
    }

    public function test_a_key_that_cannot_be_used_refuses_the_update(): void
    {
        file_put_contents(app(KeySource::class)->defaultKeyFilePath(), "not a key\n");

        $this->assertRefusedAndNothingChanged(fn () => $this->service()->prepare($this->makePackage('0.3.1')), 'The backup key cannot be used');
    }

    public function test_the_same_version_is_refused(): void
    {
        $this->useKeyFile();

        $this->assertRefusedAndNothingChanged(fn () => $this->service()->prepare($this->makePackage('0.3.0')), 'already version 0.3.0');
    }

    public function test_an_older_version_is_refused_as_a_downgrade(): void
    {
        $this->useKeyFile();

        $this->assertRefusedAndNothingChanged(fn () => $this->service()->prepare($this->makePackage('0.2.9')), 'older than this install');
        $this->assertRefusedAndNothingChanged(fn () => $this->service()->prepare($this->makePackage('0.3.0-rc.1')), 'older than this install');
    }

    public function test_a_package_for_another_computer_is_refused(): void
    {
        $this->useKeyFile();

        $this->assertRefusedAndNothingChanged(fn () => $this->service()->prepare($this->makePackage('0.3.1', ['platform' => 'windows'])), 'is for windows x86_64');
        $this->assertRefusedAndNothingChanged(fn () => $this->service()->prepare($this->makePackage('0.3.1', ['arch' => 'aarch64'])), 'for linux aarch64');
    }

    public function test_a_package_for_another_product_is_refused(): void
    {
        $this->useKeyFile();

        $this->assertRefusedAndNothingChanged(fn () => $this->service()->prepare($this->makePackage('0.3.1', ['product' => 'keep'])), 'another product');
    }

    public function test_a_package_that_lacks_what_every_version_has_is_refused(): void
    {
        $this->useKeyFile();

        $this->assertRefusedAndNothingChanged(fn () => $this->service()->prepare($this->makePackage('0.3.1', ['omit' => ['anvil-books-run']])), 'lacks "anvil-books-run"');
        $this->assertRefusedAndNothingChanged(fn () => $this->service()->prepare($this->makePackage('0.3.1', ['omit' => ['app/artisan.php']])), 'lacks "app/artisan.php"');
    }

    public function test_an_app_that_says_it_is_another_version_than_its_package_is_refused(): void
    {
        $this->useKeyFile();

        $this->assertRefusedAndNothingChanged(fn () => $this->service()->prepare($this->makePackage('0.3.1', ['release' => '0.3.2'])), 'does not say it is version 0.3.1');
    }

    public function test_an_untrusted_or_tampered_package_is_refused(): void
    {
        $this->useKeyFile();

        $this->assertRefusedAndNothingChanged(fn () => $this->service()->prepare($this->makePackage('0.3.1', ['key' => UpdateSignature::generate()['secret']])), 'does not trust');
        $this->assertRefusedAndNothingChanged(fn () => $this->service()->prepare($this->alteredPackage($this->makePackage('0.3.1'), 'anvil-books/app/extra.php', 'x')), 'does not name');
        $this->assertRefusedAndNothingChanged(fn () => $this->service()->prepare($this->alteredPackage($this->makePackage('0.3.1'), 'anvil-books/LICENSE', "LICENSE TEXT\n")), 'does not match its signed checksum');
    }

    public function test_an_install_that_does_not_know_its_version_cannot_update(): void
    {
        $this->useKeyFile();
        config(['anvil.version' => null]);

        $this->assertRefusedAndNothingChanged(fn () => $this->service()->prepare($this->makePackage('0.3.1')), 'does not know its own version');

        config(['anvil.version' => 'trial-abc1234']);
        $this->assertRefusedAndNothingChanged(fn () => $this->service()->prepare($this->makePackage('0.3.1')), 'does not know its own version');
    }

    public function test_an_install_whose_setup_has_not_finished_has_nothing_to_keep(): void
    {
        $this->useKeyFile();
        @unlink(app(InstallState::class)->path());

        $this->assertRefusedAndNothingChanged(fn () => $this->service()->prepare($this->makePackage('0.3.1')), 'Setup has not finished');
    }

    public function test_an_unsupported_computer_cannot_update(): void
    {
        $this->useKeyFile();
        $this->app->instance(UpdateTarget::class, new UpdateTarget(null, 'x86_64'));

        $this->assertRefusedAndNothingChanged(fn () => $this->service()->prepare($this->makePackage('0.3.1')), 'not built for this computer');
    }

    public function test_a_program_folder_that_holds_another_version_is_not_replaced(): void
    {
        $this->useKeyFile();
        file_put_contents($this->installFolder().DIRECTORY_SEPARATOR.'app'.DIRECTORY_SEPARATOR.'RELEASE.json', '{"version":"0.2.0"}');

        $this->assertRefusedAndNothingChanged(fn () => $this->service()->prepare($this->makePackage('0.3.1')), 'does not hold this version (0.3.0)');
    }

    public function test_a_program_folder_that_did_not_come_from_a_package_is_not_replaced(): void
    {
        $this->useKeyFile();
        unlink($this->installFolder().DIRECTORY_SEPARATOR.'anvil-update.json');

        $this->assertRefusedAndNothingChanged(fn () => $this->service()->prepare($this->makePackage('0.3.1')), 'did not come from an update package');
    }

    public function test_a_program_folder_that_is_missing_is_refused(): void
    {
        $this->useKeyFile();
        config(['anvil.update.install_dir' => $this->updateWork().DIRECTORY_SEPARATOR.'nowhere']);

        $this->assertRefusedAndNothingChanged(fn () => $this->service()->prepare($this->makePackage('0.3.1')), 'is not a folder this update can replace');
    }

    public function test_a_program_folder_inside_the_data_folder_is_refused(): void
    {
        $this->useKeyFile();

        $inside = $this->dataDirectory().DIRECTORY_SEPARATOR.'program';
        mkdir($inside.DIRECTORY_SEPARATOR.'app', 0755, true);
        file_put_contents($inside.DIRECTORY_SEPARATOR.'app'.DIRECTORY_SEPARATOR.'RELEASE.json', '{"version":"0.3.0"}');
        config(['anvil.update.install_dir' => $inside]);

        $this->assertRefusedAndNothingChanged(fn () => $this->service()->prepare($this->makePackage('0.3.1')), 'inside each other');
        $this->assertDirectoryDoesNotExist($inside.'.next');
    }

    public function test_a_data_folder_inside_the_program_folder_is_refused(): void
    {
        // The data folder moves into the program folder, with setup finished and a key there.
        $data = $this->installFolder().DIRECTORY_SEPARATOR.'data';
        mkdir($data, 0700, true);
        config(['anvil.data_dir' => $data]);
        app(InstallState::class)->markInstalled();
        $this->useKeyFile();

        $this->assertRefusedAndNothingChanged(fn () => $this->service()->prepare($this->makePackage('0.3.1')), 'inside each other');
    }

    public function test_an_update_being_put_in_place_blocks_another(): void
    {
        $this->useKeyFile();
        $state = app(UpdateState::class);
        mkdir($state->folder(), 0700, true);
        file_put_contents($state->applyingPath(), '1234');

        $this->assertRefusedAndNothingChanged(fn () => $this->service()->prepare($this->makePackage('0.3.1')), 'being put in place right now');

        // A marker that is hours old is a leftover, not an update at work.
        touch($state->applyingPath(), time() - 7200);
        $this->assertSame('prepared', $this->service()->prepare($this->makePackage('0.3.1'))['state']);
    }

    public function test_a_leftover_of_an_earlier_try_is_replaced_but_something_else_in_the_way_is_not(): void
    {
        $this->useKeyFile();

        $this->service()->prepare($this->makePackage('0.3.1'));
        $record = $this->service()->prepare($this->makePackage('0.3.2'));

        $this->assertSame('0.3.2', $record['to']);
        $this->assertStringContainsString('0.3.2', (string) file_get_contents($this->stagingFolder().DIRECTORY_SEPARATOR.'app'.DIRECTORY_SEPARATOR.'RELEASE.json'));

        // A folder of someone else's in the way.
        $this->service()->discard();
        mkdir($this->stagingFolder());
        file_put_contents($this->stagingFolder().DIRECTORY_SEPARATOR.'notes.txt', 'mine');

        try {
            $this->service()->prepare($this->makePackage('0.3.3'));
            $this->fail('Something in the way was removed.');
        } catch (UpdateException $exception) {
            $this->assertStringContainsString('Something is already at', $exception->getMessage());
        }

        $this->assertSame('mine', file_get_contents($this->stagingFolder().DIRECTORY_SEPARATOR.'notes.txt'));
    }

    public function test_checking_a_package_changes_nothing_and_says_what_it_is(): void
    {
        $before = $this->snapshot();

        $checked = $this->service()->check($this->makePackage('0.3.1'));

        $this->assertSame('0.3.1', $checked['manifest']->version);
        $this->assertSame('0.3.0', $checked['from']);
        $this->assertSame($before, $this->snapshot());

        // The checks about the package still apply, even with no backup key.
        $this->expectException(UpdateException::class);
        $this->expectExceptionMessage('older than this install');
        $this->service()->check($this->makePackage('0.2.0'));
    }

    public function test_updates_are_not_offered_where_they_cannot_work(): void
    {
        $this->assertNull($this->service()->unavailableReason());

        config(['anvil.update.install_dir' => '']);
        $this->assertStringContainsString('not the desktop app', (string) $this->service()->unavailableReason());

        config(['anvil.update.install_dir' => $this->installFolder(), 'anvil.version' => null]);
        $this->assertStringContainsString('does not know its own version', (string) $this->service()->unavailableReason());

        config(['anvil.version' => '0.3.0', 'anvil.update.trusted_keys_file' => $this->updateWork().DIRECTORY_SEPARATOR.'none.txt']);
        $this->assertStringContainsString('holds no key', (string) $this->service()->unavailableReason());
    }

    public function test_a_key_file_kept_for_backups_is_the_one_the_backup_before_the_update_uses(): void
    {
        // Any usable key will do: the app's own key file, as made by Settings > Backups.
        $this->assertTrue(BackupKeyFile::create(app(KeySource::class)->defaultKeyFilePath()));

        $this->assertSame('prepared', $this->service()->prepare($this->makePackage('0.3.1'))['state']);
    }
}
