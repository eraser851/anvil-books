<?php

namespace Tests\Feature\Backup;

use Anvil\Platform\Backup\BackupFormat;
use Anvil\Platform\Backup\BackupKeyFile;
use Anvil\Platform\Backup\BackupRuns;
use Anvil\Platform\SettingsStore;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\AssertsStrictMarkup;
use Tests\Support\MakesBackups;
use Tests\Support\MovesAnInstall;
use Tests\TestCase;

/**
 * Settings > Backups: the owner's page. Who may open it, what it says, "Back up
 * now", the key, the download and its limit.
 *
 * The owner is the first account (the lowest id in the users table; see
 * Anvil\Platform\Support\Owner), so these tests save two accounts: id 1, the owner, and id 2.
 */
class BackupsPageTest extends TestCase
{
    use AssertsStrictMarkup;
    use MakesBackups;
    use MovesAnInstall;
    use RunsOnEngines;

    private User $owner;

    private User $other;

    protected function setUp(): void
    {
        parent::setUp();

        foreach ([[1, 'Olive Owner', 'olive@example.test'], [2, 'Sam Second', 'sam2@example.test']] as [$id, $name, $email]) {
            DB::table('users')->insert(['id' => $id, 'name' => $name, 'email' => $email, 'password' => Hash::make('A long enough password')]);
        }

        $this->owner = User::query()->findOrFail(1);
        $this->other = User::query()->findOrFail(2);

        $this->actingAs($this->owner);
    }

    /** The install with data in it. Its first account (id 1) is the owner, and id 2 is the second. */
    private function fill(): void
    {
        DB::table('users')->delete();

        $this->makeTransferTables();
        $this->fillInstall();

        // The times in these tests are read on a UTC clock (the install they fill keeps Chicago time).
        app(SettingsStore::class)->updateTimezone('UTC');
    }

    /** @return array<string, array{string, string}> */
    public static function pages(): array
    {
        return [
            'the page' => ['get', '/settings/backups'],
            'back up now' => ['post', '/settings/backups'],
            'create a key file' => ['post', '/settings/backups/key'],
            'download' => ['post', '/settings/backups/download'],
        ];
    }

    // Who may use it -----------------------------------------------------------------

    #[DataProvider('pages')]
    public function test_anyone_but_the_owner_is_told_no_and_nothing_happens(string $method, string $address): void
    {
        $this->actingAs($this->other);

        $this->{$method}($address, ['file' => 'anvil-books-backup-20261022-023005.anvilbak'])->assertForbidden();

        $this->assertDirectoryDoesNotExist($this->backupsFolder());
        $this->assertFileDoesNotExist($this->dataDirectory().DIRECTORY_SEPARATOR.'backup.key');
        $this->assertFileDoesNotExist($this->dataDirectory().DIRECTORY_SEPARATOR.'backup-runs.json');
    }

    #[DataProvider('pages')]
    public function test_a_signed_out_visitor_is_sent_to_sign_in_and_nothing_happens(string $method, string $address): void
    {
        auth()->logout();

        $this->{$method}($address)->assertRedirect(route('login'));

        $this->assertDirectoryDoesNotExist($this->backupsFolder());
        $this->assertFileDoesNotExist($this->dataDirectory().DIRECTORY_SEPARATOR.'backup.key');
    }

    public function test_the_403_page_is_the_plain_one_and_says_nothing_about_backups(): void
    {
        $this->actingAs($this->other);

        $this->get('/settings/backups')
            ->assertForbidden()
            ->assertSee('You do not have permission to see this page.')
            ->assertDontSee('backup key');
    }

    public function test_a_person_who_is_not_in_the_database_is_not_the_owner(): void
    {
        // Signed in, but not a saved account: no one is the owner of nothing.
        $ghost = new User(['name' => 'Ghost', 'email' => 'ghost@example.test']);
        $ghost->id = 1000;
        $this->actingAs($ghost);

        $this->get('/settings/backups')->assertForbidden();
    }

    public function test_the_first_account_is_the_owner_even_if_it_is_not_number_one(): void
    {
        DB::table('users')->delete();
        DB::table('users')->insert([
            ['id' => 40, 'name' => 'Pat Imported', 'email' => 'pat@example.test', 'password' => 'x'],
            ['id' => 41, 'name' => 'Lee Later', 'email' => 'lee@example.test', 'password' => 'x'],
        ]);

        $this->actingAs(User::query()->findOrFail(41));
        $this->get('/settings/backups')->assertForbidden();

        $this->actingAs(User::query()->findOrFail(40));
        $this->get('/settings/backups')->assertOk();
    }

