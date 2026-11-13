<?php

namespace Tests\Feature\Transfer;

use Anvil\Platform\InstallState;
use Anvil\Platform\SetupCode;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\ViewErrorBag;
use Tests\Concerns\RunsOnEngines;
use Tests\Concerns\StartsUninstalled;
use Tests\Support\AssertsStrictMarkup;
use Tests\Support\MovesAnInstall;
use Tests\Support\WalksTheSetupWizard;
use Tests\TestCase;

/**
 * Importing an export on the setup pages, instead of making an owner.
 *
 * Each test starts the way setup starts on web hosting, with the setup code
 * entered (see WalksTheSetupWizard), and has an export made by "another
 * install" ready: a filled install that was exported and then wiped.
 */
class InstallImportTest extends TestCase
{
    use AssertsStrictMarkup;
    use MovesAnInstall;
    use RunsOnEngines;
    use StartsUninstalled;
    use WalksTheSetupWizard;

    /** The export of a filled install, after which the database and the data folder are empty again. */
    private function anExportFromAnotherInstall(): string
    {
        $this->makeTransferTables();
        $this->fillInstall();

        $zip = $this->exportInstall();

        $this->migrateFreshOnTheSelectedEngine();
        $this->makeTransferTables();

        // The new install keeps its setup code: that is what the person entered.
        $this->clearDataFolder([SetupCode::FILE]);

        return $zip;
    }

