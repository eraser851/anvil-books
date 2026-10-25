<?php

namespace Tests\Feature\Backup;

use Anvil\Platform\Backup\BackupKeyFile;
use Anvil\Platform\Backup\BackupKeyState;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\AssertsStrictMarkup;
use Tests\Support\MakesBackups;
use Tests\Support\MovesAnInstall;
use Tests\TestCase;

/**
 * Saving a copy of the backup key file: the owner is offered one download right
 * after the key file is made, and otherwise when they type their password; it is
 * limited, noted in the application log without the key, never shown on a page,
 * and reminded about until the owner says a copy is saved.
 *
 * The owner is the first account (id 1). Their password is PASSWORD.
 */
class BackupKeyCopyTest extends TestCase
{
    use AssertsStrictMarkup;
    use MakesBackups;
    use MovesAnInstall;
    use RunsOnEngines;

    private const PASSWORD = 'A long enough password';

    private User $owner;

    private User $other;

    protected function setUp(): void
    {
        parent::setUp();

        foreach ([[1, 'Olive Owner', 'olive@example.test'], [2, 'Sam Second', 'sam2@example.test']] as [$id, $name, $email]) {
            DB::table('users')->insert(['id' => $id, 'name' => $name, 'email' => $email, 'password' => Hash::make(self::PASSWORD)]);
        }

        $this->owner = User::query()->findOrFail(1);
        $this->other = User::query()->findOrFail(2);

        $this->actingAs($this->owner);
    }

    private function keyPath(): string
    {
        return $this->dataDirectory().DIRECTORY_SEPARATOR.'backup.key';
    }

    private function statePath(): string
    {
        return $this->dataDirectory().DIRECTORY_SEPARATOR.'backup-key.json';
    }

    /** @return array{made_at: string|null, saved_at: string|null, downloads: int, last_download_at: string|null} */
    private function state(): array
    {
        return app(BackupKeyState::class)->read();
    }

    /** Make the key file the way the page does, in this session. */
    private function makeKeyOnThePage(): void
    {
        $this->post('/settings/backups/key')->assertRedirect(route('backups.show'));
        $this->assertFileExists($this->keyPath());
    }

    /** Everything the key could be written as, so a test can look for it. @return array<string, string> */
    private function formsOfTheKey(): array
    {
        $key = BackupKeyFile::read($this->keyPath());
        $line = trim((string) substr((string) file_get_contents($this->keyPath()), (int) strrpos((string) file_get_contents($this->keyPath()), "\n", -2)));

        return [
            $key => 'raw key',
            base64_encode($key) => 'key in base64',
            bin2hex($key) => 'key in hex',
            rtrim(strtr(base64_encode($key), '+/', '-_'), '=') => 'key in url-safe base64',
            $line => 'key line',
            'anvil-backup-key:1:' => 'key file prefix',
        ];
    }

    /** The bytes a download response sends. */
    private function sent(TestResponse $response): string
    {
        $this->assertInstanceOf(BinaryFileResponse::class, $response->baseResponse);

        ob_start();
        $response->baseResponse->sendContent();

        return (string) ob_get_clean();
    }

    /** The application log goes to a file this test can read. @return callable(): string */
    private function captureLog(): callable
    {
        $path = $this->scratch().DIRECTORY_SEPARATOR.'application.log';

        config([
            'logging.default' => 'key-copy-test',
            'logging.channels.key-copy-test' => ['driver' => 'single', 'path' => $path, 'level' => 'debug'],
        ]);

        Log::info('log capture is working');

        $this->beforeApplicationDestroyed(static function (): void {
            Log::forgetChannel('key-copy-test');
        });

        return static fn (): string => is_file($path) ? (string) file_get_contents($path) : '';
    }

    // The offer right after the key is made -------------------------------------------------------

    public function test_the_key_file_is_made_and_the_page_offers_one_copy_without_a_password(): void
    {
        $this->makeKeyOnThePage();

        $response = $this->get('/settings/backups')->assertOk();
        $html = $response->getContent();

        $response
            ->assertSee('Save a copy of your key')
            ->assertSee('The key file was just made, so you can download one copy now without your password.')
            ->assertSee('Download a copy of the key file')
            ->assertSee('I have saved a copy')
            ->assertSee('Without the key, no one can open a backup, including you and including the project.')
            ->assertSee('protects them only from someone who gets the backups alone')
            ->assertDontSee('name="password"', false);

        $this->assertStrictMarkup($html, 'backups page right after the key was made');
        $this->assertMatchesRegularExpression('~<form method="post" action="'.preg_quote(route('backups.key.copy'), '~').'"[^>]*>\s*<input type="hidden" name="_token"~', $html);

        foreach ($this->formsOfTheKey() as $needle => $what) {
            $this->assertStringNotContainsString((string) $needle, $html, "the {$what} is on the page");
        }

        $this->assertNotNull($this->state()['made_at']);
        $this->assertNull($this->state()['saved_at']);
    }