    public function test_only_the_owner_sees_the_link_in_the_sidebar(): void
    {
        $this->assertStringContainsString('href="'.route('backups.show').'"', $this->get('/settings/appearance')->getContent());

        $this->actingAs($this->other);

        $this->assertStringNotContainsString(route('backups.show'), $this->get('/settings/appearance')->assertOk()->getContent());
    }

    public function test_the_page_is_in_the_sidebar_and_marked_as_the_current_page(): void
    {
        $html = $this->get('/settings/backups')->assertOk()->getContent();

        $this->assertMatchesRegularExpression('~<a href="'.preg_quote(route('backups.show'), '~').'"\s+aria-current="page"\s*>Backups</a>~', $html);
    }

    // What it says -------------------------------------------------------------------

    public function test_a_new_install_says_there_is_no_backup_and_no_key_and_offers_a_key_file(): void
    {
        $response = $this->get('/settings/backups')
            ->assertOk()
            ->assertSee('Your last backup')
            ->assertSee('No backup has been made yet.')
            ->assertSee('No backup key is set')
            ->assertSee('Create a key file')
            ->assertSee('There are no backups in the backups folder yet.')
            ->assertSee('Nothing has run yet.')
            ->assertSee('Keep a copy of the key somewhere else')
            ->assertSee('This page never shows the key.');

        $this->assertStrictMarkup($response->getContent(), 'backups page');
        $this->assertMatchesRegularExpression('~<button type="submit" class="button primary" disabled\s*>Back up now</button>~', $response->getContent(), '"Back up now" needs a key');
    }

    public function test_it_says_when_the_daily_backup_happens_and_what_has_to_run_it(): void
    {
        $this->get('/settings/backups')
            ->assertSee('every day at 02:30 (UTC)', false)
            ->assertSee('php artisan schedule:run')
            ->assertSee('If the computer was switched off at that time, a catch-up check makes the missed backup later')
            ->assertSee('every hour while the scheduler runs, and each time the desktop app starts')
            ->assertSee('no backup from the last 24 hours')
            ->assertDontSee('makes no backup that day');

        config(['anvil.backup.catch_up_hours' => 6]);
        $this->get('/settings/backups')->assertSee('no backup from the last 6 hours')->assertSee('tries once a day at most');

        config(['anvil.backup.catch_up' => false]);
        $this->get('/settings/backups')
            ->assertSee('The catch-up check is switched off')
            ->assertSee('ANVIL_BACKUP_CATCH_UP')
            ->assertSee('makes no backup that day');

        config(['anvil.backup.catch_up' => true]);

        config(['anvil.backup.time' => '21:15', 'anvil.backup.timezone' => 'America/Chicago']);
        $this->get('/settings/backups')->assertSee('every day at 21:15 (America/Chicago)', false);

        config(['anvil.backup.schedule' => false]);
        $this->get('/settings/backups')->assertSee('The daily backup is switched off')->assertDontSee('every day at');
    }

    public function test_it_says_how_much_is_kept(): void
    {
        $this->get('/settings/backups')->assertSee('the last 7 days, 4 weeks and 12 months', false);

        config(['anvil.backup.keep' => ['daily' => 3, 'weekly' => 2, 'monthly' => 1]]);
        $this->get('/settings/backups')->assertSee('the last 3 days, 2 weeks and 1 months', false)->assertSee('The newest backup is always kept.');
        $this->get('/settings/backups')->assertSee('So is the backup made just before the last update');
    }

    public function test_it_explains_how_to_restore_and_why_not_here(): void
    {
        $this->get('/settings/backups')
            ->assertSee('How to restore a backup')
            ->assertSee('same version')
            ->assertSee('php artisan anvil:backup:verify', false)
            ->assertSee('php artisan anvil:backup:restore', false)
            ->assertSee('--key-file=', false)
            ->assertSee('--passphrase-file=', false)
            ->assertSee('Practice it once on a spare install');
    }

