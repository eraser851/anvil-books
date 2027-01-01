<?php

namespace Tests\Feature\Auth;

use Anvil\Platform\Lock\AppLock;
use Anvil\Platform\Password\PasswordRule;
use Anvil\Platform\Password\ResetPass;
use Anvil\Platform\Password\SetPassword;
use Anvil\Platform\SettingsStore;
use App\History\Action;
use App\Models\HistoryEntry;
use App\Models\User;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Concerns\RunsOnEngines;
use Tests\Concerns\StartsSignedOut;
use Tests\Concerns\UsesSeveralBrowsers;
use Tests\Support\AssertsStrictMarkup;
use Tests\TestCase;

/**
 * Settings > Security, "Your password": whoever is signed in changes their own. The
 * session that did it goes on; every other one of that person ends at its next page,
 * wherever sessions are kept.
 */
class ChangePasswordTest extends TestCase
{
    use AssertsStrictMarkup;
    use RunsOnEngines;
    use StartsSignedOut;
    use UsesSeveralBrowsers;

    private const OLD = 'the old long password';

    private const NEW = 'a brand new password';

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2028-03-29 14:14:00');

        foreach ([[1, 'Olive Owner', 'olive@example.test'], [2, 'Sam Second', 'sam2@example.test']] as [$id, $name, $email]) {
            DB::table('users')->insert(['id' => $id, 'name' => $name, 'email' => $email, 'password' => Hash::make(self::OLD), 'remember_token' => 'remember-'.$id]);
        }

        app(SettingsStore::class)->write(['business' => ['name' => 'Test Studio', 'address' => '1 Test Lane']]);
        $this->sessionsAreKeptIn('database');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /** @param  array<string, mixed>  $with */
    private function change(string $browser, array $with = []): string
    {
        $this->browser($browser, 'POST', route('security.password.update'), [...['current_password' => self::OLD, 'password' => self::NEW, 'password_confirmation' => self::NEW], ...$with])
            ->assertRedirect();

        return (string) $this->browser($browser, 'GET', route('security.edit'))->getContent();
    }

    private static function hash(int $id = 1): string
    {
        return (string) DB::table('users')->where('id', $id)->value('password');
    }

    #[DataProvider('sessionDrivers')]
    public function test_a_change_replaces_the_password_and_ends_every_other_session_of_that_person(string $driver): void
    {
        $this->sessionsAreKeptIn($driver);

        foreach (['here', 'there', 'elsewhere'] as $name) {
            $this->signInWith($name, 'olive@example.test', self::OLD)->assertRedirect(route('home'));
        }

        $this->signInWith('sam', 'sam2@example.test', self::OLD)->assertRedirect(route('home'));
        $before = $this->sessionOf('here');

        $html = $this->change('here');

        $this->assertStringContainsString('Your password was changed.', $html);
        $this->assertStringContainsString('Every other browser signed in as you has been signed out. Each one asks for the new password at its next page.', $html);
        $this->assertTrue(Hash::check(self::NEW, self::hash()));
        $this->assertNotSame('remember-1', DB::table('users')->where('id', 1)->value('remember_token'));
        $this->assertSame(60, strlen((string) DB::table('users')->where('id', 1)->value('remember_token')));

        // This one goes on, under a new name; the old name opens nothing.
        $this->assertNotSame($before, $this->sessionOf('here'));
        $this->browser('here', 'GET', '/')->assertOk();
        $this->jars['thief'] = [config('session.cookie') => (string) $before];
        $this->browser('thief', 'GET', '/')->assertRedirect(route('login'));

        foreach (['there', 'elsewhere'] as $name) {
            $this->browser($name, 'GET', '/')->assertRedirect(route('login'));
            $this->signInWith($name, 'olive@example.test', self::OLD);
            $this->browser($name, 'GET', '/')->assertRedirect(route('login'));
            $this->signInWith($name, 'olive@example.test', self::NEW)->assertRedirect(route('home'));
        }

        // Nobody else's.
        $this->browser('sam', 'GET', '/')->assertOk();
        $this->assertTrue(Hash::check(self::OLD, self::hash(2)));
        $this->assertSame('remember-2', DB::table('users')->where('id', 2)->value('remember_token'));
    }