    public function test_the_copy_right_after_the_key_is_made_downloads_the_key_file_as_it_is_and_only_once(): void
    {
        $this->makeKeyOnThePage();
        $original = (string) file_get_contents($this->keyPath());

        $response = $this->post('/settings/backups/key/copy')
            ->assertOk()
            ->assertHeader('Content-Type', 'application/octet-stream')
            ->assertHeader('X-Content-Type-Options', 'nosniff');

        $this->assertSame('attachment; filename=anvil-books-backup.key', $response->headers->get('Content-Disposition'));

        $cache = (string) $response->headers->get('Cache-Control');
        $this->assertStringContainsString('no-store', $cache);
        $this->assertStringContainsString('private', $cache);
        $this->assertStringNotContainsString('public', $cache);

        $this->assertSame($original, $this->sent($response), 'the copy is the key file itself');
        $this->assertSame($original, file_get_contents($this->keyPath()), 'the key file is untouched');

        // The key file is a valid key file: the copy can be used to restore.
        $this->assertSame(32, strlen(BackupKeyFile::parse($this->sent($response))));

        $state = $this->state();
        $this->assertSame(1, $state['downloads']);
        $this->assertNotNull($state['last_download_at']);

        // The offer was for one copy. A second request without the password gets none.
        $this->post('/settings/backups/key/copy')->assertRedirect(route('backups.show'));
        $this->get('/settings/backups')
            ->assertSee('Type your password to download a copy of the key file.')
            ->assertSee('name="password"', false)
            ->assertDontSee('without your password');

        $this->assertSame(1, $this->state()['downloads']);
    }

    public function test_the_offer_ends_after_a_quarter_of_an_hour(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-10-22 09:00:00', 'UTC'));
        $this->makeKeyOnThePage();

        $this->travelTo(CarbonImmutable::parse('2026-10-22 09:14:00', 'UTC'));
        $this->get('/settings/backups')->assertSee('without your password');

        $this->travelTo(CarbonImmutable::parse('2026-10-22 09:16:00', 'UTC'));
        $this->get('/settings/backups')->assertDontSee('without your password')->assertSee('name="password"', false);
        $this->post('/settings/backups/key/copy')->assertRedirect(route('backups.show'));

        $this->assertSame(0, $this->state()['downloads']);
    }

    public function test_the_offer_is_for_the_key_that_was_just_made_and_not_for_a_later_one(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-10-22 09:00:00', 'UTC'));
        $this->makeKeyOnThePage();

        // The key file is replaced by another (a command, a few minutes later): the page's offer does not carry over.
        unlink($this->keyPath());
        $this->travelTo(CarbonImmutable::parse('2026-10-22 09:05:00', 'UTC'));
        $this->artisanRun('anvil:backup:key');

        $this->post('/settings/backups/key/copy')->assertRedirect(route('backups.show'));
        $this->assertSame(0, $this->state()['downloads']);
    }

    public function test_a_key_made_by_the_command_gives_no_free_copy_and_a_reminder(): void
    {
        [$exit, $output] = $this->artisanRun('anvil:backup:key');

        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('Settings > Backups', $output);
        $this->assertStringContainsString('It asks for your password', $output);
        $this->assertStringContainsString('protects them only from someone who has the backups alone', $output);
        $this->assertNotNull($this->state()['made_at'], 'the app knows the key was made');

        $this->post('/settings/backups/key/copy')->assertRedirect(route('backups.show'));
        $this->assertSame(0, $this->state()['downloads']);

        $this->get('/')->assertOk()->assertSee('Save a copy of your backup key');
    }

    // The copy with the password -----------------------------------------------------------------------

    public function test_the_page_asks_for_the_password_when_there_is_no_offer(): void
    {
        $this->useKeyFile();

        $html = $this->get('/settings/backups')->assertOk()->getContent();

        $this->assertStringContainsString('name="password"', $html);
        $this->assertStringContainsString('Needed to download a copy of the key file.', $html);
        $this->assertMatchesRegularExpression('~<input id="field-password"\s+type="password"~', $html);
        $this->assertStringNotContainsString('without your password', $html);
        $this->assertStrictMarkup($html, 'backups page with the password box');
    }