    public function test_the_key_is_described_by_where_it_comes_from_and_never_shown(): void
    {
        $path = $this->useKeyFile();
        $key = BackupKeyFile::read($path);

        $html = $this->get('/settings/backups')->assertOk()->getContent();

        $this->assertStringContainsString('a key file', $html);
        $this->assertStringContainsString('The key file backup.key in the data folder.', $html);
        $this->assertStringContainsString(e($path), $html);
        $this->assertStringNotContainsString(base64_encode($key), $html);
        $this->assertStringNotContainsString(bin2hex($key), $html);
        $this->assertStringNotContainsString('anvil-backup-key:1:', $html);
        $this->assertStringNotContainsString('Create a key file', $html, 'there is a key; the button is gone');
        $this->assertDoesNotMatchRegularExpression('~<button[^>]*disabled[^>]*>Back up now~', $html);
    }

    public function test_a_passphrase_is_described_by_its_setting_and_never_shown(): void
    {
        $this->usePassphrase();

        $html = $this->get('/settings/backups')->assertOk()->getContent();

        $this->assertStringContainsString('a passphrase', $html);
        $this->assertStringContainsString('ANVIL_BACKUP_PASSPHRASE', $html);
        $this->assertStringNotContainsString(self::BACKUP_PASSPHRASE, $html);
        $this->assertStringNotContainsString('correct horse', $html);
    }

    public function test_a_key_that_cannot_be_used_is_reported_and_backing_up_is_off(): void
    {
        config(['anvil.backup.passphrase' => 'too short']);

        $html = $this->get('/settings/backups')->assertOk()->getContent();

        $this->assertStringContainsString('The key cannot be used', $html);
        $this->assertStringContainsString('too short', $html);
        $this->assertMatchesRegularExpression('~<button type="submit" class="button primary" disabled\s*>Back up now</button>~', $html);
    }

    public function test_a_key_that_is_ignored_because_another_comes_first_is_named(): void
    {
        $this->useKeyFile();
        $this->usePassphrase();

        $this->get('/settings/backups')->assertSee('Not used, because another source comes first', false)->assertSee('backup.key');
    }

    public function test_the_page_changes_nothing_by_being_looked_at(): void
    {
        $this->useKeyFile();
        $before = $this->dataFolderFiles();

        $this->get('/settings/backups')->assertOk();

        $this->assertSame($before, $this->dataFolderFiles());
        $this->assertDirectoryDoesNotExist($this->backupsFolder());
    }

    public function test_a_catch_up_is_labelled_as_one_in_the_history_and_as_the_last_backup(): void
    {
        $this->useKeyFile();
        $this->fill();
        $this->travelTo(CarbonImmutable::parse('2026-10-22 09:15:00', 'UTC'));

        $this->artisanRun('anvil:backup:catch-up', ['--scheduled' => true]);
        $this->assertSame('catch-up', app(BackupRuns::class)->last()['trigger']);

        $html = $this->get('/settings/backups')->assertOk()->getContent();

        $this->assertMatchesRegularExpression('~<span class="status success">Checked</span>\s*2026-10-22 09:15 UTC, started by the catch-up check, because a scheduled backup was missed\.~', $html);
        $this->assertMatchesRegularExpression('~<td data-label="Started by">Catch-up</td>~', $html);
        $this->assertStrictMarkup($html, 'backups page after a catch-up');
    }

    public function test_what_the_run_log_says_is_escaped(): void
    {
        $this->useKeyFile();
        app(BackupRuns::class)->record(['at' => '2026-10-22T02:30:00Z', 'trigger' => 'scheduled', 'status' => 'failed', 'file' => null, 'bytes' => null, 'error' => '<script>alert(1)</script> & "quotes"']);

        $response = $this->get('/settings/backups')->assertOk();

        $this->assertStringNotContainsString('<script>alert(1)', $response->getContent());
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt; &amp; &quot;quotes&quot;', $response->getContent());
        $this->assertStrictMarkup($response->getContent(), 'backups page with an odd error');
    }

    // Making a key file ---------------------------------------------------------------

    public function test_the_page_can_make_the_key_file_once_and_never_shows_it(): void
    {
        $this->post('/settings/backups/key')->assertRedirect(route('backups.show'));

        $path = $this->dataDirectory().DIRECTORY_SEPARATOR.'backup.key';
        $this->assertFileExists($path);
        $key = BackupKeyFile::read($path);

        $html = $this->get('/settings/backups')->assertOk()->getContent();

        $this->assertStringContainsString('The key file was made. Copy it somewhere other than this computer now', $html);
        $this->assertStringNotContainsString(base64_encode($key), $html);
        $this->assertStringNotContainsString('anvil-backup-key:1:', $html);

        if (PHP_OS_FAMILY !== 'Windows') {
            $this->assertSame(0600, fileperms($path) & 0777);
        }

        // A second time changes nothing.
        $before = file_get_contents($path);
        $this->post('/settings/backups/key')->assertRedirect(route('backups.show'));
        $this->assertSame($before, file_get_contents($path));
        $this->get('/settings/backups')->assertSee('so no new key was made and nothing was changed');
    }

