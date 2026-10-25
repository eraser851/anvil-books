<?php

namespace Tests\Feature\Update;

use Anvil\Platform\Update\UpdateService;
use Anvil\Platform\Update\UpdateState;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\AssertsStrictMarkup;
use Tests\Support\MakesBackups;
use Tests\Support\MakesUpdates;
use Tests\Support\MovesAnInstall;
use Tests\TestCase;

/**
 * Settings > Updates: who may use it, what it says, "Check and prepare" with an
 * uploaded package, "Install now" (which starts the launcher's helper, a stand-in
 * here), "Discard", and the limits.
 */
class UpdatesPageTest extends TestCase
{
    use AssertsStrictMarkup;
    use MakesBackups;
    use MakesUpdates;
    use MovesAnInstall;
    use RunsOnEngines;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        foreach ([[1, 'Olive Owner', 'olive@example.test'], [2, 'Sam Second', 'sam2@example.test']] as [$id, $name, $email]) {
            DB::table('users')->insert(['id' => $id, 'name' => $name, 'email' => $email, 'password' => Hash::make('A long enough password')]);
        }

        $this->owner = User::query()->findOrFail(1);
        $this->actingAs($this->owner);
    }

    private function upload(string $package, ?string $name = null): UploadedFile
    {
        // A copy, because the page moves the upload away and deletes it.
        $copy = $this->updateWork().DIRECTORY_SEPARATOR.'upload-'.bin2hex(random_bytes(4)).'.zip';
        copy($package, $copy);

        return new UploadedFile($copy, $name ?? basename($package), 'application/zip', null, true);
    }

    /** @return array<string, array{string, string}> */
    public static function addresses(): array
    {
        return [
            'the page' => ['get', '/settings/updates'],
            'prepare' => ['post', '/settings/updates'],
            'install' => ['post', '/settings/updates/install'],
            'discard' => ['post', '/settings/updates/discard'],
        ];
    }

    #[DataProvider('addresses')]
    public function test_only_the_owner_may_use_it(string $method, string $address): void
    {
        $this->actingAs(User::query()->findOrFail(2));
        $this->{$method}($address)->assertForbidden();

        auth()->logout();
        $this->{$method}($address)->assertRedirect(route('login'));

        $this->assertNull(app(UpdateState::class)->read());
        $this->assertCount(0, $this->helperCalls);
    }

    public function test_the_owner_sees_the_version_and_the_link_in_the_menu(): void
    {
        $this->useKeyFile();

        $response = $this->get('/settings/updates')->assertOk();

        $response->assertSee('This is version 0.3.0');
        $response->assertSee($this->installFolder());
        $response->assertSee('never checks for updates by itself');
        $response->assertSee('Check and prepare');
        $response->assertSee('launcher.ps1 -Update');
        $response->assertSee(route('updates.show'), false);
        $response->assertDontSee('Set up backups first');
        $this->assertStrictMarkup($response->getContent(), 'updates page');

        $this->actingAs(User::query()->findOrFail(2));
        $this->get('/settings/appearance')->assertOk()->assertDontSee(route('updates.show'), false);
    }

    public function test_without_a_backup_key_the_page_says_to_set_one_up_first(): void
    {
        $this->get('/settings/updates')
            ->assertOk()
            ->assertSee('Set up backups first')
            ->assertSee(route('backups.show'), false);
    }

    public function test_where_updates_cannot_work_the_page_says_why(): void
    {
        config(['anvil.update.install_dir' => null]);

        $this->get('/settings/updates')
            ->assertOk()
            ->assertSee('Updates cannot be installed here')
            ->assertSee('not the desktop app');
    }

    public function test_an_uploaded_package_is_checked_unpacked_and_not_kept(): void
    {
        $this->useKeyFile();

        $this->post('/settings/updates', ['package' => $this->upload($this->makePackage('0.3.1'), 'anvil-books-0.3.1-linux-x86_64.zip')])
            ->assertRedirect(route('updates.show'))
            ->assertSessionHas('status', 'Version 0.3.1 is checked and ready to install. Nothing has changed yet.');

        $record = app(UpdateState::class)->read();
        $this->assertSame('prepared', $record['state']);
        $this->assertSame('anvil-books-0.3.1-linux-x86_64.zip', $record['package']);
        $this->assertSame([], $this->workFilesLeft(), 'The uploaded package was left in the data folder.');

        $page = $this->get('/settings/updates')->assertOk();
        $page->assertSee('Install version 0.3.1');
        $page->assertSee('Install now');
        $page->assertSee('Discard');
        $page->assertSee($record['key_id']);
        $this->assertStrictMarkup($page->getContent(), 'updates page, ready');
    }

    public function test_a_refused_package_is_reported_and_not_kept(): void
    {
        $this->useKeyFile();

        $this->followingRedirects()
            ->post('/settings/updates', ['package' => $this->upload($this->makePackage('0.2.0'))])
            ->assertOk()
            ->assertSee('That did not work')
            ->assertSee('older than this install');

        $this->assertNull(app(UpdateState::class)->read());
        $this->assertSame([], $this->workFilesLeft());
    }

    public function test_a_post_with_no_file_is_told_to_choose_one(): void
    {
        $this->useKeyFile();

        $this->post('/settings/updates')->assertSessionHasErrors(['update' => 'Choose the update package (a ZIP file) to upload.']);
    }

    public function test_install_now_starts_the_helper_and_says_what_happens_next(): void
    {
        $this->useKeyFile();
        app(UpdateService::class)->prepare($this->makePackage('0.3.1'));

        $response = $this->post('/settings/updates/install')->assertOk();

        $response->assertSee('Installing version 0.3.1');
        $response->assertSee('reload this window');
        $this->assertStrictMarkup($response->getContent(), 'installing page');
        $this->assertCount(1, $this->helperCalls);
        $this->assertSame('linux', $this->helperCalls[0][0]);
    }

    public function test_install_now_with_nothing_prepared_starts_nothing(): void
    {
        $this->useKeyFile();

        $this->post('/settings/updates/install')->assertRedirect(route('updates.show'))->assertSessionHasErrors(['update']);

        $this->assertCount(0, $this->helperCalls);
    }

    public function test_discard_throws_the_prepared_update_away(): void
    {
        $this->useKeyFile();
        app(UpdateService::class)->prepare($this->makePackage('0.3.1'));

        $this->post('/settings/updates/discard')->assertRedirect(route('updates.show'))->assertSessionHas('status');

        $this->assertDirectoryDoesNotExist($this->stagingFolder());
        $this->get('/settings/updates')->assertSee('Discarded')->assertSee('Check and prepare');
    }

    public function test_the_outcome_of_an_update_is_shown(): void
    {
        $this->useKeyFile();
        app(UpdateService::class)->prepare($this->makePackage('0.3.1'));
        app(UpdateService::class)->finish('rolled-back', 'health-failed');

        $this->get('/settings/updates')
            ->assertOk()
            ->assertSee('Did not work; put back')
            ->assertSee('did not answer its health check')
            ->assertSee('Version 0.3.0 was put back');
    }

    public function test_a_package_too_big_for_the_server_gets_a_message_with_the_limit(): void
    {
        $this->get('/settings/updates?too_large=1')->assertOk()->assertSee('That file is too big for this server');
    }

    public function test_preparing_and_installing_are_limited_to_three_a_minute(): void
    {
        $this->useKeyFile();

        for ($i = 0; $i < 3; $i++) {
            $this->post('/settings/updates/discard')->assertRedirect();
        }

        $this->post('/settings/updates/discard')->assertStatus(429);
        $this->post('/settings/updates/install')->assertStatus(429);
    }
}