    public function test_the_right_password_downloads_a_copy_any_time(): void
    {
        $this->useKeyFile();
        $original = (string) file_get_contents($this->keyPath());

        foreach ([1, 2] as $time) {
            $response = $this->post('/settings/backups/key/copy', ['password' => self::PASSWORD])->assertOk();

            $this->assertSame($original, $this->sent($response));
            $this->assertSame($time, $this->state()['downloads']);
        }
    }

    public function test_a_wrong_password_sends_nothing_and_says_so(): void
    {
        $this->useKeyFile();

        $response = $this->followingRedirects()->post('/settings/backups/key/copy', ['password' => 'not the password']);

        $response->assertOk()->assertSee('No copy was sent')->assertSee('That password is not right, so no copy was sent.');
        $this->assertSame(0, $this->state()['downloads']);
        $this->assertStringNotContainsString('not the password', $response->getContent(), 'the password is not put back into the page');
    }

    public function test_no_password_and_no_offer_sends_nothing(): void
    {
        $this->useKeyFile();

        $this->post('/settings/backups/key/copy')->assertRedirect(route('backups.show'));
        $this->post('/settings/backups/key/copy', ['password' => ''])->assertRedirect(route('backups.show'));
        $this->post('/settings/backups/key/copy', ['password' => ['an', 'array']])->assertRedirect(route('backups.show'));

        $this->assertSame(0, $this->state()['downloads']);
    }

    public function test_a_wrong_password_is_not_a_way_around_the_offer_and_a_right_one_is_not_needed_with_it(): void
    {
        $this->makeKeyOnThePage();

        // Typing a wrong password while the offer stands is still a wrong password.
        $this->post('/settings/backups/key/copy', ['password' => 'not the password'])->assertRedirect(route('backups.show'));
        $this->assertSame(0, $this->state()['downloads']);

        // The offer is still there afterwards.
        $this->post('/settings/backups/key/copy')->assertOk();
        $this->assertSame(1, $this->state()['downloads']);
    }

    public function test_five_wrong_passwords_lock_further_tries_for_a_while_even_the_right_one(): void
    {
        $this->useKeyFile();
        $this->travelTo(CarbonImmutable::parse('2026-10-22 09:00:00', 'UTC'));

        foreach ([0, 0, 0] as $ignored) {
            $this->post('/settings/backups/key/copy', ['password' => 'wrong'])->assertRedirect(route('backups.show'));
        }

        // The route's own limit is a few a minute; a minute later the next ones can be tried.
        $this->travelTo(CarbonImmutable::parse('2026-10-22 09:02:00', 'UTC'));

        foreach ([0, 0] as $ignored) {
            $this->post('/settings/backups/key/copy', ['password' => 'wrong'])->assertRedirect(route('backups.show'));
        }

        $this->travelTo(CarbonImmutable::parse('2026-10-22 09:04:00', 'UTC'));

        $this->followingRedirects()->post('/settings/backups/key/copy', ['password' => self::PASSWORD])
            ->assertOk()
            ->assertSee('Too many wrong passwords. Wait a few minutes, then try again.');
        $this->assertSame(0, $this->state()['downloads']);

        // After a quarter of an hour it is open again.
        $this->travelTo(CarbonImmutable::parse('2026-10-22 09:20:00', 'UTC'));
        $this->post('/settings/backups/key/copy', ['password' => self::PASSWORD])->assertOk();
    }

    public function test_a_right_password_clears_the_count_of_wrong_ones(): void
    {
        $this->useKeyFile();
        $this->travelTo(CarbonImmutable::parse('2026-10-22 09:00:00', 'UTC'));

        foreach ([0, 0, 0, 0] as $ignored) {
            $this->post('/settings/backups/key/copy', ['password' => 'wrong'])->assertRedirect(route('backups.show'));
        }

        $this->travelTo(CarbonImmutable::parse('2026-10-22 09:02:00', 'UTC'));
        $this->post('/settings/backups/key/copy', ['password' => self::PASSWORD])->assertOk();

        $this->travelTo(CarbonImmutable::parse('2026-10-22 09:04:00', 'UTC'));

        foreach ([0, 0, 0, 0] as $ignored) {
            $this->post('/settings/backups/key/copy', ['password' => 'wrong'])->assertRedirect(route('backups.show'));
        }

        $this->travelTo(CarbonImmutable::parse('2026-10-22 09:06:00', 'UTC'));
        $this->post('/settings/backups/key/copy', ['password' => self::PASSWORD])->assertOk();
    }