    public function test_it_does_not_make_a_key_when_the_environment_names_one(): void
    {
        $this->usePassphrase();

        $this->post('/settings/backups/key')->assertRedirect(route('backups.show'));

        $this->assertFileDoesNotExist($this->dataDirectory().DIRECTORY_SEPARATOR.'backup.key');
    }

    public function test_at_11_pm_in_chicago_the_times_are_on_the_installs_clock(): void
    {
        $this->useKeyFile();
        $this->fill();
        app(SettingsStore::class)->updateTimezone('America/Chicago');

        // 11:00:05 p.m. on November 10 in Chicago; the file's name stays in UTC, as it is stored.
        $this->travelTo(CarbonImmutable::parse('2026-11-11 05:00:05', 'UTC'));
        $this->post('/settings/backups')->assertRedirect(route('backups.show'));

        $this->assertSame(['anvil-books-backup-20261111-050005.anvilbak'], $this->backupNames());

        $html = $this->get('/settings/backups')->assertOk()->getContent();

        $this->assertMatchesRegularExpression('~<span class="status success">Checked</span>\s*2026-11-10 23:00 CST, started by &quot;Back up now&quot;\.~', $html);
        $this->assertStringNotContainsString('2026-11-11 05:00', $html);
        $this->assertStringContainsString("Times are on this install's clock: Chicago (Central Time).", $html);
        $this->assertStringContainsString('<p class="sidebar-status">Backed up today at 11:00 PM</p>', $html);
    }

    // Back up now ------------------------------------------------------------------------

    public function test_back_up_now_makes_a_checked_backup_and_the_page_lists_it(): void
    {
        $this->useKeyFile();
        $this->fill();
        $this->travelTo(CarbonImmutable::parse('2026-10-22 02:30:05', 'UTC'));

        $this->post('/settings/backups')->assertRedirect(route('backups.show'));

        $this->assertSame(['anvil-books-backup-20261022-023005.anvilbak'], $this->backupNames());

        $html = $this->get('/settings/backups')->assertOk()->getContent();

        $this->assertStringContainsString('Backup made and checked: anvil-books-backup-20261022-023005.anvilbak', $html);
        $this->assertStringContainsString('2026-10-22 02:30 UTC', $html);
        $this->assertMatchesRegularExpression('~<span class="status success">Checked</span>\s*2026-10-22 02:30 UTC, started by &quot;Back up now&quot;\.~', $html);
        $this->assertStringContainsString('<code>anvil-books-backup-20261022-023005.anvilbak</code>', $html);
        $this->assertMatchesRegularExpression('~\d+(\.\d+)? (KB|MB|bytes)~', $html);
        $this->assertStringContainsString('<code>'.e($this->backupsFolder()).'</code>', $html);
        $this->assertStrictMarkup($html, 'backups page after a backup');

        $this->assertSame('manual', app(BackupRuns::class)->last()['trigger']);
    }

    public function test_back_up_now_never_deletes_an_older_backup_even_from_the_same_day(): void
    {
        $this->useKeyFile();
        $this->fill();
        config(['anvil.backup.keep' => ['daily' => 1, 'weekly' => 0, 'monthly' => 0]]);

        $this->travelTo(CarbonImmutable::parse('2026-10-22 09:00:00', 'UTC'));
        $this->post('/settings/backups')->assertRedirect(route('backups.show'));

        // A manual backup before a risky change, and another after it.
        $this->travelTo(CarbonImmutable::parse('2026-10-22 17:00:00', 'UTC'));
        $this->post('/settings/backups')->assertRedirect(route('backups.show'));

        $this->assertSame(['anvil-books-backup-20261022-090000.anvilbak', 'anvil-books-backup-20261022-170000.anvilbak'], $this->backupNames());

        // The command and the schedule do clean up.
        $this->travelTo(CarbonImmutable::parse('2026-10-23 02:30:00', 'UTC'));
        $this->artisanRun('anvil:backup', ['--scheduled' => true]);

        $this->assertSame(['anvil-books-backup-20261023-023000.anvilbak'], $this->backupNames());
    }

