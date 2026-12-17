<?php

namespace Tests\Feature\Backup;

use Anvil\Platform\Backup\BackupKeyFile;
use Anvil\Platform\Backup\BackupSecret;
use Anvil\Platform\Backup\BackupService;
use Anvil\Platform\Backup\KeySource;
use Anvil\Platform\Install\RestoredNotice;
use Anvil\Platform\InstallState;
use Anvil\Platform\SetupCode;
use Anvil\Platform\Support\UploadLimits;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ViewErrorBag;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\RunsOnEngines;
use Tests\Concerns\StartsUninstalled;
use Tests\Support\AssertsStrictMarkup;
use Tests\Support\MakesBackups;
use Tests\Support\MovesAnInstall;
use Tests\Support\RecordingSecretKeeper;
use Tests\Support\WalksTheSetupWizard;
use Tests\TestCase;

/**
 * Restoring an encrypted backup on the setup pages, instead of making an owner:
 * what a person with no command line (the desktop app) uses. It is the same
 * restore as "php artisan anvil:backup:restore", so these tests are about the
 * page around it: when it opens, what it accepts, that every refusal changes
 * nothing, the upload limits, the rate limit, and that no uploaded file, no
 * decrypted archive and no secret is left anywhere afterwards.
 *
 * Each test starts the way setup starts on web hosting, with the setup code
 * already entered (see WalksTheSetupWizard), and has a backup made by "another
 * install" ready: a filled install that was backed up and then wiped.
 */
class InstallRestoreTest extends TestCase
{
    use AssertsStrictMarkup;
    use MakesBackups;
    use MovesAnInstall;
    use RunsOnEngines;
    use StartsUninstalled;
    use WalksTheSetupWizard;

    /** What the other install held, as rows of text, to compare with what came back. @var array<string, mixed> */
    private array $expectedRows = [];

    /**
     * A filled install, made ready to be backed up: tables, rows, files, and the installed marker
     * (a backup is made by an installed install; the new one is not installed yet).
     */
    private function fillTheOtherInstall(): void
    {
        $this->makeTransferTables();
        $this->fillInstall();
        $this->expectedRows = $this->snapshot();

        app(InstallState::class)->markInstalled();
    }

    /**
     * Back the other install up with a key file or a passphrase, and keep the backup (and the key file) out of
     * its data folder, which the move to the new computer wipes.
     *
     * @return array{string, string|null}
     */
    private function sealTheOtherInstall(bool $withPassphrase): array
    {
        if ($withPassphrase) {
            $this->usePassphrase();
        } else {
            config(['anvil.backup.passphrase' => null]);
            $this->useKeyFile();
        }

        $backup = $this->copyOut($this->makeBackup()->path, ($withPassphrase ? 'passphrase' : 'keyfile').'-backup.anvilbak');
        $copyOfKey = $withPassphrase ? null : $this->copyOut($this->dataDirectory().DIRECTORY_SEPARATOR.'backup.key', 'saved-copy.key');

        return [$backup, $copyOfKey];
    }

    /** The new computer: an empty database and data folder (it keeps the setup code the person entered), and no key. */
    private function moveToTheNewComputer(): void
    {
        $this->migrateFreshOnTheSelectedEngine();
        $this->makeTransferTables();
        $this->clearDataFolder([SetupCode::FILE]);
        config(['anvil.backup.passphrase' => null]);
    }

    /**
     * A backup of a filled install, after which the database and the data folder are empty again,
     * as on a new computer. Returns the backup file, the saved copy of the key file (null for a
     * passphrase) and the passphrase (null for a key file).
     *
     * @return array{string, string|null, string|null}
     */
    private function aBackupFromAnotherInstall(bool $withPassphrase = false): array
    {
        $this->fillTheOtherInstall();
        [$backup, $copyOfKey] = $this->sealTheOtherInstall($withPassphrase);
        $this->moveToTheNewComputer();

        return [$backup, $copyOfKey, $withPassphrase ? self::BACKUP_PASSPHRASE : null];
    }