    // Limits ---------------------------------------------------------------------------------------------

    public function test_copies_are_limited_to_a_few_a_minute_and_the_page_is_not(): void
    {
        $this->useKeyFile();

        foreach (range(1, 5) as $ignored) {
            $this->post('/settings/backups/key/copy', ['password' => self::PASSWORD])->assertOk();
        }

        $this->post('/settings/backups/key/copy', ['password' => self::PASSWORD])->assertStatus(429);
        $this->get('/settings/backups')->assertOk();
        $this->assertSame(5, $this->state()['downloads']);
    }

    public function test_someone_who_may_not_use_the_page_cannot_use_up_the_owners_limit(): void
    {
        $this->useKeyFile();
        $this->actingAs($this->other);

        foreach (range(1, 5) as $ignored) {
            $this->post('/settings/backups/key/copy', ['password' => self::PASSWORD])->assertForbidden();
        }

        $this->post('/settings/backups/key/copy', ['password' => self::PASSWORD])->assertStatus(429);

        $this->actingAs($this->owner);
        $this->post('/settings/backups/key/copy', ['password' => self::PASSWORD])->assertOk();
    }

    // Who may ----------------------------------------------------------------------------------------------

    /** @return array<string, array{string}> */
    public static function addresses(): array
    {
        return ['the copy' => ['/settings/backups/key/copy'], 'the confirmation' => ['/settings/backups/key/saved']];
    }

    #[DataProvider('addresses')]
    public function test_anyone_but_the_owner_is_told_no_and_nothing_changes(string $address): void
    {
        $this->useKeyFile();
        $before = $this->dataFolderFiles();
        $this->actingAs($this->other);

        $this->post($address, ['password' => self::PASSWORD, 'back' => 'home'])->assertForbidden();

        $this->assertSame($before, $this->dataFolderFiles());
    }

    #[DataProvider('addresses')]
    public function test_a_signed_out_visitor_is_sent_to_sign_in(string $address): void
    {
        $this->useKeyFile();
        auth()->logout();

        $this->post($address, ['password' => self::PASSWORD])->assertRedirect(route('login'));
        $this->assertFileDoesNotExist($this->statePath());
    }

    // Only the key file this app made ---------------------------------------------------------------------------

    public function test_a_passphrase_is_never_given_back_and_the_page_says_so(): void
    {
        $this->usePassphrase();

        $this->post('/settings/backups/key/copy', ['password' => self::PASSWORD])->assertRedirect(route('backups.show'));

        $html = $this->followingRedirects()->post('/settings/backups/key/copy', ['password' => self::PASSWORD])->getContent();

        $this->assertStringContainsString('A copy can be downloaded only of the key file this app made.', $html);
        $this->assertStringContainsString('does not come from a key file that this app made', $html);
        $this->assertStringNotContainsString('Download a copy of the key file', $html);
        $this->assertStringNotContainsString(self::BACKUP_PASSPHRASE, $html);
        $this->assertFileDoesNotExist($this->statePath());
    }

    public function test_a_key_file_that_the_environment_names_is_not_given_back_either(): void
    {
        $elsewhere = $this->scratch().DIRECTORY_SEPARATOR.'elsewhere.key';
        BackupKeyFile::create($elsewhere);
        config(['anvil.backup.key_file' => $elsewhere]);

        $this->post('/settings/backups/key/copy', ['password' => self::PASSWORD])->assertRedirect(route('backups.show'));
        $this->get('/settings/backups')->assertOk()->assertDontSee('Download a copy of the key file')->assertSee('does not come from a key file that this app made');
    }

    public function test_with_no_key_there_is_nothing_to_copy(): void
    {
        $this->post('/settings/backups/key/copy', ['password' => self::PASSWORD])->assertRedirect(route('backups.show'));
        $this->get('/settings/backups')->assertOk()->assertDontSee('Download a copy of the key file');
    }