    public function test_back_up_now_without_a_key_says_so_and_makes_nothing(): void
    {
        $this->post('/settings/backups')->assertRedirect(route('backups.show'));

        $html = $this->get('/settings/backups')->assertOk()->getContent();

        $this->assertStringContainsString('That did not work', $html);
        $this->assertStringContainsString('No backup key is set', $html);
        $this->assertSame([], is_dir($this->backupsFolder()) ? $this->backupNames() : []);

        // And the last backup is shown as failed, with the reason.
        $this->assertStringContainsString('The last backup failed', $html);
        $this->assertMatchesRegularExpression('~<span class="status danger">Failed</span>~', $html);
    }

    public function test_a_failed_scheduled_backup_shows_as_the_last_backup_with_its_reason(): void
    {
        app(BackupRuns::class)->record(['at' => '2026-10-21T02:30:00Z', 'trigger' => 'scheduled', 'status' => 'verified', 'file' => 'anvil-books-backup-20261021-023000.anvilbak', 'bytes' => 2048, 'error' => null]);
        app(BackupRuns::class)->record(['at' => '2026-10-22T02:30:00Z', 'trigger' => 'scheduled', 'status' => 'failed', 'file' => null, 'bytes' => null, 'error' => 'The backups folder cannot be written to.']);

        $html = $this->get('/settings/backups')->assertOk()->getContent();

        $this->assertMatchesRegularExpression('~Your last backup.*<span class="status danger">Failed</span>\s*2026-10-22 02:30 UTC, started by the schedule\.~s', $html);
        $this->assertStringContainsString('The last backup failed', $html);
        $this->assertStringContainsString('The backups folder cannot be written to.', $html);
        $this->assertStringContainsString('2026-10-21 02:30 UTC', $html, 'the history shows the earlier run too');
        $this->assertStringContainsString('<td data-label="Details" class="long-words">', $html, 'a reason that names a file by a long name breaks instead of widening the table');
    }

    public function test_back_up_now_is_limited_to_a_few_a_minute(): void
    {
        $this->useKeyFile();
        $this->fill();

        foreach (range(1, 3) as $attempt) {
            $this->post('/settings/backups')->assertRedirect(route('backups.show'));
        }

        $this->post('/settings/backups')->assertStatus(429);
        $this->get('/settings/backups')->assertOk();
    }

    // Download -----------------------------------------------------------------------------

    private function oneBackup(): string
    {
        $this->useKeyFile();
        $this->fill();

        return $this->makeBackup()->name;
    }

    public function test_a_backup_is_downloaded_as_it_is_and_stays_where_it_is(): void
    {
        $name = $this->oneBackup();
        $path = $this->backupsFolder().DIRECTORY_SEPARATOR.$name;
        $bytes = (string) file_get_contents($path);

        $response = $this->post('/settings/backups/download', ['file' => $name])
            ->assertOk()
            ->assertHeader('Content-Type', 'application/octet-stream')
            ->assertHeader('X-Content-Type-Options', 'nosniff');

        $this->assertSame('attachment; filename='.$name, $response->headers->get('Content-Disposition'));

        $cache = (string) $response->headers->get('Cache-Control');
        $this->assertStringContainsString('no-store', $cache);
        $this->assertStringContainsString('private', $cache);
        $this->assertStringNotContainsString('public', $cache);

        $this->assertInstanceOf(BinaryFileResponse::class, $response->baseResponse);

        ob_start();
        $response->baseResponse->sendContent();
        $sent = (string) ob_get_clean();

        $this->assertSame($bytes, $sent, 'the file is sent as it is: encrypted already');
        $this->assertFileExists($path, 'a download does not delete the backup');
        $this->assertSame($bytes, file_get_contents($path));
    }

    public function test_a_download_is_a_form_post_with_a_csrf_token_per_backup(): void
    {
        $name = $this->oneBackup();

        $html = $this->get('/settings/backups')->assertOk()->getContent();

        $this->assertMatchesRegularExpression('~<form method="post" action="'.preg_quote(route('backups.download'), '~').'"[^>]*>\s*<input type="hidden" name="_token"[^>]*>\s*<input type="hidden" name="file" value="'.preg_quote($name, '~').'">\s*<button type="submit" class="button secondary small">Download</button>~', $html);
    }