    public function test_the_other_sessions_rows_are_deleted_where_sessions_are_in_the_database(): void
    {
        $this->signInWith('here', 'olive@example.test', self::OLD);
        $this->signInWith('there', 'olive@example.test', self::OLD);
        $this->signInWith('sam', 'sam2@example.test', self::OLD);
        $this->assertSame(2, DB::table('sessions')->where('user_id', 1)->count());

        $this->change('here');

        $this->assertSame([$this->sessionOf('here')], DB::table('sessions')->where('user_id', 1)->pluck('id')->all());
        $this->assertSame(1, DB::table('sessions')->where('user_id', 2)->count());
    }

    public function test_everything_wrong_is_said_together_and_the_boxes_come_back_empty(): void
    {
        $this->signInWith('here', 'olive@example.test', self::OLD);

        $html = $this->change('here', ['current_password' => 'not the one typed', 'password' => 'short-one', 'password_confirmation' => 'other-one']);
        $xpath = new \DOMXPath($this->loadHtml($html));
        $summary = $xpath->query('//div[contains(@class, "error-summary")]');

        $this->assertSame(1, $summary->length);
        $this->assertSame('Your password was not changed', trim((string) $xpath->query('.//strong', $summary->item(0))->item(0)?->textContent));

        $links = [];

        foreach ($xpath->query('.//a', $summary->item(0)) as $link) {
            $links[$link->getAttribute('href')] = trim($link->textContent);
            $this->assertSame(1, $xpath->query('//*[@id="'.ltrim($link->getAttribute('href'), '#').'"]')->length);
        }

        $this->assertSame([
            '#field-current-password' => 'That is not your current password.',
            '#field-password' => 'Use at least 12 characters for the new password.',
            '#field-password-confirmation' => 'The two new passwords do not match. Type them again.',
        ], $links);
        $this->assertSame('That is not your current password. 1 of 5 tries used in the last 15 minutes. Five wrong ones sign you out.', trim((string) $xpath->query('//*[@id="field-current-password-error"]')->item(0)?->textContent));

        foreach ($xpath->query('//input[@type="password"]') as $box) {
            $this->assertFalse($box->hasAttribute('value'));
        }

        foreach (['not the one typed', 'short-one', 'other-one'] as $typed) {
            $this->assertStringNotContainsString($typed, $html);
            $this->assertStringNotContainsString($typed, (string) json_encode(DB::table('sessions')->pluck('payload')->map(base64_decode(...))->all()));
        }

        $this->assertTrue(Hash::check(self::OLD, self::hash()));
        $this->assertStrictMarkup($html, 'Settings > Security, refused');
    }

    public function test_what_a_password_must_be_is_one_rule(): void
    {
        $this->signInWith('here', 'olive@example.test', self::OLD);

        foreach ([['elevenchars', 'Use at least 12 characters'], ['', 'Use at least 12 characters'], [str_repeat('é', 37), 'That password is too long. Use 72 characters or fewer.'], ["twelve chars\0 and more", 'has a character that cannot be used']] as [$new, $says]) {
            $this->assertStringContainsString($says, $this->change('here', ['password' => $new, 'password_confirmation' => $new]));
            $this->assertTrue(Hash::check(self::OLD, self::hash()));
        }

        $this->assertStringContainsString('Your password was changed.', $this->change('here', ['password' => ' twelve char', 'password_confirmation' => ' twelve char']));
        $this->assertTrue(Hash::check(' twelve char', self::hash()), 'a space at either end is part of it');

        // Setup asks by the same rule.
        $setup = (string) file_get_contents(base_path('packages/platform/src/Http/Requests/Install/OwnerRequest.php'));
        $this->assertStringContainsString('...PasswordRule::rules()', $setup);
        $this->assertStringNotContainsString("'min:", str_replace("'password.min'", '', $setup));
        $this->assertSame(12, PasswordRule::MIN);
    }

    public function test_an_empty_current_password_is_asked_for_and_not_counted(): void
    {
        $this->signInWith('here', 'olive@example.test', self::OLD);

        foreach (['', null, ['a list'], str_repeat('a', 257)] as $nothing) {
            $this->assertStringContainsString('Type your current password.', $this->change('here', ['current_password' => $nothing]));
        }

        $this->assertSame(0, app(AppLock::class)->wrongTries(User::query()->findOrFail(1)));
        $this->assertTrue(Hash::check(self::OLD, self::hash()));
    }

