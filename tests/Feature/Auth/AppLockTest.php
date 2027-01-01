<?php

namespace Tests\Feature\Auth;

use Anvil\Platform\Lock\AppLock;
use Anvil\Platform\Lock\PasswordTry;
use Anvil\Platform\SettingsStore;
use Anvil\Platform\Transfer\Exporter;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\AssertsStrictMarkup;
use Tests\TestCase;
use ZipArchive;

/**
 * The app lock: after a number of minutes without use, the next page asks for
 * the person's own password again. It is a fact on the server (the session
 * notes the last request), not a timer in the page, so these tests move the
 * clock and send requests.
 *
 * The owner is the first account; the tests save two.
 */
class AppLockTest extends TestCase
{
    use AssertsStrictMarkup;
    use RunsOnEngines;

    private const PASSWORD = 'A long enough password';

    private User $owner;

    private User $other;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-11-18 10:00:00');

        foreach ([[1, 'Olive Owner', 'olive@example.test'], [2, 'Sam Second', 'sam2@example.test']] as [$id, $name, $email]) {
            DB::table('users')->insert(['id' => $id, 'name' => $name, 'email' => $email, 'password' => Hash::make(self::PASSWORD)]);
        }

        $this->owner = User::query()->findOrFail(1);
        $this->other = User::query()->findOrFail(2);

        app(SettingsStore::class)->write([
            'database' => ['driver' => 'sqlite', 'file' => 'books.sqlite'],
            'business' => ['name' => 'Hidden Harbor Studio', 'address' => '1 Test Lane'],
            'chart_of_accounts' => 'template',
        ]);

        $this->actingAs($this->owner);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function lockAfter(?int $minutes): void
    {
        app(SettingsStore::class)->updateLockMinutes($minutes);
    }

    private function minutesPass(int $minutes, int $seconds = 0): void
    {
        Carbon::setTestNow(Carbon::now()->addMinutes($minutes)->addSeconds($seconds));
    }

    public function test_the_lock_is_off_by_default_and_hours_without_use_change_nothing(): void
    {
        $this->assertNull(app(SettingsStore::class)->lockMinutes());

        $this->get(route('home'))->assertOk();
        $this->minutesPass(300);
        $this->get(route('home'))->assertOk();
        $this->get(route('lock.show'))->assertRedirect(route('home'));
    }

    public function test_a_request_after_the_limit_lands_on_the_lock_page_and_one_before_it_does_not(): void
    {
        $this->lockAfter(15);

        $this->get(route('home'))->assertOk();
        $this->minutesPass(14, 59);
        $this->get(route('about.show'))->assertOk();

        // Every request counts as use, so the 15 minutes start again from here.
        $this->minutesPass(15, 1);
        $this->get(route('about.show', ['part' => 'two']))->assertRedirect(route('lock.show'));

        // Every page is locked now, not only the one asked for.
        $this->get(route('home'))->assertRedirect(route('lock.show'));
        $this->get(route('appearance.edit'))->assertRedirect(route('lock.show'));
    }

    public function test_the_lock_page_shows_the_product_and_locked_and_nothing_of_the_books(): void
    {
        $this->lockAfter(15);
        $this->get(route('home'));
        $this->minutesPass(16);
        $this->get(route('home'));

        $response = $this->get(route('lock.show'));

        $response->assertOk()
            ->assertSee('<title>Locked · '.config('anvil.name').'</title>', false)
            ->assertSee('Locked')
            ->assertSee(config('anvil.name').' locked after 15 minutes without use.')
            ->assertSee('You are still signed in')
            ->assertSee('name="password"', false)
            ->assertSee('autocomplete="current-password"', false)
            ->assertSee('autofocus', false)
            ->assertSee('action="'.route('lock.unlock').'"', false)
            ->assertSee('action="'.route('logout').'"', false)
            ->assertSee('Sign out instead')
            ->assertDontSee('Hidden Harbor Studio')
            ->assertDontSee('Olive Owner')
            ->assertDontSee('olive@example.test')
            ->assertDontSee('/branding/logo');

        $this->assertStrictMarkup($response->getContent(), 'lock page');
    }

    public function test_the_right_password_returns_to_the_page_asked_for_with_a_new_session(): void
    {
        $this->lockAfter(5);
        $this->get(route('home'));
        $this->minutesPass(6);

        $this->get(route('about.show', ['part' => 'two']))->assertRedirect(route('lock.show'));
        $before = session()->getId();

        $this->post(route('lock.unlock'), ['password' => self::PASSWORD])
            ->assertRedirect(route('about.show', ['part' => 'two']));

        $this->assertNotSame($before, session()->getId(), 'unlocking gives the session a new identity');
        $this->assertAuthenticatedAs($this->owner);
        $this->get(route('about.show'))->assertOk();
        $this->get(route('home'))->assertOk();
    }