    public function test_a_damaged_key_file_is_not_sent_as_if_it_were_a_copy(): void
    {
        $this->useKeyFile();
        file_put_contents($this->keyPath(), "anvil-backup-key:1:AAAA\n");

        $html = $this->followingRedirects()->post('/settings/backups/key/copy', ['password' => self::PASSWORD])->getContent();

        $this->assertSame(0, $this->state()['downloads']);
        $this->assertStringNotContainsString('Download a copy of the key file', $html, 'a key that cannot be used is not offered');
        $this->assertStringNotContainsString('does not come from a key file that this app made', $html, 'the page says what is wrong with the key, not something else');
    }

    // Written down, and never the key --------------------------------------------------------------------------

    public function test_each_copy_is_noted_in_the_application_log_without_the_key_or_the_password(): void
    {
        $log = $this->captureLog();

        $this->makeKeyOnThePage();
        $this->post('/settings/backups/key/copy')->assertOk();
        $this->post('/settings/backups/key/copy', ['password' => self::PASSWORD])->assertOk();
        $this->post('/settings/backups/key/copy', ['password' => 'wrong password here'])->assertRedirect();

        $text = $log();

        $this->assertSame(2, substr_count($text, 'A copy of the backup key file was downloaded.'));
        $this->assertStringContainsString('"event":"backup.key.copied"', $text);
        $this->assertStringContainsString('"how":"new key"', $text);
        $this->assertStringContainsString('"how":"password"', $text);
        $this->assertStringContainsString('"user":"1"', $text);
        $this->assertSame(1, substr_count($text, 'A copy of the backup key file was refused: wrong password.'));
        $this->assertStringContainsString('"event":"backup.key.copy_refused"', $text);

        foreach ($this->formsOfTheKey() as $needle => $what) {
            $this->assertStringNotContainsString((string) $needle, $text, "the {$what} is in the log");
        }

        foreach ([self::PASSWORD, 'wrong password here'] as $password) {
            $this->assertStringNotContainsString($password, $text, 'a password is in the log');
        }
    }

    public function test_the_state_file_holds_no_key_and_is_private(): void
    {
        $this->makeKeyOnThePage();
        $this->post('/settings/backups/key/copy')->assertOk();
        $this->post('/settings/backups/key/saved')->assertRedirect();

        $text = (string) file_get_contents($this->statePath());
        $data = json_decode($text, true, 4, JSON_THROW_ON_ERROR);

        $this->assertSame(['made_at', 'saved_at', 'downloads', 'last_download_at'], array_keys($data));
        $this->assertSame(1, $data['downloads']);

        foreach ($this->formsOfTheKey() as $needle => $what) {
            $this->assertStringNotContainsString((string) $needle, $text, "the {$what} is in the state file");
        }

        if (PHP_OS_FAMILY !== 'Windows') {
            $this->assertSame(0600, fileperms($this->statePath()) & 0777);
        }
    }

    public function test_the_key_is_never_on_any_page_however_many_copies_were_made(): void
    {
        $this->makeKeyOnThePage();
        $this->post('/settings/backups/key/copy')->assertOk();
        $this->post('/settings/backups/key/copy', ['password' => self::PASSWORD])->assertOk();
        $this->post('/settings/backups/key/saved')->assertRedirect();

        foreach (['/settings/backups', '/', '/settings/export'] as $address) {
            $html = $this->get($address)->assertOk()->getContent();

            foreach ($this->formsOfTheKey() as $needle => $what) {
                $this->assertStringNotContainsString((string) $needle, $html, "the {$what} is on {$address}");
            }
        }

        $html = $this->get('/settings/backups')->getContent();
        $this->assertStringContainsString('A copy was downloaded 2 times, last on', $html);
    }

    // "I have saved a copy" ----------------------------------------------------------------------------------------

    public function test_saying_a_copy_is_saved_ends_the_reminder_and_the_page_remembers_when(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-10-22 09:00:00', 'UTC'));
        $this->makeKeyOnThePage();

        $this->get('/')->assertOk()->assertSee('Save a copy of your backup key');

        $this->post('/settings/backups/key/saved')->assertRedirect(route('backups.show'));

        $this->get('/settings/backups')
            ->assertSee('Thank you. The reminder to save a copy of the key is gone.')
            ->assertSee('You said on 2026-10-22 09:00 UTC that a copy is saved somewhere else.')
            ->assertDontSee('I have saved a copy');

        $this->get('/')->assertOk()->assertDontSee('Save a copy of your backup key');
        $this->assertSame('2026-10-22T09:00:00Z', $this->state()['saved_at']);
    }

