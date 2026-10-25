<?php

namespace Tests\Feature\Update;

use Anvil\Platform\Backup\BackupStore;
use Anvil\Platform\Update\UpdateState;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\MakesBackups;
use Tests\Support\MakesUpdates;
use Tests\Support\MovesAnInstall;
use Tests\TestCase;

/**
 * The update commands, as a person and the launchers' update helper run them:
 * anvil:update (check or prepare), anvil:update:status (and --ready, which the
 * helper asks first), anvil:update:backup (--path-only, and the "busy" exit code),
 * anvil:update:finish and anvil:update:discard.
 */
class UpdateCommandsTest extends TestCase
{
    use MakesBackups;
    use MakesUpdates;
    use MovesAnInstall;
    use RunsOnEngines;

    public function test_check_says_what_the_package_is_and_changes_nothing(): void
    {
        $package = $this->makePackage('0.3.1');

        [$exit, $output] = $this->artisanRun('anvil:update', ['package' => $package, '--check' => true]);

        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('genuine and whole: version 0.3.1 for linux x86_64', $output);
        $this->assertStringContainsString('0.3.0', $output);
        $this->assertNull(app(UpdateState::class)->read());
        $this->assertDirectoryDoesNotExist($this->stagingFolder());
    }

    public function test_a_refused_package_fails_with_the_reason(): void
    {
        [$exit, $output] = $this->artisanRun('anvil:update', ['package' => $this->makePackage('0.2.0'), '--check' => true]);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('older than this install', $output);
    }

    public function test_prepare_unpacks_and_says_nothing_has_changed_yet(): void
    {
        $this->useKeyFile();
        config(['anvil.update.install_dir' => null]);

        [$exit, $output] = $this->artisanRun('anvil:update', ['package' => $this->makePackage('0.3.1'), '--install-dir' => $this->installFolder()]);

        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('Version 0.3.1 is checked and unpacked, ready to replace version 0.3.0', $output);
        $this->assertStringContainsString('Nothing has changed yet', $output);
        $this->assertSame('prepared', app(UpdateState::class)->read()['state']);
    }

    public function test_status_ready_answers_the_helper_with_its_exit_code(): void
    {
        $this->useKeyFile();

        [$exit] = $this->artisanRun('anvil:update:status', ['--ready' => true]);
        $this->assertSame(1, $exit);

        $this->artisanRun('anvil:update', ['package' => $this->makePackage('0.3.1')]);

        [$exit, $output] = $this->artisanRun('anvil:update:status', ['--ready' => true]);
        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('Version 0.3.1 is prepared', $output);

        [$exit, $output] = $this->artisanRun('anvil:update:status');
        $this->assertSame(0, $exit);
        $this->assertStringContainsString('0.3.0 to 0.3.1 (prepared)', $output);
    }

    public function test_the_backup_command_prints_only_the_path_for_the_helper(): void
    {
        $this->useKeyFile();
        $this->makeTransferTables();
        $this->fillInstall();
        $this->artisanRun('anvil:update', ['package' => $this->makePackage('0.3.1')]);

        [$exit, $output] = $this->artisanRun('anvil:update:backup', ['--path-only' => true]);

        $this->assertSame(0, $exit, $output);
        $path = trim($output);
        $this->assertFileExists($path);
        $this->assertSame(app(UpdateState::class)->read()['backup_path'], $path);
        $this->assertStringNotContainsString("\n", $path);
    }

    public function test_the_backup_command_says_busy_with_its_own_exit_code(): void
    {
        $this->useKeyFile();
        $this->artisanRun('anvil:update', ['package' => $this->makePackage('0.3.1')]);
        $store = app(BackupStore::class);
        $store->prepare();
        $lock = fopen($store->lockPath(), 'c');
        flock($lock, LOCK_EX);

        try {
            [$exit, $output] = $this->artisanRun('anvil:update:backup', ['--path-only' => true]);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }

        $this->assertSame(2, $exit, $output);
        $this->assertStringContainsString('Another backup or restore is running', $output);
    }

    public function test_the_backup_command_fails_with_nothing_prepared(): void
    {
        $this->useKeyFile();

        [$exit, $output] = $this->artisanRun('anvil:update:backup');

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('No update is prepared', $output);
    }

    public function test_finish_records_the_outcome_and_prints_the_sentence(): void
    {
        $this->useKeyFile();
        $this->artisanRun('anvil:update', ['package' => $this->makePackage('0.3.1')]);

        [$exit, $output] = $this->artisanRun('anvil:update:finish', ['outcome' => 'not-installed', '--reason' => 'stop-failed']);

        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('could not be stopped', $output);
        $this->assertSame('not-installed', app(UpdateState::class)->read()['state']);

        [$exit, $output] = $this->artisanRun('anvil:update:finish', ['outcome' => 'sideways']);
        $this->assertSame(1, $exit);
        $this->assertStringContainsString('is not how an update can end', $output);
    }

    public function test_discard_removes_the_unpacked_version(): void
    {
        $this->useKeyFile();
        $this->artisanRun('anvil:update', ['package' => $this->makePackage('0.3.1')]);

        [$exit, $output] = $this->artisanRun('anvil:update:discard');

        $this->assertSame(0, $exit, $output);
        $this->assertDirectoryDoesNotExist($this->stagingFolder());

        [$exit] = $this->artisanRun('anvil:update:discard');
        $this->assertSame(1, $exit);
    }
}