    public function test_the_fifth_wrong_current_password_signs_out_and_counts_with_the_lock_page(): void
    {
        $this->signInWith('here', 'olive@example.test', self::OLD);
        $owner = User::query()->findOrFail(1);

        // Two on the lock page, and then two here: one counter.
        app(AppLock::class)->tryPassword($owner, static fn (): bool => false);
        app(AppLock::class)->tryPassword($owner, static fn (): bool => false);
        $this->assertStringContainsString('3 of 5 tries used in the last 15 minutes', $this->change('here', ['current_password' => 'wrong password one']));
        $this->assertStringContainsString('4 of 5 tries used in the last 15 minutes', $this->change('here', ['current_password' => 'wrong password two']));

        $this->browser('here', 'POST', route('security.password.update'), ['current_password' => 'wrong password three', 'password' => self::NEW, 'password_confirmation' => self::NEW])
            ->assertRedirect(route('login'));
        $this->browser('here', 'GET', route('login'))->assertOk()->assertSee('You were signed out.')->assertSee('Five wrong passwords in 15 minutes sign you out.')->assertDontSee('before the lock');
        $this->browser('here', 'GET', '/')->assertRedirect(route('login'));
        $this->assertTrue(Hash::check(self::OLD, self::hash()));

        // The count stays until the person signs in, for what was sent in the same moment.
        $this->assertSame(5, app(AppLock::class)->wrongTries($owner));
        $this->signInWith('here', 'olive@example.test', self::OLD)->assertRedirect(route('home'));
        $this->assertSame(0, app(AppLock::class)->wrongTries($owner));
        $this->assertStringContainsString('1 of 5 tries used in the last 15 minutes', $this->change('here', ['current_password' => 'wrong password four']));
    }

    public function test_after_five_wrong_ones_no_password_is_looked_at_until_the_person_signs_in(): void
    {
        $this->signInWith('here', 'olive@example.test', self::OLD);
        $this->signInWith('there', 'olive@example.test', self::OLD);

        for ($i = 0; $i < 5; $i++) {
            app(AppLock::class)->tryPassword(User::query()->findOrFail(1), static fn (): bool => false);
        }

        // Another browser of the same person, with the right password: not told that it is right.
        $this->browser('there', 'POST', route('security.password.update'), ['current_password' => self::OLD, 'password' => self::NEW, 'password_confirmation' => self::NEW])->assertRedirect(route('login'));
        $this->assertTrue(Hash::check(self::OLD, self::hash()));

        $this->signInWith('there', 'olive@example.test', self::OLD)->assertRedirect(route('home'));
        $this->assertStringContainsString('Your password was changed.', $this->change('there'));
    }

    public function test_a_right_current_password_with_a_wrong_new_one_never_signs_out_and_forgets_the_wrong_ones(): void
    {
        $this->signInWith('here', 'olive@example.test', self::OLD);
        $this->change('here', ['current_password' => 'wrong password one']);

        for ($i = 0; $i < 6; $i++) {
            $this->assertStringContainsString('Use at least 12 characters', $this->change('here', ['password' => 'short', 'password_confirmation' => 'short']));
        }

        $this->assertSame(0, app(AppLock::class)->wrongTries(User::query()->findOrFail(1)));
    }

    public function test_the_tries_are_counted_for_15_minutes_and_a_change_clears_them(): void
    {
        $this->signInWith('here', 'olive@example.test', self::OLD);
        $this->change('here', ['current_password' => 'wrong password one']);

        Carbon::setTestNow('2028-03-29 14:29:01');
        $this->assertStringContainsString('1 of 5 tries', $this->change('here', ['current_password' => 'wrong password two']));

        $this->assertStringContainsString('Your password was changed.', $this->change('here'));
        $this->assertSame(0, app(AppLock::class)->wrongTries(User::query()->findOrFail(1)));
    }

    public function test_someone_who_is_not_the_owner_changes_their_own_and_cannot_touch_the_lock(): void
    {
        $this->signInWith('sam', 'sam2@example.test', self::OLD);
        $this->browser('sam', 'GET', route('security.edit'))->assertOk()->assertSee('Your password')->assertDontSee('Lock after');

        // Naming somebody else in the form changes nothing about whose it is.
        $this->assertStringContainsString('Your password was changed.', $this->change('sam', ['email' => 'olive@example.test', 'id' => 1, 'user' => 1]));

        $this->assertTrue(Hash::check(self::NEW, self::hash(2)));
        $this->assertTrue(Hash::check(self::OLD, self::hash(1)));
        $this->browser('sam', 'POST', route('security.update'), ['lock' => '5'])->assertForbidden();
        $this->browser('nobody', 'POST', route('security.password.update'), ['current_password' => self::OLD, 'password' => self::NEW, 'password_confirmation' => self::NEW])->assertRedirect(route('login'));
    }