    private function upload(string $path, string $name = 'backup.anvilbak'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, (string) file_get_contents($path));
    }

    private function chooseTheDatabase(): void
    {
        $this->post(route('install.database.store'), $this->sqliteAnswers())->assertRedirect(route('install.owner'));
    }

    /** Post the restore form. @param array<string, mixed> $fields */
    private function restore(array $fields): TestResponse
    {
        return $this->from(route('install.restore'))->post(route('install.restore.store'), $fields);
    }

    /**
     * The sign-in page as the browser gets it after a restore: the redirect set a cookie with the notice, and the
     * browser sends it back. (The notice is in a cookie because the setup pages and the installed application keep
     * their sessions in different places: see Anvil\Platform\Install\RestoredNotice.)
     */
    private function signInPageAfter(TestResponse $restore): TestResponse
    {
        $cookie = $restore->getCookie(RestoredNotice::COOKIE);
        $this->assertNotNull($cookie, 'the restore sets the cookie with the notice');

        return $this->withCookie(RestoredNotice::COOKIE, $cookie->getValue())->get(route('login'));
    }

    /**
     * What a restore could change (see stateOfInstall), without the empty lock file that every restore
     * attempt makes in the backups folder before it looks at anything.
     *
     * @return array<string, mixed>
     */
    private function installState(): array
    {
        $state = $this->stateOfInstall();
        unset($state['files']['backups/.anvil-backup.lock']);

        return $state;
    }

    /** The message the last request sent the person back with, for the backup box. */
    private function refusal(string $field = 'backup'): string
    {
        $errors = session('errors');
        $messages = is_array($errors) ? ($errors['default']['messages'][$field] ?? []) : $errors->get($field);

        return (string) ($messages[0] ?? '');
    }

    /** Nothing from the upload or the restore is left lying around. */
    private function assertNoWorkFilesLeft(): void
    {
        $this->assertSame([], $this->workFilesLeft());
        $this->assertSame([], glob($this->scratchFolder().DIRECTORY_SEPARATOR.'.anvil-*') ?: [], 'a hidden file was left in the private tmp folder');
        $this->assertSame([], glob($this->scratchFolder().DIRECTORY_SEPARATOR.'*') ?: [], 'a file was left in the private tmp folder');
    }

    /**
     * Prove that a restore that was refused changed nothing and used up nothing.
     *
     * @param  array<string, mixed>  $before
     */
    private function assertNothingChanged(array $before, bool $databaseWasPrepared = false): void
    {
        $this->assertSame($before, $this->installState());
        $this->assertFalse(app(InstallState::class)->isInstalled());
        $this->assertFileExists(app(SetupCode::class)->path(), 'a refused restore must not use up the setup code');
        $this->assertNoWorkFilesLeft();

        if (! $databaseWasPrepared) {
            $this->assertSame([], $this->setupDatabase->prepared, 'the database was touched for a backup that was refused before it');
        }
    }

    // The way in ---------------------------------------------------------------------------------------

    public function test_the_owner_step_offers_the_restore_next_to_the_import(): void
    {
        $this->chooseTheDatabase();

        $response = $this->get(route('install.owner'))
            ->assertOk()
            ->assertSee('Moving from another install?')
            ->assertSee('href="'.route('install.import').'"', false)
            ->assertSee('href="'.route('install.restore').'"', false)
            ->assertSee('If you have an encrypted backup');

        $this->assertStrictMarkup($response->getContent(), 'owner step with the restore link');
    }

    public function test_the_restore_page_explains_itself_asks_for_a_backup_and_a_key_and_shows_the_limit(): void
    {
        $this->chooseTheDatabase();
        $this->app->instance(UploadLimits::class, $this->limits('64M', '70M'));

        $response = $this->get(route('install.restore'))
            ->assertOk()
            ->assertSee('Restore from a backup')
            ->assertSee('Both installs must be the same version')
            ->assertSee('If anything is wrong with the backup or the key, nothing is restored')
            ->assertSee('The key is not part of the backup')
            ->assertSee('This server accepts files up to 64 MB.')
            ->assertSee('type="file"', false)
            ->assertSee('name="backup"', false)
            ->assertSee('name="key_file"', false)
            ->assertSee('name="passphrase"', false)
            ->assertSee('enctype="multipart/form-data"', false)
            ->assertSee('href="'.route('install.owner').'"', false);

        $html = $response->getContent();
        $this->assertStrictMarkup($html, 'restore page');
        $this->assertMatchesRegularExpression('~<input id="field-passphrase"\s+type="password"\s+name="passphrase"\s+aria-describedby="field-passphrase-help"\s+autocomplete="off"~', $html);
        $this->assertDoesNotMatchRegularExpression('~<input id="field-passphrase"[^>]*\svalue=~', $html, 'a passphrase box never has a value');
        $this->assertDoesNotMatchRegularExpression('~<input id="field-backup"[^>]*disabled~', $html);
    }

    public function test_the_page_uses_the_smaller_of_the_two_php_limits(): void
    {
        $this->chooseTheDatabase();

        $this->app->instance(UploadLimits::class, $this->limits('64M', '8M'));
        $this->get(route('install.restore'))->assertSee('This server accepts files up to 8 MB.');

        $this->app->instance(UploadLimits::class, $this->limits('2M', '0'));
        $this->get(route('install.restore'))->assertSee('This server accepts files up to 2 MB.');

        $this->app->instance(UploadLimits::class, $this->limits('0', '-1'));
        $this->get(route('install.restore'))->assertSee('This server sets no limit on the size of an upload.');
    }

    public function test_the_page_says_so_and_turns_the_form_off_when_php_cannot_open_backups_or_take_uploads(): void
    {
        $html = view('anvil-platform::install.restore', ['missing' => 'PHP on this server has no libsodium support (the sodium extension), so backups cannot be made or opened here.', 'uploadsOn' => true, 'uploadLimit' => '2 MB', 'tooBig' => null, 'keepRefusal' => null, 'errors' => new ViewErrorBag])->render();

        $this->assertStringContainsString('Backups cannot be opened here', $html);
        $this->assertStringContainsString('no libsodium support', $html);
        $this->assertMatchesRegularExpression('~<input id="field-backup"[^>]*\sdisabled~', $html);
        $this->assertMatchesRegularExpression('~<button type="submit" class="button primary" disabled\s*>Restore</button>~', $html);
        $this->assertStrictMarkup($html, 'restore page without sodium');

        $html = view('anvil-platform::install.restore', ['missing' => null, 'uploadsOn' => false, 'uploadLimit' => '2 MB', 'tooBig' => null, 'keepRefusal' => null, 'errors' => new ViewErrorBag])->render();

        $this->assertStringContainsString('Uploads are switched off', $html);
        $this->assertStringContainsString('php artisan anvil:backup:restore', $html);
        $this->assertMatchesRegularExpression('~<input id="field-key-file"[^>]*\sdisabled~', $html);
        $this->assertMatchesRegularExpression('~<input id="field-passphrase"[^>]*\sdisabled~', $html);
    }

    // It works ---------------------------------------------------------------------------------------------

    public function test_the_secrets_a_backup_carries_reach_the_applications_keeper_through_the_wizards_own_connection(): void
    {
        // Books keeps no secret; a keeper that exists only in the tests stands in for an application that does.
        RecordingSecretKeeper::reset();
        config(['anvil.backup_secrets' => ['vault_key' => RecordingSecretKeeper::class]]);
        RecordingSecretKeeper::$give = $secret = random_bytes(32);

        try {
            [$backup, $keyCopy] = $this->aBackupFromAnotherInstall();
            RecordingSecretKeeper::$give = null;
            $this->chooseTheDatabase();

            $this->restore(['backup' => $this->upload($backup), 'key_file' => $this->upload($keyCopy, 'backup.key')])
                ->assertRedirect(route('login'));

            $this->assertSame($this->expectedRows, $this->snapshot());
            $this->assertCount(1, RecordingSecretKeeper::$received);
            $this->assertSame(bin2hex($secret), bin2hex((string) RecordingSecretKeeper::$received[0]['secret']));
            $this->assertSame(3, RecordingSecretKeeper::$received[0]['users'], 'the keeper reads the rows the restore just put in, through the connection it is given');
            $this->assertGreaterThanOrEqual(1, RecordingSecretKeeper::$received[0]['transaction_level']);
            $this->assertNoWorkFilesLeft();
        } finally {
            RecordingSecretKeeper::reset();
        }
    }

    public function test_a_backup_is_restored_with_its_key_file_instead_of_making_an_owner(): void
    {
        [$backup, $keyCopy] = $this->aBackupFromAnotherInstall();
        $this->chooseTheDatabase();

        $this->restore(['backup' => $this->upload($backup), 'key_file' => $this->upload($keyCopy, 'backup.key')])
            ->assertRedirect(route('login'));

        // The accounts came with the backup, and every row of every table is the other install's, as text.
        $this->assertSame(['zoe@example.test', 'lee@example.test', 'sam@example.test'], User::query()->orderBy('id')->pluck('email')->all());
        $this->assertSame($this->expectedRows, $this->snapshot());

        // The database was got ready as when setup finishes, and its section of settings.json is the one chosen in the wizard.
        $this->assertSame([['driver' => 'sqlite', 'file' => 'books.sqlite']], $this->setupDatabase->prepared);

        $settingsFile = $this->dataDirectory().DIRECTORY_SEPARATOR.'settings.json';
        $settings = json_decode((string) file_get_contents($settingsFile), true, 8, JSON_THROW_ON_ERROR);
        $this->assertSame(['database', 'business', 'timezone', 'chart_of_accounts'], array_keys($settings));
        $this->assertSame(['driver' => 'sqlite', 'file' => 'books.sqlite'], $settings['database']);
        $this->assertSame('Harbor Studio', $settings['business']['name']);
        $this->assertSame('America/Chicago', $settings['timezone'], 'a restore keeps the time zone the backup carries');
        $this->assertStringNotContainsString(self::SOURCE_DATABASE_PASSWORD, (string) file_get_contents($settingsFile));

        // Setup is finished: the marker is there, the code is gone, the wizard is forgotten, the logo and accent are back.
        $this->assertTrue(app(InstallState::class)->isInstalled());
        $this->assertFileDoesNotExist(app(SetupCode::class)->path());
        $this->assertNull(session('install'));
        $this->assertFileExists($this->dataDirectory().DIRECTORY_SEPARATOR.'branding.json');
        $this->assertSame($this->tinyPng(), file_get_contents($this->dataDirectory().DIRECTORY_SEPARATOR.'branding'.DIRECTORY_SEPARATOR.'logo.png'));

        // The key does not travel with a backup: this install has none, and the key file was not kept.
        $this->assertFileDoesNotExist($this->dataDirectory().DIRECTORY_SEPARATOR.'backup.key');
        $this->assertNoWorkFilesLeft();
    }

    public function test_a_backup_is_restored_with_a_typed_passphrase(): void
    {
        [$backup, , $passphrase] = $this->aBackupFromAnotherInstall(withPassphrase: true);
        $this->chooseTheDatabase();

        $this->restore(['backup' => $this->upload($backup), 'passphrase' => $passphrase])->assertRedirect(route('login'));

        $this->assertSame($this->expectedRows, $this->snapshot());
        $this->assertTrue(app(InstallState::class)->isInstalled());
        $this->assertNoWorkFilesLeft();
    }

    public function test_a_passphrase_is_used_exactly_as_typed_spaces_included(): void
    {
        // Passphrases are not trimmed, like passwords: a space at the end is part of it.
        config(['anvil.backup.passphrase' => 'correct horse battery staple ']);
        $this->makeTransferTables();
        $this->fillInstall();
        app(InstallState::class)->markInstalled();
        $backup = $this->copyOut($this->makeBackup()->path, 'spaces.anvilbak');
        $this->migrateFreshOnTheSelectedEngine();
        $this->makeTransferTables();
        $this->clearDataFolder([SetupCode::FILE]);
        config(['anvil.backup.passphrase' => null]);
        $this->chooseTheDatabase();

        $this->restore(['backup' => $this->upload($backup), 'passphrase' => 'correct horse battery staple'])->assertRedirect(route('install.restore'));
        $this->assertFalse(app(InstallState::class)->isInstalled());

        $this->restore(['backup' => $this->upload($backup), 'passphrase' => 'correct horse battery staple '])->assertRedirect(route('login'));
        $this->assertTrue(app(InstallState::class)->isInstalled());
    }

    public function test_after_the_restore_the_person_is_told_what_is_next_and_an_account_from_the_backup_signs_in(): void
    {
        [$backup, $keyCopy] = $this->aBackupFromAnotherInstall();
        $this->chooseTheDatabase();

        $restored = $this->restore(['backup' => $this->upload($backup), 'key_file' => $this->upload($keyCopy, 'backup.key')])->assertRedirect(route('login'));

        $this->signInPageAfter($restored)
            ->assertOk()
            ->assertSee('Your books were restored from the backup made on')
            ->assertSee('Sign in with an account from the install it came from.')
            ->assertSee('This install has no backup key yet')
            ->assertSee('Settings &gt; Backups', false);

        $this->get('/install')->assertRedirect(route('login'));
        $this->get(route('install.restore'))->assertRedirect(route('login'));

        $this->post('/login', ['email' => 'lee@example.test', 'password' => 'Known password two'])->assertRedirect(route('home'));
        $this->assertAuthenticated();
    }

    public function test_the_restored_install_has_no_key_so_the_home_page_tells_the_owner_to_make_one(): void
    {
        [$backup, $keyCopy] = $this->aBackupFromAnotherInstall();
        $this->chooseTheDatabase();
        $this->restore(['backup' => $this->upload($backup), 'key_file' => $this->upload($keyCopy, 'backup.key')])->assertRedirect(route('login'));

        // The first account of the restored install is the owner: Zoe, id 1.
        $this->post('/login', ['email' => 'zoe@example.test', 'password' => 'Known password one'])->assertRedirect(route('home'));

        $this->get('/')->assertOk()->assertSee('Backups are not set up yet');
    }

    public function test_the_restore_uses_the_database_the_environment_names_when_it_names_one(): void
    {
        [$backup, $keyCopy] = $this->aBackupFromAnotherInstall();
        config(['anvil.database_from_environment' => true]);
        $this->post(route('install.database.store'))->assertRedirect(route('install.owner'));

        $this->restore(['backup' => $this->upload($backup), 'key_file' => $this->upload($keyCopy, 'backup.key')])->assertRedirect(route('login'));

        $this->assertSame([null], $this->setupDatabase->prepared);
        $settings = json_decode((string) file_get_contents($this->dataDirectory().DIRECTORY_SEPARATOR.'settings.json'), true, 8, JSON_THROW_ON_ERROR);
        $this->assertArrayNotHasKey('database', $settings, 'the environment keeps naming the database');
        $this->assertSame($this->expectedRows, $this->snapshot());
    }

    // It is refused: nothing changes ----------------------------------------------------------------------------

    public function test_another_key_file_is_refused_and_nothing_is_touched_not_even_the_database(): void
    {
        [$backup] = $this->aBackupFromAnotherInstall();
        $this->chooseTheDatabase();
        $before = $this->installState();

        $other = $this->scratch().DIRECTORY_SEPARATOR.'other.key';
        BackupKeyFile::create($other);

        $this->followingRedirects()
            ->from(route('install.restore'))
            ->post(route('install.restore.store'), ['backup' => $this->upload($backup), 'key_file' => $this->upload($other, 'other.key')])
            ->assertOk()
            ->assertSee('The passphrase or key file does not open this backup');

        $this->assertNothingChanged($before);
    }

    public function test_a_wrong_passphrase_even_a_slightly_wrong_one_is_refused(): void
    {
        [$backup] = $this->aBackupFromAnotherInstall(withPassphrase: true);
        $this->chooseTheDatabase();
        $before = $this->installState();

        foreach (['correct horse battery staple 42', 'Correct horse battery staple 41', 'a completely different passphrase', self::BACKUP_PASSPHRASE.' '] as $passphrase) {
            $this->restore(['backup' => $this->upload($backup), 'passphrase' => $passphrase])->assertRedirect(route('install.restore'));
            $this->assertSame('The passphrase or key file does not open this backup, or the header of the backup has been changed. Nothing was restored.', $this->refusal());
            $this->assertNothingChanged($before);
        }
    }

    public function test_the_wrong_kind_of_secret_is_refused_with_the_reason(): void
    {
        $this->fillTheOtherInstall();
        [$keyBackup, $keyCopy] = $this->sealTheOtherInstall(false);
        [$passphraseBackup] = $this->sealTheOtherInstall(true);
        $this->moveToTheNewComputer();
        $this->chooseTheDatabase();
        $before = $this->installState();

        $this->restore(['backup' => $this->upload($keyBackup), 'passphrase' => 'a passphrase that is long enough'])->assertRedirect(route('install.restore'));
        $this->assertStringContainsString('sealed with a key file, but a passphrase was given', $this->refusal());
        $this->assertNothingChanged($before);

        $this->restore(['backup' => $this->upload($passphraseBackup), 'key_file' => $this->upload($keyCopy, 'backup.key')])->assertRedirect(route('install.restore'));
        $this->assertStringContainsString('sealed with a passphrase, but a key file was given', $this->refusal());
        $this->assertNothingChanged($before);
    }

    public function test_no_key_at_all_or_two_at_once_is_refused_before_the_backup_is_even_stored(): void
    {
        [$backup, $keyCopy] = $this->aBackupFromAnotherInstall();
        $this->chooseTheDatabase();
        $before = $this->installState();

        $this->restore(['backup' => $this->upload($backup)])->assertRedirect(route('install.restore'));
        $this->assertSame('Give the key file that opens this backup, or the passphrase it was made with.', $this->refusal());
        $this->assertNothingChanged($before);

        $this->restore(['backup' => $this->upload($backup), 'key_file' => $this->upload($keyCopy, 'backup.key'), 'passphrase' => 'a passphrase that is long enough'])->assertRedirect(route('install.restore'));
        $this->assertSame('Give either the key file or the passphrase, not both.', $this->refusal());
        $this->assertNothingChanged($before);
    }

    public function test_a_short_passphrase_and_a_key_file_that_is_not_one_are_refused(): void
    {
        [$backup] = $this->aBackupFromAnotherInstall();
        $this->chooseTheDatabase();
        $before = $this->installState();

        $this->restore(['backup' => $this->upload($backup), 'passphrase' => 'short'])->assertRedirect(route('install.restore'));
        $this->assertStringContainsString('too short', $this->refusal());
        $this->assertNothingChanged($before);

        foreach (["anvil-backup-key:1:AAAA\n", "just some text\n", "anvil-backup-key:1:\n"] as $text) {
            $file = UploadedFile::fake()->createWithContent('backup.key', $text);
            $this->restore(['backup' => $this->upload($backup), 'key_file' => $file])->assertRedirect(route('install.restore'));
            $this->assertNotSame('', $this->refusal());
            $this->assertNothingChanged($before);
        }
    }

    public function test_a_file_that_is_not_a_backup_or_is_damaged_is_refused(): void
    {
        [$backup, $keyCopy] = $this->aBackupFromAnotherInstall();
        $this->chooseTheDatabase();
        $before = $this->installState();
        $bytes = (string) file_get_contents($backup);

        $cases = [
            'not a backup at all' => 'This is not a backup file, only some text.',
            'cut short' => substr($bytes, 0, intdiv(strlen($bytes), 2)),
            'bytes added' => $bytes.'extra',
            'a changed byte in the header' => self::flipped($bytes, 40),
            'a changed byte in the sealed data' => self::flipped($bytes, intdiv(strlen($bytes), 2)),
            'a changed byte in the wrapped key' => self::flipped($bytes, 12 + 1024 + 10),
            'empty' => '',
        ];

        foreach ($cases as $label => $contents) {
            // Six tries a minute are allowed; there are more cases than that.
            $this->travelTo(now()->addMinutes(2));

            $file = UploadedFile::fake()->createWithContent('backup.anvilbak', $contents);

            $this->restore(['backup' => $file, 'key_file' => $this->upload($keyCopy, 'backup.key')])->assertRedirect(route('install.restore'));

            $this->assertNotSame('', $this->refusal(), $label);
            $this->assertNothingChanged($before);
        }
    }

    public function test_a_backup_from_another_product_or_version_is_refused(): void
    {
        [, $keyCopy] = $this->aBackupFromAnotherInstall();
        $this->chooseTheDatabase();
        $before = $this->installState();

        $archive = $this->exportInstall();
        $secret = $this->secretFromKeyFile($keyCopy);

        $other = $this->sealArchive($archive, $secret, product: 'keep');
        $this->restore(['backup' => $this->upload($other), 'key_file' => $this->upload($keyCopy, 'backup.key')])->assertRedirect(route('install.restore'));
        $this->assertStringContainsString('different product', $this->refusal());
        $this->assertNothingChanged($before);

        $older = $this->sealArchive($archive, $secret, version: '9.9.9');
        $this->restore(['backup' => $this->upload($older), 'key_file' => $this->upload($keyCopy, 'backup.key')])->assertRedirect(route('install.restore'));
        $this->assertStringContainsString('different version', $this->refusal());
        $this->assertStringContainsString('Restore between the same version', $this->refusal());
        $this->assertNothingChanged($before);
    }

    public function test_a_database_that_already_holds_data_is_refused_and_keeps_it(): void
    {
        [$backup, $keyCopy] = $this->aBackupFromAnotherInstall();
        $this->chooseTheDatabase();

        User::query()->create(['name' => 'Already Here', 'email' => 'here@example.test', 'password' => 'a long and private passphrase']);
        $before = $this->installState();

        $this->followingRedirects()
            ->from(route('install.restore'))
            ->post(route('install.restore.store'), ['backup' => $this->upload($backup), 'key_file' => $this->upload($keyCopy, 'backup.key')])
            ->assertOk()
            ->assertSee('already holds data');

        $this->assertNothingChanged($before, databaseWasPrepared: true);
        $this->assertSame(1, User::query()->count());
    }

    public function test_a_database_with_a_different_layout_is_refused(): void
    {
        [$backup, $keyCopy] = $this->aBackupFromAnotherInstall();
        $this->chooseTheDatabase();

        Schema::table('zz_test_accounts', function ($table): void {
            $table->string('extra_column')->nullable();
        });
        $before = $this->installState();

        $this->restore(['backup' => $this->upload($backup), 'key_file' => $this->upload($keyCopy, 'backup.key')])->assertRedirect(route('install.restore'));

        $this->assertStringContainsString('Export and import between the same version.', $this->refusal());
        $this->assertNothingChanged($before, databaseWasPrepared: true);
    }

    public function test_a_restore_that_finds_another_backup_running_waits_for_none_and_changes_nothing(): void
    {
        [$backup, $keyCopy] = $this->aBackupFromAnotherInstall();
        $this->chooseTheDatabase();
        $before = $this->installState();

        mkdir($this->backupsFolder(), 0700, true);
        $holder = fopen($this->backupsFolder().DIRECTORY_SEPARATOR.'.anvil-backup.lock', 'c');
        $this->assertTrue(flock($holder, LOCK_EX | LOCK_NB));

        $this->restore(['backup' => $this->upload($backup), 'key_file' => $this->upload($keyCopy, 'backup.key')])->assertRedirect(route('install.restore'));
        $this->assertStringContainsString('Another backup or restore is running right now', $this->refusal());

        flock($holder, LOCK_UN);
        fclose($holder);
        @unlink($this->backupsFolder().DIRECTORY_SEPARATOR.'.anvil-backup.lock');
        @rmdir($this->backupsFolder());

        $this->assertSame($before, $this->installState());
        $this->assertFalse(app(InstallState::class)->isInstalled());
    }

    public function test_after_a_refusal_the_right_key_still_restores(): void
    {
        [$backup, $keyCopy] = $this->aBackupFromAnotherInstall();
        $this->chooseTheDatabase();

        $other = $this->scratch().DIRECTORY_SEPARATOR.'other.key';
        BackupKeyFile::create($other);

        $this->restore(['backup' => $this->upload($backup), 'key_file' => $this->upload($other, 'other.key')])->assertRedirect(route('install.restore'));
        $this->restore(['backup' => $this->upload($backup), 'key_file' => $this->upload($keyCopy, 'backup.key')])->assertRedirect(route('login'));

        $this->assertSame($this->expectedRows, $this->snapshot());
    }

    // Choosing nothing, and uploads that go wrong ---------------------------------------------------------------------

    public function test_choosing_no_backup_asks_for_one(): void
    {
        $this->chooseTheDatabase();

        $this->restore([])
            ->assertRedirect(route('install.restore'))
            ->assertSessionHasErrors(['backup' => 'Choose the backup file made by the other install. It ends in .anvilbak.']);

        $this->restore(['backup' => 'backup.anvilbak'])
            ->assertRedirect(route('install.restore'))
            ->assertSessionHasErrors('backup');

        $this->assertFalse(app(InstallState::class)->isInstalled());
        $this->assertSame([], $this->setupDatabase->prepared);
    }

    public function test_a_file_over_the_servers_upload_limit_gets_a_message_that_names_the_limit(): void
    {
        $this->chooseTheDatabase();
        $this->app->instance(UploadLimits::class, $this->limits('2M', '8M'));

        // What PHP hands over when the file is bigger than upload_max_filesize: an upload with an error and no temporary file.
        $tooBig = new UploadedFile('', 'big.anvilbak', null, UPLOAD_ERR_INI_SIZE, true);

        $response = $this->followingRedirects()->from(route('install.restore'))->post(route('install.restore.store'), ['backup' => $tooBig, 'passphrase' => 'a passphrase that is long enough']);

        $response->assertOk()
            ->assertSee('That file is larger than this server accepts (2 MB), so nothing was uploaded.')
            ->assertSee('upload_max_filesize')
            ->assertSee('php artisan anvil:backup:restore');
        $this->assertStrictMarkup($response->getContent(), 'restore page with the limit message');

        $this->assertFalse(app(InstallState::class)->isInstalled());
        $this->assertSame([], $this->setupDatabase->prepared);
        $this->assertNoWorkFilesLeft();
    }

    public function test_other_upload_failures_have_their_own_plain_message(): void
    {
        $this->chooseTheDatabase();

        $partial = new UploadedFile('', 'half.anvilbak', null, UPLOAD_ERR_PARTIAL, true);
        $this->restore(['backup' => $partial])->assertRedirect(route('install.restore'));
        $this->assertSame('The backup file did not arrive whole. Try uploading it again.', $this->refusal());

        $noTemporaryFolder = new UploadedFile('', 'x.anvilbak', null, UPLOAD_ERR_NO_TMP_DIR, true);
        $this->restore(['backup' => $noTemporaryFolder])->assertRedirect(route('install.restore'));
        $this->assertStringContainsString('could not be uploaded', $this->refusal());
    }

    public function test_a_key_file_that_is_too_big_to_be_one_is_refused(): void
    {
        [$backup] = $this->aBackupFromAnotherInstall();
        $this->chooseTheDatabase();

        $this->restore(['backup' => $this->upload($backup), 'key_file' => UploadedFile::fake()->createWithContent('backup.key', str_repeat('x', 40000))])
            ->assertRedirect(route('install.restore'))
            ->assertSessionHasErrors('key_file');

        $this->assertSame([], $this->setupDatabase->prepared);
    }

    public function test_a_request_bigger_than_phps_whole_request_limit_is_sent_back_to_the_page_which_names_the_limit(): void
    {
        if (UploadLimits::toBytes((string) ini_get('post_max_size')) <= 0) {
            $this->markTestSkipped('PHP here has no limit on a whole request (post_max_size), so none can be exceeded.');
        }

        $this->chooseTheDatabase();
        $this->app->instance(UploadLimits::class, $this->limits('2M', '3M'));

        // PHP throws a request that is over post_max_size away whole, form token included, and Laravel answers
        // it with a bare 413 before the session even starts. On this page that becomes a message with the limit.
        $this->call('POST', route('install.restore.store'), [], [], [], ['CONTENT_LENGTH' => 10 * 1024 ** 3])
            ->assertRedirect(route('install.restore', ['too_large' => 1]));

        $this->get(route('install.restore', ['too_large' => 1]))
            ->assertOk()
            ->assertSee('That file is too big for this server')
            ->assertSee('larger than this server accepts (2 MB)')
            ->assertSee('upload_max_filesize');

        $this->get(route('install.restore'))->assertOk()->assertDontSee('too big for this server');

        $this->assertFalse(app(InstallState::class)->isInstalled());
        $this->assertSame([], $this->setupDatabase->prepared);
        $this->assertNoWorkFilesLeft();
    }

    public function test_the_flag_in_the_address_is_all_that_is_added_and_nothing_the_visitor_sent_comes_back(): void
    {
        if (UploadLimits::toBytes((string) ini_get('post_max_size')) <= 0) {
            $this->markTestSkipped('PHP here has no limit on a whole request (post_max_size), so none can be exceeded.');
        }

        $this->chooseTheDatabase();

        $response = $this->call('POST', route('install.restore.store').'?passphrase=secret-in-the-address', ['passphrase' => 'secret-in-the-body'], [], [], ['CONTENT_LENGTH' => 10 * 1024 ** 3]);

        $this->assertSame(route('install.restore', ['too_large' => 1]), $response->headers->get('Location'));
    }

    public function test_a_request_that_is_too_big_anywhere_else_is_still_an_error_page(): void
    {
        if (UploadLimits::toBytes((string) ini_get('post_max_size')) <= 0) {
            $this->markTestSkipped('PHP here has no limit on a whole request (post_max_size), so none can be exceeded.');
        }

        $this->chooseTheDatabase();

        foreach ([route('install.import.store'), route('install.owner.store'), route('install.database.store')] as $url) {
            $this->call('POST', $url, [], [], [], ['CONTENT_LENGTH' => 10 * 1024 ** 3])->assertStatus(413);
        }
    }

    public function test_the_upload_limit_message_is_there_for_an_upload_that_arrives_with_an_error_and_not_only_for_the_big_request(): void
    {
        $this->chooseTheDatabase();
        $this->app->instance(UploadLimits::class, $this->limits('64M', '8M'));

        $tooBig = new UploadedFile('', 'big.anvilbak', null, UPLOAD_ERR_FORM_SIZE, true);

        $this->restore(['backup' => $tooBig])->assertRedirect(route('install.restore'));
        $this->assertStringContainsString('larger than this server accepts (8 MB)', $this->refusal());
    }

    // It is closed -----------------------------------------------------------------------------------------------------

    public function test_it_is_closed_until_the_setup_code_has_been_entered(): void
    {
        $this->flushSession();
        $this->get(route('install.restore'))->assertRedirect(route('install.welcome'));
        $this->post(route('install.restore.store'), ['backup' => UploadedFile::fake()->createWithContent('b.anvilbak', 'x')])->assertRedirect(route('install.welcome'));
    }

    public function test_it_is_closed_until_the_database_step_is_done(): void
    {
        $this->get(route('install.restore'))->assertRedirect(route('install.database'));
        $this->post(route('install.restore.store'), ['backup' => UploadedFile::fake()->createWithContent('b.anvilbak', 'x')])->assertRedirect(route('install.database'));
    }

    public function test_a_wrong_code_does_not_open_it(): void
    {
        $this->flushSession();
        $this->post(route('install.unlock'), ['code' => 'AAAA-AAAA-AAAA-AAAA']);

        $this->get(route('install.restore'))->assertRedirect(route('install.welcome'));
    }

    public function test_a_finished_install_cannot_be_restored_into_from_the_browser(): void
    {
        [$backup, $keyCopy] = $this->aBackupFromAnotherInstall();
        $this->chooseTheDatabase();

        // Setup finishes some other way, and then someone posts a backup.
        app(InstallState::class)->markInstalled();
        $before = $this->installState();

        $this->restore(['backup' => $this->upload($backup), 'key_file' => $this->upload($keyCopy, 'backup.key')])->assertRedirect(route('login'));
        $this->get(route('install.restore'))->assertRedirect(route('login'));

        $this->assertSame($before, $this->installState());
        $this->assertSame([], $this->setupDatabase->prepared);
        $this->assertNoWorkFilesLeft();
    }

    public function test_the_restore_cannot_be_used_twice(): void
    {
        [$backup, $keyCopy] = $this->aBackupFromAnotherInstall();
        $this->chooseTheDatabase();
        $this->restore(['backup' => $this->upload($backup), 'key_file' => $this->upload($keyCopy, 'backup.key')])->assertRedirect(route('login'));
        $rows = $this->snapshot();

        $this->restore(['backup' => $this->upload($backup), 'key_file' => $this->upload($keyCopy, 'backup.key')])->assertRedirect(route('login'));

        $this->assertSame($rows, $this->snapshot());
        $this->assertCount(1, $this->setupDatabase->prepared);
    }

    // The rate limit -----------------------------------------------------------------------------------------------------

    public function test_uploads_are_limited_to_a_few_a_minute_for_each_network_address(): void
    {
        $this->chooseTheDatabase();

        foreach (range(1, 6) as $attempt) {
            $this->post(route('install.restore.store'), [])->assertRedirect();
        }

        $this->post(route('install.restore.store'), [])->assertStatus(429);
        $this->post(route('install.import.store'), [])->assertRedirect();

        // Another address has its own count (its own session as well: it enters the code itself).
        $this->flushSession();
        $this->withServerVariables(['REMOTE_ADDR' => '10.20.30.40']);
        $this->unlockSetup();
        $this->chooseTheDatabase();

        $this->post(route('install.restore.store'), [])->assertRedirect(route('install.restore'));
    }

    public function test_a_try_that_is_refused_counts_against_the_limit_too(): void
    {
        [$backup] = $this->aBackupFromAnotherInstall();
        $this->chooseTheDatabase();

        $other = $this->scratch().DIRECTORY_SEPARATOR.'other.key';
        BackupKeyFile::create($other);

        foreach (range(1, 6) as $attempt) {
            $this->restore(['backup' => $this->upload($backup), 'key_file' => $this->upload($other, 'other.key')])->assertRedirect(route('install.restore'));
        }

        $this->restore(['backup' => $this->upload($backup), 'key_file' => $this->upload($other, 'other.key')])->assertStatus(429);
    }

    // Nothing secret is left anywhere ------------------------------------------------------------------------------------

    /**
     * Everything a restore produced that could hold a secret, as text: the log, the session, the data folder,
     * the pages, the database.
     *
     * @param  array<string, string>  $pages
     * @return array<string, string>
     */
    private function everythingAfterwards(callable $log, array $pages): array
    {
        $texts = $pages;
        $texts['application log'] = $log();
        $texts['session'] = json_encode(session()->all(), JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE) ?: '';

        foreach ($this->dataFolderFiles() as $relative => $hash) {
            $path = $this->dataDirectory().DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $relative);
            $texts['data folder: '.$relative] = (string) file_get_contents($path);
        }

        $texts['database'] = json_encode($this->snapshot(), JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE) ?: '';

        return $texts;
    }

    public function test_a_key_file_is_never_written_or_shown_anywhere(): void
    {
        $log = $this->captureLog();
        [$backup, $keyCopy] = $this->aBackupFromAnotherInstall();
        $key = BackupKeyFile::read($keyCopy);
        $this->chooseTheDatabase();

        $other = $this->scratch().DIRECTORY_SEPARATOR.'other.key';
        BackupKeyFile::create($other);
        $otherKey = BackupKeyFile::read($other);

        $pages = [];
        $pages['refused page'] = $this->followingRedirects()->from(route('install.restore'))
            ->post(route('install.restore.store'), ['backup' => $this->upload($backup), 'key_file' => $this->upload($other, 'other.key')])->getContent();
        $pages['restore page'] = $this->get(route('install.restore'))->getContent();
        $restored = $this->restore(['backup' => $this->upload($backup), 'key_file' => $this->upload($keyCopy, 'backup.key')])->assertRedirect(route('login'));
        $pages['sign-in page'] = $this->signInPageAfter($restored)->getContent();

        $texts = $this->everythingAfterwards($log, $pages);

        foreach ([$key, $otherKey] as $secret) {
            foreach ([$secret, base64_encode($secret), bin2hex($secret), rtrim(strtr(base64_encode($secret), '+/', '-_'), '=')] as $needle) {
                foreach ($texts as $where => $text) {
                    $this->assertStringNotContainsString($needle, $text, "a key is in: {$where}");
                }
            }
        }

        foreach ($texts as $where => $text) {
            $this->assertStringNotContainsString('anvil-backup-key:1:', $text, "a key file line is in: {$where}");
        }

        $this->assertArrayHasKey('data folder: settings.json', $texts, 'the data folder is there to be searched');
    }

    public function test_a_passphrase_is_never_written_or_shown_anywhere_and_never_put_back_in_the_form(): void
    {
        $log = $this->captureLog();
        [$backup, , $passphrase] = $this->aBackupFromAnotherInstall(withPassphrase: true);
        $this->chooseTheDatabase();

        $wrong = 'a wrong passphrase that is long';
        $pages = [];

        // Refused by the controller, and refused by the form check (no backup file chosen): both send the person back.
        $pages['refused page'] = $this->followingRedirects()->from(route('install.restore'))
            ->post(route('install.restore.store'), ['backup' => $this->upload($backup), 'passphrase' => $wrong])->getContent();
        $pages['form check page'] = $this->followingRedirects()->from(route('install.restore'))
            ->post(route('install.restore.store'), ['passphrase' => $passphrase])->getContent();
        $this->assertSame([], session()->getOldInput(), 'what was typed is not flashed back');

        $restored = $this->restore(['backup' => $this->upload($backup), 'passphrase' => $passphrase])->assertRedirect(route('login'));
        $pages['sign-in page'] = $this->signInPageAfter($restored)->getContent();

        $texts = $this->everythingAfterwards($log, $pages);

        foreach ([$passphrase, $wrong, base64_encode($passphrase), bin2hex($passphrase), 'correct horse battery'] as $needle) {
            foreach ($texts as $where => $text) {
                $this->assertStringNotContainsString($needle, $text, "a passphrase is in: {$where}");
            }
        }
    }

    public function test_the_secret_is_not_in_the_log_when_a_restore_fails_half_way(): void
    {
        $log = $this->captureLog();
        [$backup, $keyCopy] = $this->aBackupFromAnotherInstall();
        $key = BackupKeyFile::read($keyCopy);
        $this->chooseTheDatabase();

        // The restore fails after the backup was opened: the database already holds an account.
        User::query()->create(['name' => 'Already Here', 'email' => 'here@example.test', 'password' => 'a long and private passphrase']);
        $this->restore(['backup' => $this->upload($backup), 'key_file' => $this->upload($keyCopy, 'backup.key')])->assertRedirect(route('install.restore'));

        $text = $log();
        $this->assertStringNotContainsString(base64_encode($key), $text);
        $this->assertStringNotContainsString(bin2hex($key), $text);
        $this->assertNoWorkFilesLeft();
    }

    public function test_the_secret_is_not_in_an_exception_trace_of_a_refused_restore(): void
    {
        [$backup] = $this->aBackupFromAnotherInstall(withPassphrase: true);
        $this->chooseTheDatabase();

        try {
            app(BackupService::class)->restore($backup, BackupSecret::passphrase('a wrong passphrase that is long'));
            $this->fail('the restore was not refused');
        } catch (\Throwable $exception) {
            $this->assertStringNotContainsString('a wrong passphrase that is long', $exception->getMessage().$exception->getTraceAsString());
        }
    }

    // Keeping the key file for new backups -----------------------------------------------------------------------------

    /** The key file where this install's own backup key goes. */
    private function keptKeyPath(): string
    {
        return $this->dataDirectory().DIRECTORY_SEPARATOR.'backup.key';
    }

    /**
     * What backup-key.json says.
     *
     * @return array<string, mixed>
     */
    private function keyStateFile(): array
    {
        $path = $this->dataDirectory().DIRECTORY_SEPARATOR.'backup-key.json';

        return is_file($path) ? json_decode((string) file_get_contents($path), true, 4, JSON_THROW_ON_ERROR) : [];
    }

    public function test_the_restore_page_offers_to_keep_the_key_file_and_the_box_is_off(): void
    {
        $this->chooseTheDatabase();

        $response = $this->get(route('install.restore'))
            ->assertOk()
            ->assertSee('Keep this key file for future backups')
            ->assertSee('Off unless you tick it.')
            ->assertSee('It works with a key file only, never with a passphrase.')
            ->assertSee('name="keep_key"', false);

        $html = $response->getContent();
        $this->assertStrictMarkup($html, 'restore page with the keep-key box');
        $this->assertMatchesRegularExpression('~<input id="field-keep-key" type="checkbox" name="keep_key" value="1" aria-describedby="field-keep-key-help"\s*>~', $html, 'the box is not ticked');
        $this->assertStringContainsString('id="field-keep-key-help"', $html);
    }

    public function test_the_box_is_replaced_by_the_reason_when_this_install_already_has_a_backup_key(): void
    {
        $this->chooseTheDatabase();
        $own = $this->scratch().DIRECTORY_SEPARATOR.'own.key';
        BackupKeyFile::create($own);
        config(['anvil.backup.key_file' => $own]);

        $this->get(route('install.restore'))
            ->assertOk()
            ->assertDontSee('name="keep_key"', false)
            ->assertSee('This install already has a backup key')
            ->assertSee('so the key file was not kept and nothing was changed');
    }

    public function test_a_ticked_box_keeps_the_key_file_as_the_backup_key_with_the_protections_of_a_key_made_here(): void
    {
        [$backup, $keyCopy] = $this->aBackupFromAnotherInstall();
        $original = BackupKeyFile::read($keyCopy);
        $this->chooseTheDatabase();

        $restored = $this->restore(['backup' => $this->upload($backup), 'key_file' => $this->upload($keyCopy, 'backup.key'), 'keep_key' => '1'])->assertRedirect(route('login'));

        // The books came back, and the key is in place as backup.key: the same key, written as the app writes its own.
        $this->assertSame($this->expectedRows, $this->snapshot());
        $this->assertFileExists($this->keptKeyPath());
        $this->assertSame($original, BackupKeyFile::read($this->keptKeyPath()));
        $this->assertSame(BackupKeyFile::contentsFor($original), file_get_contents($this->keptKeyPath()));

        if (PHP_OS_FAMILY !== 'Windows') {
            $this->assertSame('0600', substr(sprintf('%o', fileperms($this->keptKeyPath())), -4), 'the kept key is private to its owner');
        }

        // It is recorded: when it was kept, and no copy is confirmed yet, so the owner is reminded.
        $state = $this->keyStateFile();
        $this->assertNotNull($state['kept_at']);
        $this->assertSame($state['made_at'], $state['kept_at']);
        $this->assertNull($state['saved_at']);
        $this->assertSame(0, $state['downloads']);

        $this->signInPageAfter($restored)
            ->assertOk()
            ->assertSee('Your books were restored from the backup made on')
            ->assertSee('The key file you uploaded was kept as this install&#039;s backup key', false)
            ->assertDontSee('This install has no backup key yet');

        $this->assertNoWorkFilesLeft();
    }

    public function test_the_restored_install_goes_on_backing_up_with_the_kept_key_and_the_old_key_still_opens_the_new_backups(): void
    {
        [$backup, $keyCopy] = $this->aBackupFromAnotherInstall();
        $this->chooseTheDatabase();
        $this->restore(['backup' => $this->upload($backup), 'key_file' => $this->upload($keyCopy, 'backup.key'), 'keep_key' => '1'])->assertRedirect(route('login'));

        // The install is set up for backups again, with no further step.
        $this->assertTrue(app(KeySource::class)->describe()['set']);
        $made = $this->makeBackup();
        $this->assertFileExists($made->path);

        // The new backup is opened by the key the person already had.
        [$exit, $output] = $this->artisanRun('anvil:backup:verify', ['file' => $made->path, '--key-file' => $keyCopy]);
        $this->assertSame(0, $exit, $output);

        // The reminder to save a copy is on the home page for the owner, as for a key made here.
        $this->post('/login', ['email' => 'zoe@example.test', 'password' => 'Known password one'])->assertRedirect(route('home'));
        $this->get('/')->assertOk()->assertSee('Save a copy of your backup key')->assertDontSee('Backups are not set up yet');
    }

    public function test_without_the_box_nothing_is_kept_and_the_install_has_no_key(): void
    {
        [$backup, $keyCopy] = $this->aBackupFromAnotherInstall();
        $this->chooseTheDatabase();

        $this->restore(['backup' => $this->upload($backup), 'key_file' => $this->upload($keyCopy, 'backup.key')])->assertRedirect(route('login'));

        $this->assertFileDoesNotExist($this->keptKeyPath());
        $this->assertArrayNotHasKey('kept_at', $this->keyStateFile());
        $this->assertFalse(app(KeySource::class)->describe()['set']);
    }

    public function test_a_box_sent_as_zero_is_the_same_as_no_box(): void
    {
        [$backup, $keyCopy] = $this->aBackupFromAnotherInstall();
        $this->chooseTheDatabase();

        $restored = $this->restore(['backup' => $this->upload($backup), 'key_file' => $this->upload($keyCopy, 'backup.key'), 'keep_key' => '0'])->assertRedirect(route('login'));

        $this->assertFileDoesNotExist($this->keptKeyPath());
        $this->signInPageAfter($restored)->assertSee('This install has no backup key yet');
    }

    public function test_the_kept_file_carries_nothing_over_from_the_uploaded_one_but_the_key(): void
    {
        [$backup, $keyCopy] = $this->aBackupFromAnotherInstall();
        $key = BackupKeyFile::read($keyCopy);
        $this->chooseTheDatabase();

        // An editor's byte order mark, comments and blank lines around the key line.
        $lines = array_values(array_filter(explode("\n", (string) file_get_contents($keyCopy)), static fn (string $line): bool => str_starts_with($line, 'anvil-backup-key:')));
        $untidy = "\xEF\xBB\xBF# my notes: the password manager entry is called Books\r\n\r\n".$lines[0]."\r\n# end\r\n";

        $this->restore(['backup' => $this->upload($backup), 'key_file' => UploadedFile::fake()->createWithContent('backup.key', $untidy), 'keep_key' => '1'])->assertRedirect(route('login'));

        $this->assertSame(BackupKeyFile::contentsFor($key), file_get_contents($this->keptKeyPath()));
        $this->assertStringNotContainsString('password manager entry', (string) file_get_contents($this->keptKeyPath()));
    }

    public function test_the_box_with_a_passphrase_is_refused_before_anything_is_restored(): void
    {
        [$backup, , $passphrase] = $this->aBackupFromAnotherInstall(withPassphrase: true);
        $this->chooseTheDatabase();
        $before = $this->installState();

        $this->restore(['backup' => $this->upload($backup), 'passphrase' => $passphrase, 'keep_key' => '1'])->assertRedirect(route('install.restore'));

        $this->assertStringContainsString('A passphrase is never stored by this app', $this->refusal());
        $this->assertStringContainsString('ANVIL_BACKUP_PASSPHRASE', $this->refusal());
        $this->assertNothingChanged($before);
        $this->assertFileDoesNotExist($this->keptKeyPath());

        // And the same backup restores when the box is left empty.
        $this->restore(['backup' => $this->upload($backup), 'passphrase' => $passphrase])->assertRedirect(route('login'));
        $this->assertFileDoesNotExist($this->keptKeyPath());
    }

    public function test_the_box_when_this_install_already_has_a_key_is_refused_before_anything_is_restored_and_the_key_stays(): void
    {
        [$backup, $keyCopy] = $this->aBackupFromAnotherInstall();
        $this->chooseTheDatabase();
        $own = $this->scratch().DIRECTORY_SEPARATOR.'own.key';
        BackupKeyFile::create($own);
        config(['anvil.backup.key_file' => $own]);
        $ownBytes = (string) file_get_contents($own);
        $before = $this->installState();

        $this->restore(['backup' => $this->upload($backup), 'key_file' => $this->upload($keyCopy, 'backup.key'), 'keep_key' => '1'])->assertRedirect(route('install.restore'));

        $this->assertStringContainsString('This install already has a backup key', $this->refusal());
        $this->assertStringContainsString('Leave the "Keep this key file" box empty', $this->refusal());
        $this->assertNothingChanged($before);
        $this->assertSame($ownBytes, file_get_contents($own));
        $this->assertFileDoesNotExist($this->keptKeyPath());
    }

    public function test_a_key_file_already_in_the_data_folder_is_never_replaced(): void
    {
        [$backup, $keyCopy] = $this->aBackupFromAnotherInstall();
        $this->chooseTheDatabase();
        $present = BackupKeyFile::newContents();
        file_put_contents($this->keptKeyPath(), $present);
        $before = $this->installState();

        $this->restore(['backup' => $this->upload($backup), 'key_file' => $this->upload($keyCopy, 'backup.key'), 'keep_key' => '1'])->assertRedirect(route('install.restore'));

        $this->assertNotSame('', $this->refusal());
        $this->assertNothingChanged($before);
        $this->assertSame($present, file_get_contents($this->keptKeyPath()), 'the key that was there is untouched');
    }

    public function test_a_key_that_cannot_be_kept_after_the_restore_does_not_undo_it_and_the_person_is_told(): void
    {
        [$backup, $keyCopy] = $this->aBackupFromAnotherInstall();
        $this->chooseTheDatabase();

        // Something that is not a file is in the way of backup.key: the page cannot see that, the write finds it.
        mkdir($this->keptKeyPath(), 0700, true);

        $restored = $this->restore(['backup' => $this->upload($backup), 'key_file' => $this->upload($keyCopy, 'backup.key'), 'keep_key' => '1'])->assertRedirect(route('login'));

        $this->assertSame($this->expectedRows, $this->snapshot(), 'the books are restored');
        $this->assertTrue(app(InstallState::class)->isInstalled());
        $this->assertDirectoryExists($this->keptKeyPath());

        $this->signInPageAfter($restored)
            ->assertOk()
            ->assertSee('Your books were restored from the backup made on')
            ->assertSee('The key file could not be kept')
            ->assertSee('This install has no backup key yet');
        $this->assertNoWorkFilesLeft();
    }

    public function test_a_box_that_is_not_a_yes_or_a_no_is_sent_back_and_nothing_is_restored(): void
    {
        [$backup, $keyCopy] = $this->aBackupFromAnotherInstall();
        $this->chooseTheDatabase();
        $before = $this->installState();

        $this->restore(['backup' => $this->upload($backup), 'key_file' => $this->upload($keyCopy, 'backup.key'), 'keep_key' => 'maybe'])
            ->assertRedirect(route('install.restore'))
            ->assertSessionHasErrors(['keep_key' => 'The choice to keep the key was not understood. Tick the box or leave it empty.']);

        $this->assertNothingChanged($before);
    }

    public function test_a_wrong_key_with_the_box_ticked_keeps_nothing(): void
    {
        [$backup] = $this->aBackupFromAnotherInstall();
        $this->chooseTheDatabase();
        $before = $this->installState();

        $other = $this->scratch().DIRECTORY_SEPARATOR.'other.key';
        BackupKeyFile::create($other);

        $this->restore(['backup' => $this->upload($backup), 'key_file' => $this->upload($other, 'other.key'), 'keep_key' => '1'])->assertRedirect(route('install.restore'));

        $this->assertSame('The passphrase or key file does not open this backup, or the header of the backup has been changed. Nothing was restored.', $this->refusal());
        $this->assertNothingChanged($before);
        $this->assertFileDoesNotExist($this->keptKeyPath());
        $this->assertSame([], $this->keyStateFile());
    }

    public function test_a_kept_key_is_in_the_key_file_and_nowhere_else_and_the_log_says_so_without_it(): void
    {
        $log = $this->captureLog();
        [$backup, $keyCopy] = $this->aBackupFromAnotherInstall();
        $key = BackupKeyFile::read($keyCopy);
        $this->chooseTheDatabase();

        $pages = ['restore page' => $this->get(route('install.restore'))->getContent()];
        $restored = $this->restore(['backup' => $this->upload($backup), 'key_file' => $this->upload($keyCopy, 'backup.key'), 'keep_key' => '1'])->assertRedirect(route('login'));
        $pages['sign-in page'] = $this->signInPageAfter($restored)->getContent();

        $texts = $this->everythingAfterwards($log, $pages);

        // The key file itself is the one place the key is meant to be.
        $this->assertArrayHasKey('data folder: backup.key', $texts);
        unset($texts['data folder: backup.key']);

        foreach ([$key, base64_encode($key), bin2hex($key), rtrim(strtr(base64_encode($key), '+/', '-_'), '=')] as $needle) {
            foreach ($texts as $where => $text) {
                $this->assertStringNotContainsString($needle, $text, "the key is in: {$where}");
            }
        }

        foreach ($texts as $where => $text) {
            $this->assertStringNotContainsString('anvil-backup-key:1:', $text, "a key file line is in: {$where}");
        }

        // The application log notes it, without the key.
        $this->assertStringContainsString('"event":"backup.key.kept"', $texts['application log']);
        $this->assertStringContainsString('A backup key file was kept after a restore.', $texts['application log']);
        $this->assertSame([], $this->workFilesLeft());
    }

    /** A stand-in for the server's PHP upload settings. */
    private function limits(string $uploadMax, string $postMax, bool $uploads = true): UploadLimits
    {
        return new class($uploadMax, $postMax, $uploads) extends UploadLimits
        {
            public function __construct(private readonly string $uploadMax, private readonly string $postMax, private readonly bool $uploads) {}

            protected function ini(string $name): string|false
            {
                return match ($name) {
                    'upload_max_filesize' => $this->uploadMax,
                    'post_max_size' => $this->postMax,
                    'file_uploads' => $this->uploads ? '1' : '',
                    default => false,
                };
            }
        };
    }
}