    public function test_the_home_page_button_comes_back_to_the_home_page(): void
    {
        $this->useKeyFile();

        $this->post('/settings/backups/key/saved', ['back' => 'home'])->assertRedirect(route('home'));
        $this->get('/')->assertSee('Thank you. The reminder to save a copy of the key is gone.')->assertDontSee('Save a copy of your backup key');

        // Anything else for "back" goes to the Backups page.
        $this->post('/settings/backups/key/saved', ['back' => 'https://example.test/'])->assertRedirect(route('backups.show'));
    }

    public function test_a_new_key_file_brings_the_reminder_back(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-10-22 09:00:00', 'UTC'));
        $this->makeKeyOnThePage();
        $this->post('/settings/backups/key/saved')->assertRedirect();
        $this->get('/')->assertDontSee('Save a copy of your backup key');

        unlink($this->keyPath());
        $this->travelTo(CarbonImmutable::parse('2026-10-23 09:00:00', 'UTC'));
        $this->artisanRun('anvil:backup:key');

        $this->assertNull($this->state()['saved_at']);
        $this->get('/')->assertSee('Save a copy of your backup key');
    }

    // The reminder ---------------------------------------------------------------------------------------------------

    public function test_the_owner_is_reminded_on_the_home_page_until_a_copy_is_confirmed(): void
    {
        $this->useKeyFile();

        $response = $this->get('/')->assertOk()
            ->assertSee('Save a copy of your backup key')
            ->assertSee('If the computer is lost and the key is lost with it, no one can open your backups')
            ->assertSee('href="'.route('backups.show').'#key-copy"', false)
            ->assertSee('I have saved a copy');

        $html = $response->getContent();
        $this->assertStrictMarkup($html, 'home page with the reminder');
        $this->assertMatchesRegularExpression('~<form method="post" action="'.preg_quote(route('backups.key.saved'), '~').'">\s*<input type="hidden" name="_token"[^>]*>\s*<input type="hidden" name="back" value="home">~', $html);
    }

    public function test_the_reminder_is_for_the_owner_only(): void
    {
        $this->useKeyFile();
        $this->actingAs($this->other);

        $this->get('/')->assertOk()->assertDontSee('Save a copy of your backup key')->assertDontSee('Backups are not set up yet');
    }

    public function test_with_no_key_the_owner_is_told_backups_are_not_set_up(): void
    {
        $response = $this->get('/')->assertOk()
            ->assertSee('Backups are not set up yet')
            ->assertSee('No backup is being made, because there is no backup key.')
            ->assertSee('href="'.route('backups.show').'#key-title"', false);

        $this->assertStrictMarkup($response->getContent(), 'home page with the no-key reminder');
    }

    public function test_with_the_daily_backup_switched_off_there_is_no_no_key_reminder(): void
    {
        config(['anvil.backup.schedule' => false]);

        $this->get('/')->assertOk()->assertDontSee('Backups are not set up yet');

        // A key that exists still wants its copy.
        $this->useKeyFile();
        $this->get('/')->assertSee('Save a copy of your backup key');
    }

    public function test_a_key_from_the_environment_gets_no_reminder(): void
    {
        $this->usePassphrase();

        $this->get('/')->assertOk()->assertDontSee('Save a copy of your backup key')->assertDontSee('Backups are not set up yet');
    }

    public function test_a_damaged_state_file_reads_as_nothing_confirmed_and_does_not_break_a_page(): void
    {
        $this->useKeyFile();

        foreach (['{ damaged', '[]', '"text"', str_repeat('x', 10000), '{"saved_at":"yesterday","downloads":"many","made_at":5}'] as $contents) {
            file_put_contents($this->statePath(), $contents);

            $this->get('/')->assertOk()->assertSee('Save a copy of your backup key');
            $this->get('/settings/backups')->assertOk();
            $this->assertNull($this->state()['saved_at']);
            $this->assertSame(0, $this->state()['downloads']);
        }
    }

    public function test_the_home_page_is_not_changed_for_a_signed_in_person_who_is_not_in_the_database(): void
    {
        $ghost = new User(['name' => 'Ghost', 'email' => 'ghost@example.test']);
        $ghost->id = 1000;
        $this->actingAs($ghost);

        $this->get('/')->assertOk()->assertDontSee('Backups are not set up yet');
    }

    public function test_looking_at_the_page_changes_nothing(): void
    {
        $this->useKeyFile();
        $before = $this->dataFolderFiles();

        $this->get('/')->assertOk();
        $this->get('/settings/backups')->assertOk();

        $this->assertSame($before, $this->dataFolderFiles());
    }
}