    private function upload(string $zip): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('export.zip', (string) file_get_contents($zip));
    }

    private function chooseTheDatabase(): void
    {
        $this->post(route('install.database.store'), $this->sqliteAnswers())->assertRedirect(route('install.owner'));
    }

    // The way in --------------------------------------------------------------

    public function test_the_owner_step_offers_the_import(): void
    {
        $this->chooseTheDatabase();

        $response = $this->get(route('install.owner'))
            ->assertOk()
            ->assertSee('Moving from another install?')
            ->assertSee('href="'.route('install.import').'"', false);

        $this->assertStrictMarkup($response->getContent(), 'owner step with the import notice');
    }

    public function test_the_import_page_explains_itself_and_asks_for_a_file(): void
    {
        $this->chooseTheDatabase();

        $response = $this->get(route('install.import'))
            ->assertOk()
            ->assertSee('Import an export')
            ->assertSee('Both installs must be the same version')
            ->assertSee('If anything goes wrong, nothing is imported')
            ->assertSee('type="file"', false)
            ->assertSee('name="export"', false)
            ->assertSee('enctype="multipart/form-data"', false)
            ->assertSee('href="'.route('install.owner').'"', false);

        $this->assertStrictMarkup($response->getContent(), 'import page');
    }

    public function test_the_import_page_says_so_and_turns_the_form_off_when_php_has_no_zip_support(): void
    {
        $html = view('anvil-platform::install.import', ['available' => false, 'uploadLimit' => '2M', 'errors' => new ViewErrorBag])->render();

        $this->assertStringContainsString('Exports cannot be read here', $html);
        $this->assertMatchesRegularExpression('~<input id="field-export"[^>]*\sdisabled~', $html);
        $this->assertMatchesRegularExpression('~<button type="submit" class="button primary" disabled\s*>Import</button>~', $html);
        $this->assertStrictMarkup($html, 'import page without zip support');
    }

    // It works ----------------------------------------------------------------

    public function test_an_export_is_imported_instead_of_making_an_owner(): void
    {
        $zip = $this->anExportFromAnotherInstall();
        $this->chooseTheDatabase();

        $this->post(route('install.import.store'), ['export' => $this->upload($zip)])->assertRedirect(route('login'));

        // The accounts came with the export. Nobody was made.
        $this->assertSame(3, User::query()->count());
        $this->assertSame(['zoe@example.test', 'lee@example.test', 'sam@example.test'], User::query()->orderBy('id')->pluck('email')->all());
        $this->assertSame(17, DB::table('users')->count() + DB::table('zz_test_accounts')->count() + DB::table('aa_test_entries')->count());

        // The database was got ready as when setup finishes the usual way, and its
        // section of settings.json is the one chosen in the wizard.
        $this->assertSame([['driver' => 'sqlite', 'file' => 'books.sqlite']], $this->setupDatabase->prepared);

        $settings = json_decode((string) file_get_contents($this->dataDirectory().DIRECTORY_SEPARATOR.'settings.json'), true, 8, JSON_THROW_ON_ERROR);
        $this->assertSame(['database', 'business', 'timezone', 'chart_of_accounts'], array_keys($settings));
        $this->assertSame(['driver' => 'sqlite', 'file' => 'books.sqlite'], $settings['database']);
        $this->assertSame('Harbor Studio', $settings['business']['name']);
        $this->assertSame('America/Chicago', $settings['timezone'], 'an import keeps the time zone the export carries');
        $this->assertStringNotContainsString(self::SOURCE_DATABASE_PASSWORD, (string) file_get_contents($this->dataDirectory().DIRECTORY_SEPARATOR.'settings.json'));

        // Setup is finished: the marker is there, the code is gone, the wizard is forgotten.
        $this->assertTrue(app(InstallState::class)->isInstalled());
        $this->assertFileDoesNotExist(app(SetupCode::class)->path());
        $this->assertNull(session('install'));
        $this->assertFileExists($this->dataDirectory().DIRECTORY_SEPARATOR.'branding.json');
        $this->assertFileExists($this->dataDirectory().DIRECTORY_SEPARATOR.'branding'.DIRECTORY_SEPARATOR.'logo.png');
    }

    public function test_after_the_import_setup_is_closed_and_an_account_from_the_export_signs_in(): void
    {
        $zip = $this->anExportFromAnotherInstall();
        $this->chooseTheDatabase();
        $this->post(route('install.import.store'), ['export' => $this->upload($zip)])->assertRedirect(route('login'));

        $this->get('/install')->assertRedirect(route('login'));
        $this->get(route('install.import'))->assertRedirect(route('login'));

        $this->post('/login', ['email' => 'lee@example.test', 'password' => 'Known password two'])->assertRedirect(route('home'));
        $this->assertAuthenticated();
    }

    // It is refused -----------------------------------------------------------

    public function test_a_file_that_is_not_an_export_brings_the_person_back_and_the_database_is_not_even_touched(): void
    {
        $this->anExportFromAnotherInstall();
        $this->chooseTheDatabase();

        $bad = $this->scratch().DIRECTORY_SEPARATOR.'notes.zip';
        file_put_contents($bad, 'This is not a ZIP file.');

        $response = $this->followingRedirects()
            ->from(route('install.import'))
            ->post(route('install.import.store'), ['export' => $this->upload($bad)]);

        $response->assertOk()
            ->assertSee('Some answers need fixing')
            ->assertSee('not a ZIP file');

        $this->assertStrictMarkup($response->getContent(), 'import page with an error');
        $this->assertSame([], $this->setupDatabase->prepared, 'the database was prepared for a file that was never checked');
        $this->assertFalse(app(InstallState::class)->isInstalled());
        $this->assertSame(0, DB::table('users')->count());
    }

    public function test_an_export_from_another_version_is_refused_with_the_reason_and_nothing_is_imported(): void
    {
        $zip = $this->rewriteZip($this->anExportFromAnotherInstall(), function (array &$entries): void {
            $manifest = $this->manifestOf($entries);
            $manifest['schema_fingerprint'] = str_repeat('c', 64);
            $this->putManifest($entries, $manifest);
        });
        $this->chooseTheDatabase();

        $before = $this->stateOfInstall();

        $this->followingRedirects()
            ->from(route('install.import'))
            ->post(route('install.import.store'), ['export' => $this->upload($zip)])
            ->assertOk()
            ->assertSee('Export and import between the same version.');

        $this->assertSame($before, $this->stateOfInstall());
        $this->assertFalse(app(InstallState::class)->isInstalled());
        $this->assertFileExists(app(SetupCode::class)->path(), 'a refused import must not use up the setup code');
    }

    public function test_a_database_that_already_has_an_account_is_refused(): void
    {
        $zip = $this->anExportFromAnotherInstall();
        $this->chooseTheDatabase();

        User::query()->create(['name' => 'Already Here', 'email' => 'here@example.test', 'password' => 'a long and private passphrase']);

        $this->followingRedirects()
            ->from(route('install.import'))
            ->post(route('install.import.store'), ['export' => $this->upload($zip)])
            ->assertOk()
            ->assertSee('already holds data');

        $this->assertSame(1, User::query()->count());
        $this->assertFalse(app(InstallState::class)->isInstalled());
    }

    public function test_choosing_no_file_asks_for_one(): void
    {
        $this->chooseTheDatabase();

        $this->from(route('install.import'))
            ->post(route('install.import.store'), [])
            ->assertRedirect(route('install.import'))
            ->assertSessionHasErrors(['export' => 'Choose the export file made by the other install.']);
    }

    public function test_something_that_is_not_a_file_asks_for_one_too(): void
    {
        $this->chooseTheDatabase();

        $this->from(route('install.import'))
            ->post(route('install.import.store'), ['export' => 'export.zip'])
            ->assertRedirect(route('install.import'))
            ->assertSessionHasErrors('export');

        $this->assertFalse(app(InstallState::class)->isInstalled());
    }

    // It is closed ------------------------------------------------------------

    public function test_a_finished_install_cannot_be_imported_into_from_the_browser(): void
    {
        $zip = $this->anExportFromAnotherInstall();
        $this->chooseTheDatabase();

        // Setup finishes some other way, and then someone posts an export.
        app(InstallState::class)->markInstalled();
        $before = $this->stateOfInstall();

        $this->post(route('install.import.store'), ['export' => $this->upload($zip)])->assertRedirect(route('login'));
        $this->get(route('install.import'))->assertRedirect(route('login'));

        $this->assertSame($before, $this->stateOfInstall());
        $this->assertSame([], $this->setupDatabase->prepared);
    }

    public function test_uploads_are_limited_to_a_few_a_minute(): void
    {
        $this->chooseTheDatabase();

        foreach (range(1, 6) as $attempt) {
            $this->post(route('install.import.store'), [])->assertRedirect();
        }

        $this->post(route('install.import.store'), [])->assertStatus(429);
    }
}
