<?php

namespace Tests\Feature\Auth;

use Anvil\Platform\SettingsStore;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\RunsOnEngines;
use Tests\Concerns\StartsSignedOut;
use Tests\Concerns\UsesSeveralBrowsers;
use Tests\TestCase;

/**
 * A session is tied to the password it was signed in with (Anvil\Platform\Password\SessionTie),
 * so it ends when that is not the account's password any more, whatever it is kept in.
 * These tests change the password behind the sessions' backs, without deleting a row.
 */
class EndOldSessionsTest extends TestCase
{
    use RunsOnEngines;
    use StartsSignedOut;
    use UsesSeveralBrowsers;

    private const PASSWORD = 'the old long password';

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2028-03-29 14:14:00');
        User::query()->create(['name' => 'Olive Owner', 'email' => 'olive@example.test', 'password' => self::PASSWORD]);
        app(SettingsStore::class)->write(['business' => ['name' => 'Test Studio', 'address' => '1 Test Lane']]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function start(string $driver): void
    {
        $this->sessionsAreKeptIn($driver);
        $this->signInWith('here', 'olive@example.test', self::PASSWORD)->assertRedirect(route('home'));
        $this->browser('here', 'GET', '/')->assertOk();
    }

    private static function newPassword(): void
    {
        DB::table('users')->update(['password' => Hash::make('a brand new password')]);
    }

    #[DataProvider('sessionDrivers')]
    public function test_a_page_goes_to_the_sign_in_page_and_a_script_gets_401(string $driver): void
    {
        $this->start($driver);
        $this->signInWith('script', 'olive@example.test', self::PASSWORD);
        self::newPassword();

        $this->browser('here', 'GET', '/settings/about')->assertRedirect(route('login'));
        $this->browser('here', 'GET', route('login'))->assertOk()->assertSee('Sign in to');
        $this->browser('script', 'GET', route('lock.status'), server: ['HTTP_ACCEPT' => 'application/json'])->assertUnauthorized();

        // It is over, and not only for that page.
        $this->browser('here', 'GET', '/')->assertRedirect(route('login'));
    }

    #[DataProvider('sessionDrivers')]
    public function test_the_sign_in_page_answers_an_ended_session_at_once(string $driver): void
    {
        $this->start($driver);
        self::newPassword();
        $this->browser('here', 'GET', route('login'))->assertOk();

        // And when the form is sent from a page that was open all along.
        $this->signInWith('second', 'olive@example.test', 'a brand new password')->assertRedirect(route('home'));
        DB::table('users')->update(['password' => Hash::make('yet another password')]);
        $this->signInWith('second', 'olive@example.test', 'yet another password')->assertRedirect(route('home'));
        $this->browser('second', 'GET', '/')->assertOk();
    }

    #[DataProvider('sessionDrivers')]
    public function test_a_form_of_an_ended_session_is_neither_done_nor_held(string $driver): void
    {
        $this->start($driver);
        self::newPassword();

        $this->browser('here', 'POST', route('security.update'), ['lock' => '5'])->assertRedirect(route('login'));

        $this->assertNull(app(SettingsStore::class)->lockMinutes());
        $this->signInWith('here', 'olive@example.test', 'a brand new password');
        $this->browser('here', 'GET', '/')->assertOk()->assertDontSee('The form you sent was not saved');
    }

    /** Typing the new password on the lock page must not carry an old session over. */
    #[DataProvider('sessionDrivers')]
    public function test_a_locked_session_ends_too_and_the_new_password_does_not_unlock_it(string $driver): void
    {
        $this->start($driver);
        app(SettingsStore::class)->updateLockMinutes(5);
        Carbon::setTestNow(Carbon::now()->addMinutes(6));
        $this->browser('here', 'GET', '/')->assertRedirect(route('lock.show'));
        $this->browser('here', 'GET', route('lock.show'))->assertOk();
        self::newPassword();

        $this->browser('here', 'POST', route('lock.unlock'), ['password' => 'a brand new password'])->assertRedirect(route('login'));
        $this->browser('here', 'GET', '/')->assertRedirect(route('login'));
    }

    /**
     * Sessions from before the upgrade. Laravel's guard has put the tie in the session at every
     * sign-in, with the releases that did not look at it too, so they go on. (If a Laravel update
     * ever stops, this fails, and not someone's sign-in.)
     */
    #[DataProvider('sessionDrivers')]
    public function test_a_session_signed_in_by_laravels_own_guard_alone_goes_on(string $driver): void
    {
        $this->start($driver);
        $guard = (string) file_get_contents(base_path('vendor/laravel/framework/src/Illuminate/Auth/SessionGuard.php'));
        $this->assertStringContainsString("'password_hash_'.\$this->name, \$this->hashPasswordForCookie(\$passwordHash)", $guard);

        for ($i = 0; $i < 3; $i++) {
            $this->browser('here', 'GET', '/')->assertOk();
        }
    }

    /** One without the tie says nothing about its password: it ends plainly, at the sign-in page. */
    public function test_a_session_without_the_tie_signs_in_again(): void
    {
        $this->start('file');
        $file = config('session.files').DIRECTORY_SEPARATOR.$this->sessionOf('here');
        $held = json_decode((string) file_get_contents($file), true);
        $this->assertArrayHasKey('password_hash_web', $held);
        unset($held['password_hash_web']);
        file_put_contents($file, json_encode($held));

        $this->browser('here', 'GET', '/')->assertRedirect(route('login'));
        $this->signInWith('here', 'olive@example.test', self::PASSWORD)->assertRedirect(route('home'));
        $this->browser('here', 'GET', '/')->assertOk();
    }

    public function test_the_session_holds_no_hash(): void
    {
        $this->start('file');

        $held = (string) file_get_contents(config('session.files').DIRECTORY_SEPARATOR.$this->sessionOf('here'));

        $this->assertStringNotContainsString((string) DB::table('users')->value('password'), stripslashes($held));
    }
}