    public function test_the_history_has_one_line_and_nothing_secret_is_kept_or_logged(): void
    {
        $logged = [];
        Event::listen(MessageLogged::class, static function (MessageLogged $message) use (&$logged): void {
            $logged[] = $message->message.json_encode($message->context);
        });
        $this->signInWith('here', 'olive@example.test', self::OLD);
        $this->change('here', ['current_password' => 'wrong password one']);
        $this->assertSame(0, HistoryEntry::query()->count());

        $this->change('here');

        $line = HistoryEntry::query()->sole();
        $this->assertSame([Action::PASSWORD_CHANGED, 'user', 1, 1], [$line->action, $line->subject_type, $line->subject_id, $line->user_id]);
        $this->assertNull($line->old_values);
        $this->assertSame(['name' => 'Olive Owner', 'signed_out' => 'others'], $line->new_values);

        $everything = json_encode([$logged, HistoryEntry::query()->get(), DB::table('sessions')->pluck('payload')->map(base64_decode(...))]);

        foreach ([self::OLD, self::NEW, 'wrong password one', self::hash()] as $secret) {
            $this->assertStringNotContainsString($secret, (string) $everything);
        }
    }

    public function test_when_the_history_cannot_be_written_the_old_password_stays(): void
    {
        $this->signInWith('here', 'olive@example.test', self::OLD);
        $this->signInWith('there', 'olive@example.test', self::OLD);
        HistoryEntry::creating(static fn () => throw new RuntimeException('no room'));

        try {
            $this->browser('here', 'POST', route('security.password.update'), ['current_password' => self::OLD, 'password' => self::NEW, 'password_confirmation' => self::NEW])->assertStatus(500);
        } finally {
            HistoryEntry::flushEventListeners();
        }

        $this->assertTrue(Hash::check(self::OLD, self::hash()));
        $this->browser('there', 'GET', '/')->assertOk();
        $this->browser('here', 'GET', '/')->assertOk();
    }

    public function test_an_unused_reset_pass_is_gone_after_a_change(): void
    {
        config(['anvil.update.install_dir' => '/opt/app']);
        ResetPass::make(User::query()->findOrFail(1));
        $this->signInWith('here', 'olive@example.test', self::OLD);

        $this->change('here');

        $this->assertSame(0, DB::table('password_reset_tokens')->count());
        $this->assertFileDoesNotExist(ResetPass::path());
    }

    /** Two browsers send the form at the same moment: the second finds that what it checked is no longer the password. */
    public function test_a_change_that_lost_the_race_changes_nothing(): void
    {
        $checked = self::hash();
        $user = User::query()->findOrFail(1);
        DB::table('users')->where('id', 1)->update(['password' => $first = Hash::make('the first one to arrive')]);

        $this->assertFalse(app(SetPassword::class)->change($user, $checked, self::NEW, app('session.store')));
        $this->assertSame($first, self::hash());
        $this->assertSame(0, HistoryEntry::query()->count());
    }

    public function test_a_change_sent_while_locked_is_not_carried_out_and_its_passwords_are_not_kept(): void
    {
        $this->signInWith('here', 'olive@example.test', self::OLD);
        app(SettingsStore::class)->updateLockMinutes(5);
        $this->browser('here', 'GET', route('security.edit'))->assertOk();
        Carbon::setTestNow('2028-03-29 14:20:00');

        $this->browser('here', 'POST', route('security.password.update'), ['current_password' => self::OLD, 'password' => self::NEW, 'password_confirmation' => self::NEW])->assertRedirect(route('lock.show'));

        $this->assertTrue(Hash::check(self::OLD, self::hash()));
        $payloads = (string) json_encode(DB::table('sessions')->pluck('payload')->map(base64_decode(...)));
        $this->assertStringNotContainsString(self::OLD, $payloads);
        $this->assertStringNotContainsString(self::NEW, $payloads);
    }
}
