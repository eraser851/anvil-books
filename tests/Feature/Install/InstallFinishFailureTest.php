<?php

namespace Tests\Feature\Install;

use Anvil\Platform\InstallState;
use Anvil\Platform\SetupCode;
use App\Models\User;
use Illuminate\Database\Events\TransactionCommitting;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use RuntimeException;
use Tests\Concerns\RunsOnEngines;
use Tests\Concerns\StartsUninstalled;
use Tests\Support\WalksTheSetupWizard;
use Tests\TestCase;

/**
 * The last step of setup when something goes wrong part of the way: the site
 * must never count as installed without an owner, and whatever the step wrote
 * is removed, so setup can simply be finished again.
 */
class InstallFinishFailureTest extends TestCase
{
    use RunsOnEngines;
    use StartsUninstalled;
    use WalksTheSetupWizard;

    private function settingsPath(): string
    {
        return $this->dataDirectory().DIRECTORY_SEPARATOR.'settings.json';
    }

    private function markerPath(): string
    {
        return $this->dataDirectory().DIRECTORY_SEPARATOR.'install.json';
    }

    private function assertTheWizardIsStillOpen(): void
    {
        $this->assertFileDoesNotExist($this->markerPath(), 'the installed mark was written');
        $this->assertFalse(app(InstallState::class)->isInstalled());
        $this->assertSame(0, User::query()->count(), 'an owner was kept');
        $this->assertFileDoesNotExist($this->settingsPath(), 'settings.json was left behind');
        $this->assertNotNull(app(SetupCode::class)->read(), 'the setup code was deleted');

        // The review page still opens, and the answers are still there, so a retry needs no typing.
        $this->get(route('install.done'))->assertOk()->assertSee('Setup could not finish');
        $this->assertNotNull(session('install.steps.owner'));
    }

    public function test_an_owner_that_cannot_be_saved_leaves_the_wizard_open(): void
    {
        $this->completeEverySetupStep();

        User::creating(static function (): void {
            throw new RuntimeException('The users table said no.');
        });

        $this->post(route('install.finish'))->assertRedirect(route('install.done'));

        $this->assertTheWizardIsStillOpen();
        $this->get(route('install.done'))->assertDontSee('The users table said no.');
    }

    public function test_an_owner_the_database_does_not_commit_leaves_the_wizard_open(): void
    {
        $this->completeEverySetupStep();

        // The database takes the owner, then refuses to commit: the transaction is gone.
        $refuse = true;
        Event::listen(TransactionCommitting::class, static function () use (&$refuse): void {
            if ($refuse) {
                DB::connection()->getPdo()->rollBack();

                throw new RuntimeException('The commit was refused.');
            }
        });

        $this->post(route('install.finish'))->assertRedirect(route('install.done'));

        $this->assertTheWizardIsStillOpen();

        // When the database works again, finishing works, with nothing in the way.
        $refuse = false;
        $this->post(route('install.finish'))->assertRedirect(route('login'));
        $this->assertSame(1, User::query()->count());
        $this->assertTrue(app(InstallState::class)->isInstalled());
    }

    public function test_an_installed_mark_that_cannot_be_written_removes_the_owner_and_the_settings(): void
    {
        $this->completeEverySetupStep();

        // A folder where install.json should go: the file can never replace it.
        mkdir($this->markerPath());

        $this->post(route('install.finish'))->assertRedirect(route('install.done'));

        // The owner was already committed when the mark failed; it is removed again.
        $this->assertSame(0, User::query()->count(), 'the owner was kept without the installed mark');
        $this->assertFileDoesNotExist($this->settingsPath(), 'settings.json was left behind');
        $this->assertFalse(app(InstallState::class)->isInstalled());
        $this->assertNotNull(app(SetupCode::class)->read());

        // Fix the folder and try again: it works.
        rmdir($this->markerPath());
        $this->post(route('install.finish'))->assertRedirect(route('login'));
        $this->assertSame(1, User::query()->count());
        $this->assertTrue(app(InstallState::class)->isInstalled());
    }

    public function test_the_installed_mark_is_the_last_thing_written(): void
    {
        $this->completeEverySetupStep();

        $seen = null;
        Event::listen('eloquent.created: '.User::class, function () use (&$seen): void {
            $seen = ['marker' => is_file($this->markerPath()), 'settings' => is_file($this->settingsPath())];
        });

        // And when the owner is being committed, the mark is still not there.
        $markerAtCommit = null;
        Event::listen(TransactionCommitting::class, function () use (&$markerAtCommit): void {
            $markerAtCommit ??= is_file($this->markerPath());
        });

        $this->post(route('install.finish'))->assertRedirect(route('login'));

        $this->assertSame(['marker' => false, 'settings' => false], $seen, 'a file was written before the owner existed');
        $this->assertFalse($markerAtCommit, 'the installed mark was written before the owner was committed');
        $this->assertTrue(app(InstallState::class)->isInstalled());
        $this->assertSame(1, User::query()->count());
    }

    public function test_a_settings_file_that_was_there_before_is_put_back_when_finishing_fails(): void
    {
        $this->completeEverySetupStep();

        file_put_contents($this->settingsPath(), "{\"business\":{\"name\":\"Before\",\"address\":null}}\n");
        mkdir($this->markerPath());

        $this->post(route('install.finish'))->assertRedirect(route('install.done'));

        $this->assertSame("{\"business\":{\"name\":\"Before\",\"address\":null}}\n", file_get_contents($this->settingsPath()));
        $this->assertSame(0, User::query()->count());
    }
}