    public function test_a_page_asked_for_from_another_site_is_never_the_way_back(): void
    {
        $this->lockAfter(5);
        $this->get(route('home'));
        $this->minutesPass(6);
        $this->get(route('home'))->assertRedirect(route('lock.show'));

        $this->post(route('lock.unlock'), ['password' => self::PASSWORD, 'return' => 'https://elsewhere.example/'])
            ->assertRedirect(route('home'));
    }

    public function test_five_wrong_passwords_sign_out_and_say_so(): void
    {
        Log::spy();
        $this->lockAfter(15);
        $this->get(route('home'));
        $this->minutesPass(20);
        $this->get(route('home'))->assertRedirect(route('lock.show'));

        for ($try = 1; $try <= 4; $try++) {
            $this->post(route('lock.unlock'), ['password' => 'wrong '.$try])->assertRedirect(route('lock.show'));

            $page = $this->get(route('lock.show'));
            $page->assertOk()
                ->assertSee('Wrong password.')
                ->assertSee($try.' of 5 tries used in the last 15 minutes.')
                ->assertSee((5 - $try).' more '.(5 - $try === 1 ? 'try' : 'tries').', then '.config('anvil.name').' signs you out.')
                ->assertSee('aria-invalid="true"', false);
            $this->assertAuthenticatedAs($this->owner);
        }

        $this->post(route('lock.unlock'), ['password' => 'wrong 5'])->assertRedirect(route('login'));

        $this->assertGuest();
        $this->get(route('login'))
            ->assertOk()
            ->assertSee('You were signed out.')
            ->assertSee('Five wrong passwords in 15 minutes sign you out.')
            ->assertSee('What you were typing before the lock is not kept.');

        $this->get(route('home'))->assertRedirect(route('login'));

        Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context): bool => ($context['event'] ?? null) === 'lock.signed_out' && $context['user'] === 1 && ! str_contains(json_encode($context), 'olive'));
    }

    /** Each of twelve requests has started before the one before it is done, as when they are sent together. */
    public function test_of_many_passwords_at_the_same_moment_five_are_looked_at(): void
    {
        $lock = app(AppLock::class);
        $looked = 0;
        $answers = [];
        $start = function (int $left) use (&$start, &$looked, &$answers, $lock): void {
            if ($left === 0) {
                return;
            }

            $done = false;
            $answers[] = $lock->tryPassword($this->owner, static function () use (&$looked, &$done, $start, $left): bool {
                $looked++;
                $done = true;
                $start($left - 1);

                return false;
            });

            if (! $done) {
                $start($left - 1);
            }
        };

        $start(12);

        $this->assertSame(5, $looked);
        $this->assertSame(range(1, 12), collect($answers)->map(static fn (PasswordTry $try): int => $try->right ? 0 : $try->count)->sort()->values()->all());
        $this->assertSame(12, $lock->wrongTries($this->owner));
    }

    public function test_on_the_lock_page_the_count_stays_after_the_fifth_until_the_person_signs_in(): void
    {
        $this->lockAfter(5);
        $this->get(route('home'));
        $this->minutesPass(6);
        $this->get(route('home'));

        for ($i = 0; $i < 5; $i++) {
            $this->post(route('lock.unlock'), ['password' => 'wrong']);
        }

        $this->assertGuest();
        $this->assertSame(5, app(AppLock::class)->wrongTries($this->owner));

        // A request of that moment, in the session the person had: the right password is not looked at.
        $this->actingAs($this->owner);
        $this->get(route('home'));
        $this->minutesPass(6);
        $this->get(route('home'));
        $this->post(route('lock.unlock'), ['password' => self::PASSWORD])->assertRedirect(route('login'));
        $this->assertGuest();

        $this->post(route('login.store'), ['email' => $this->owner->email, 'password' => self::PASSWORD])->assertRedirect();
        $this->assertAuthenticatedAs($this->owner);
        $this->assertSame(0, app(AppLock::class)->wrongTries($this->owner));
    }

    public function test_the_count_of_wrong_passwords_is_for_15_minutes_and_a_right_one_clears_it(): void
    {
        $this->lockAfter(15);
        $this->get(route('home'));
        $this->minutesPass(20);
        $this->get(route('home'));

        for ($try = 1; $try <= 4; $try++) {
            $this->post(route('lock.unlock'), ['password' => 'wrong']);
        }

        // Fifteen minutes later the four are forgotten.
        $this->minutesPass(16);
        $this->post(route('lock.unlock'), ['password' => 'wrong']);
        $this->get(route('lock.show'))->assertSee('1 of 5 tries used');

        $this->post(route('lock.unlock'), ['password' => self::PASSWORD])->assertRedirect(route('home'));
        $this->assertSame(0, app(AppLock::class)->wrongTries($this->owner));
    }

    public function test_a_form_sent_while_locked_is_never_carried_out_and_comes_back_to_send_again(): void
    {
        $this->lockAfter(15);
        $this->get(route('general.edit'))->assertOk();
        $this->minutesPass(16);

        $this->post(route('general.update'), ['timezone' => 'America/Chicago', 'password_field' => 'not kept'])
            ->assertRedirect(route('lock.show'));

        // Not saved while locked.
        $this->assertNull(app(SettingsStore::class)->timezone());

        $this->get(route('lock.show'))->assertSee('The form you sent was not saved');

        $this->post(route('lock.unlock'), ['password' => self::PASSWORD])
            ->assertRedirect(route('general.edit'))
            ->assertSessionHasInput('timezone', 'America/Chicago')
            ->assertSessionMissing('_old_input.password_field');

        // And not saved by unlocking either: the person sends it again.
        $this->assertNull(app(SettingsStore::class)->timezone());

        $this->get(route('general.edit'))
            ->assertOk()
            ->assertSee('was not saved because '.config('anvil.name').' was locked');
    }

    public function test_lock_now_locks_at_once_and_is_offered_only_while_the_lock_is_on(): void
    {
        $this->get(route('home'))->assertOk()->assertDontSee('Lock now');
        $this->post(route('lock.now'))->assertRedirect(route('home'));
        $this->get(route('home'))->assertOk();

        $this->lockAfter(60);

        $home = $this->get(route('home'));
        $home->assertOk()->assertSee('Lock now')->assertSee('action="'.route('lock.now').'"', false);

        $this->post(route('lock.now'))->assertRedirect(route('lock.show'));
        $this->get(route('home'))->assertRedirect(route('lock.show'));
        $this->get(route('lock.show'))->assertSee('You locked '.config('anvil.name').'.');

        $this->post(route('lock.unlock'), ['password' => self::PASSWORD])->assertRedirect(route('home'));
    }

    public function test_the_status_the_page_script_asks_for_does_not_count_as_use(): void
    {
        $this->lockAfter(15);
        $this->get(route('home'))
            ->assertSee('data-app-lock', false)
            ->assertSee('data-lock-in="900"', false)
            ->assertSee('data-lock-status="'.route('lock.status').'"', false);

        $this->minutesPass(10);
        $this->getJson(route('lock.status'))->assertOk()->assertExactJson(['locked' => false, 'seconds_left' => 300]);

        $this->minutesPass(6);
        $this->getJson(route('lock.status'))->assertOk()->assertExactJson(['locked' => true, 'seconds_left' => 0]);
        $this->get(route('home'))->assertRedirect(route('lock.show'));
    }

    public function test_no_script_data_while_the_lock_is_off(): void
    {
        $this->get(route('home'))->assertOk()->assertDontSee('data-app-lock', false);
    }

    public function test_a_script_request_while_locked_gets_an_answer_and_not_a_page(): void
    {
        $this->lockAfter(5);
        $this->get(route('home'));
        $this->minutesPass(6);

        $this->getJson(route('appearance.preview'))->assertStatus(423)->assertExactJson(['message' => 'Locked']);
        $this->postJson(route('general.update'), ['timezone' => 'America/Chicago'])->assertStatus(423);
        $this->assertNull(app(SettingsStore::class)->timezone());
    }

    public function test_signing_out_works_while_locked(): void
    {
        $this->lockAfter(5);
        $this->get(route('home'));
        $this->minutesPass(6);
        $this->get(route('home'))->assertRedirect(route('lock.show'));

        $this->post(route('logout'))->assertRedirect(route('login'));
        $this->assertGuest();
        $this->get(route('login'))->assertOk()->assertDontSee('You were signed out.');
    }

    public function test_signed_out_pages_are_never_locked(): void
    {
        $this->lockAfter(5);
        auth()->logout();

        $this->get(route('login'))->assertOk();
        $this->minutesPass(60);
        $this->get(route('login'))->assertOk();
        $this->get('/up')->assertOk();
        $this->get(route('lock.show'))->assertRedirect(route('login'));
        $this->post(route('lock.unlock'), ['password' => 'x'])->assertRedirect(route('login'));
    }

    public function test_a_locked_session_stays_locked_when_the_lock_is_turned_off_meanwhile(): void
    {
        $this->lockAfter(5);
        $this->get(route('home'));
        $this->minutesPass(6);
        $this->get(route('home'))->assertRedirect(route('lock.show'));

        // Someone else, elsewhere, turns it off: this screen still needs the password.
        $this->lockAfter(null);
        $this->get(route('home'))->assertRedirect(route('lock.show'));

        $this->post(route('lock.unlock'), ['password' => self::PASSWORD])->assertRedirect(route('home'));
        $this->minutesPass(60);
        $this->get(route('home'))->assertOk();
    }

    public function test_unlocking_is_for_the_person_signed_in_with_their_own_password(): void
    {
        $this->actingAs($this->other);
        $this->lockAfter(5);
        $this->get(route('home'));
        $this->minutesPass(6);
        $this->get(route('home'))->assertRedirect(route('lock.show'));

        // The owner's password is not this person's... (both have the same one here, so change it).
        DB::table('users')->where('id', 1)->update(['password' => Hash::make('The owner own password')]);

        $this->post(route('lock.unlock'), ['password' => 'The owner own password'])->assertRedirect(route('lock.show'));
        $this->post(route('lock.unlock'), ['password' => self::PASSWORD])->assertRedirect(route('home'));
        $this->assertAuthenticatedAs($this->other);
    }

    public function test_unlock_tries_are_also_limited_per_minute(): void
    {
        $this->lockAfter(5);
        $this->get(route('home'));
        $this->minutesPass(6);
        $this->get(route('home'));

        // A form sent with no password at all is refused without counting as a wrong password.
        $this->post(route('lock.unlock'), [])->assertRedirect(route('lock.show'))->assertSessionHasErrors('password');
        $this->assertSame(0, app(AppLock::class)->wrongTries($this->owner));

        for ($i = 0; $i < 9; $i++) {
            $this->post(route('lock.unlock'), []);
        }

        $this->post(route('lock.unlock'), [])->assertStatus(429);
    }

    public function test_the_settings_page_sets_the_lock_for_the_owner_only(): void
    {
        $page = $this->get(route('security.edit'));

        $page->assertOk()
            ->assertSee('Lock '.config('anvil.name').' when it isn\'t used', false)
            ->assertSee('Lock after')
            ->assertSee('value="off" checked', false)
            ->assertSee('5 minutes')
            ->assertSee('15 minutes')
            ->assertSee('60 minutes')
            ->assertSee('Five wrong passwords in 15 minutes sign you out.')
            ->assertSee('Without it, the page already on screen stays visible until you click');
        $this->assertStrictMarkup($page->getContent(), 'Settings > Security');

        $this->post(route('security.update'), ['lock' => '15'])->assertRedirect(route('security.edit'));
        $this->assertSame(15, app(SettingsStore::class)->lockMinutes());
        $this->get(route('security.edit'))->assertSee('value="15" checked', false)->assertSee('Saved: lock after 15 minutes without use.');

        foreach (['30', '0', '', 'never', '15.5'] as $wrong) {
            $this->post(route('security.update'), ['lock' => $wrong])->assertSessionHasErrors('lock');
            $this->assertSame(15, app(SettingsStore::class)->lockMinutes());
        }

        $this->post(route('security.update'), ['lock' => 'off'])->assertRedirect(route('security.edit'));
        $this->assertNull(app(SettingsStore::class)->lockMinutes());

        $this->actingAs($this->other);
        // The page is for everyone, for their own password; the lock on it is the owner's.
        $this->get(route('security.edit'))->assertOk()->assertSee('Your password')->assertDontSee('Lock after')->assertDontSee('name="lock"', false);
        $this->post(route('security.update'), ['lock' => '5'])->assertForbidden();
        $this->assertNull(app(SettingsStore::class)->lockMinutes());
    }

    public function test_the_lock_setting_keeps_the_rest_of_the_settings_file(): void
    {
        $before = app(SettingsStore::class)->read();

        $this->lockAfter(60);
        $after = app(SettingsStore::class)->read();

        $this->assertSame(60, $after['lock_minutes']);
        unset($after['lock_minutes']);
        $this->assertSame($before, $after);

        $this->lockAfter(null);
        $this->assertSame($before, app(SettingsStore::class)->read());
    }

    public function test_an_export_carries_the_lock_setting_and_never_a_value_that_is_not_a_choice(): void
    {
        $this->lockAfter(15);

        $this->assertContains('lock_minutes', app(SettingsStore::class)->carriedFields());

        $zip = app(Exporter::class)->export($this->dataDirectory().DIRECTORY_SEPARATOR.'exports'.DIRECTORY_SEPARATOR.'with-lock.zip');
        $archive = new ZipArchive;
        $this->assertTrue($archive->open($zip->path));
        $settings = json_decode((string) $archive->getFromName('data/settings.json'), true);
        $archive->close();

        $this->assertSame(15, $settings['lock_minutes']);

        $this->expectException(InvalidArgumentException::class);
        app(SettingsStore::class)->check(['lock_minutes' => 30]);
    }
}