    /** @return array<string, array{string}> */
    public static function namesThatAreNotBackups(): array
    {
        return [
            'nothing' => [''],
            'a folder climb' => ['../settings.json'],
            'a folder climb to the key' => ['..'.DIRECTORY_SEPARATOR.'backup.key'],
            'a deeper climb' => ['../../../../etc/passwd'],
            'the key file' => ['backup.key'],
            'the run log' => ['backup-runs.json'],
            'the settings' => ['settings.json'],
            'a backup of another product' => ['anvil-keep-backup-20261022-023005.anvilbak'],
            'an export' => ['anvil-books-export-20261022-023005.zip'],
            'a backup that is not there' => ['anvil-books-backup-20200101-000000.anvilbak'],
            'a temporary file' => ['.anvil-backup-0123456789abcdef.tmp'],
            'the lock file' => ['.anvil-backup.lock'],
            'an absolute path' => ['/etc/passwd'],
            'a windows path' => ['C:\\Windows\\win.ini'],
            'a name with a null byte' => ["anvil-books-backup-20261022-023005.anvilbak\0.txt"],
            'a name with a line break' => ["anvil-books-backup-20261022-023005.anvilbak\n"],
        ];
    }

    #[DataProvider('namesThatAreNotBackups')]
    public function test_only_a_backup_the_folder_lists_can_be_downloaded(string $name): void
    {
        $this->oneBackup();

        // Things that really are in the data folder, to be sure they are not served. (The business
        // name itself is on every page, in the line a printed page starts with, so the marker is elsewhere.)
        file_put_contents($this->dataDirectory().DIRECTORY_SEPARATOR.'settings.json', '{"business":{"name":"Test Studio"},"note":"Secret Co"}');
        file_put_contents($this->backupsFolder().DIRECTORY_SEPARATOR.'.anvil-backup-0123456789abcdef.tmp', 'temporary');

        $response = $this->post('/settings/backups/download', ['file' => $name]);

        $response->assertRedirect(route('backups.show'));

        $html = $this->followingRedirects()->post('/settings/backups/download', ['file' => $name])->getContent();

        $this->assertStringContainsString('That backup is not in the backups folder, so nothing was downloaded.', $html);
        $this->assertStringNotContainsString('Secret Co', $html);
        $this->assertStringNotContainsString('temporary', $html);
    }

    public function test_a_file_that_is_not_text_in_the_request_is_refused_too(): void
    {
        $this->oneBackup();

        $this->post('/settings/backups/download', ['file' => ['anvil-books-backup-20261022-023005.anvilbak']])->assertRedirect(route('backups.show'));
        $this->post('/settings/backups/download', [])->assertRedirect(route('backups.show'));
    }

    public function test_downloads_are_limited_to_a_few_a_minute_and_the_page_is_not(): void
    {
        $name = $this->oneBackup();

        foreach (range(1, 6) as $attempt) {
            $this->post('/settings/backups/download', ['file' => $name])->assertOk();
        }

        $this->post('/settings/backups/download', ['file' => $name])->assertStatus(429);
        $this->get('/settings/backups')->assertOk();
    }

    public function test_the_limit_is_for_each_person_so_someone_who_may_not_use_the_page_cannot_use_up_the_owners(): void
    {
        $name = $this->oneBackup();

        $this->actingAs($this->other);

        // Told no, six times a minute; after that they are slowed down, which is still no.
        foreach (range(1, 6) as $attempt) {
            $this->post('/settings/backups/download', ['file' => $name])->assertForbidden();
        }

        $this->post('/settings/backups/download', ['file' => $name])->assertStatus(429);

        $this->actingAs($this->owner);

        foreach (range(1, 6) as $attempt) {
            $this->post('/settings/backups/download', ['file' => $name])->assertOk();
        }
    }

    public function test_the_list_shows_every_backup_newest_first_and_ignores_other_files(): void
    {
        $this->useKeyFile();
        mkdir($this->backupsFolder(), 0700, true);

        foreach (['2026-10-20 02:30:00', '2026-10-22 02:30:00', '2026-10-21 02:30:00'] as $time) {
            file_put_contents($this->backupsFolder().DIRECTORY_SEPARATOR.BackupFormat::fileName(CarbonImmutable::parse($time, 'UTC')), str_repeat('x', 1500));
        }

        file_put_contents($this->backupsFolder().DIRECTORY_SEPARATOR.'notes.txt', 'not a backup');

        $html = $this->get('/settings/backups')->assertOk()->getContent();

        $this->assertMatchesRegularExpression('~20261022-023000.*20261021-023000.*20261020-023000~s', $html);
        $this->assertStringNotContainsString('notes.txt', $html);
        $this->assertMatchesRegularExpression('~1(\.\d+)? KB~', $html);
    }
}
