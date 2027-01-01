<?php

namespace Tests\Feature\Auth;

use Anvil\Platform\Lock\AppLock;
use Anvil\Platform\Password\ResetNotice;
use Anvil\Platform\Password\ResetPass;
use Anvil\Platform\Password\SetPassword;
use Anvil\Platform\SettingsStore;
use Anvil\Platform\Transfer\Exporter;
use App\History\Action;
use App\Models\HistoryEntry;
use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Routing\Route;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\RunsOnEngines;
use Tests\Concerns\StartsSignedOut;
use Tests\Concerns\UsesSeveralBrowsers;
use Tests\Support\AssertsStrictMarkup;
use Tests\TestCase;
use ZipArchive;

/**
 * A forgotten password on the desktop app: the menu item runs the command that leaves a
 * one-time pass in a small local page, and opens that page, which sends the pass to the
 * app. The page to choose a password is then for that one browser on this computer, for
 * 15 minutes, and sets a password once. Everything else gets one and the same page, which
 * changes nothing.
 *
 * (A test's requests come from 127.0.0.1 and ask for "localhost", like the app's window.)
 */
class PasswordResetPageTest extends TestCase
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

        config(['anvil.update.install_dir' => '/opt/the-app']);
        Carbon::setTestNow('2028-03-29 14:12:00');

        foreach ([[1, 'Odile Brandt', 'odile@example.test'], [2, 'Sam Second', 'sam2@example.test']] as [$id, $name, $email]) {
            DB::table('users')->insert(['id' => $id, 'name' => $name, 'email' => $email, 'password' => Hash::make(self::OLD), 'remember_token' => 'remember-'.$id]);
        }

        app(SettingsStore::class)->write(['business' => ['name' => 'Test Studio', 'address' => '1 Test Lane'], 'timezone' => 'America/Chicago']);
        $this->sessionsAreKeptIn('database');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /** What the launcher runs. Returns the secret, which only the file holds. */
    private function menuItem(): string
    {
        [$exit, $printed] = $this->artisanRun('anvil:password:reset', ['--launcher' => true]);
        $secret = self::secretInTheFile();

        $this->assertSame(0, $exit);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/D', $secret);
        $this->assertStringNotContainsString($secret, $printed);

        return $secret;
    }

    private static function secretInTheFile(): string
    {
        return preg_match('/name="pass" value="([^"]*)"/', (string) @file_get_contents(ResetPass::path()), $found) === 1 ? $found[1] : '';
    }

    /**
     * What the local page does: a form sent from a file, so the browser sends no cookie with
     * it, and keeps any it gets back. Whether the app took the pass.
     *
     * @param  array<string, string>  $server
     */
    private function sends(string $browser, mixed $secret, array $server = []): bool
    {
        $kept = $this->jars[$browser] ?? [];
        $this->jars[$browser] = [];
        $response = $this->browser($browser, 'POST', $this->at($server).'/open', ['pass' => $secret], $server + ['HTTP_ORIGIN' => 'null', 'HTTP_SEC_FETCH_SITE' => 'cross-site']);
        $this->jars[$browser] = array_merge($kept, $this->jars[$browser]);

        if ($response->getStatusCode() === 303) {
            $this->assertSame('/password/reset', (string) parse_url((string) $response->headers->get('Location'), PHP_URL_PATH).parse_url((string) $response->headers->get('Location'), PHP_URL_QUERY));

            return true;
        }

        $this->assertSame($this->theOnePage(), self::page($response->assertForbidden()->getContent()));
        $this->assertSame([], $response->headers->getCookies(), 'a refusal must not touch the cookies of a browser that was let in');

        return false;
    }

    /** The launcher opens the local page in this browser. */
    private function launches(string $browser): bool
    {
        return $this->sends($browser, self::secretInTheFile()) && $this->opens($browser);
    }

    /** @param  array<string, string>  $server */
    private function at(array $server = []): string
    {
        return 'http://'.($server['HTTP_HOST'] ?? 'localhost').'/password/reset';
    }

    /** @param  array<string, string>  $server */
    private function opens(string $browser, array $server = []): bool
    {
        $response = $this->browser($browser, 'GET', route('password.reset'), server: $server);

        return $response->getStatusCode() === 200 && str_contains((string) $response->getContent(), 'Choose a new password');
    }

    /** @param  array<string, string>  $server */
    private function sets(string $browser, string $password = self::NEW, array $server = []): bool
    {
        $response = $this->browser($browser, 'POST', route('password.reset.store'), ['password' => $password, 'password_confirmation' => $password], $server);

        if ($response->getStatusCode() === 302) {
            $response->assertRedirect(route('login'));

            return true;
        }

        $this->assertSame($this->theOnePage(), self::page($response->getContent()));

        return false;
    }

    /** The page every refusal gets. */
    private function theOnePage(): string
    {
        $response = $this->browser('someone new '.bin2hex(random_bytes(4)), 'GET', route('password.reset'));
        $response->assertForbidden();

        return self::page($response->getContent());
    }

    private static function page(string|false $html): string
    {
        return (string) preg_replace(['/(nonce|content|value)="[^"]*"/', '~http://[a-z0-9.:]+~'], ['$1=""', ''], (string) $html);
    }

    private static function hash(int $id = 1): string
    {
        return (string) DB::table('users')->where('id', $id)->value('password');
    }

    private function nothingHappened(): void
    {
        $this->assertTrue(Hash::check(self::OLD, self::hash()), 'the password changed');
        $this->assertSame('remember-1', DB::table('users')->where('id', 1)->value('remember_token'));
        $this->assertSame(0, HistoryEntry::query()->count());
        $this->assertFileDoesNotExist(ResetNotice::path(1));
    }

    public function test_the_page_says_whose_password_it_is_and_until_when_in_the_businesss_time(): void
    {
        $secret = $this->menuItem();
        $this->assertTrue($this->sends('window', $secret));

        $response = $this->browser('window', 'GET', route('password.reset'));

        $response->assertOk()
            ->assertSee('For Odile Brandt. This page was opened from this computer\'s menu. It works once, for 15 minutes, until 9:27 AM.', false)
            ->assertSee('Every signed-in browser is signed out. Nothing in your books changes.')
            ->assertSee('Set the new password')
            ->assertHeader('Cache-Control', 'no-store, private');
        $this->assertStringNotContainsString($secret, (string) $response->getContent());
        $this->assertStringNotContainsString(hash('sha256', $secret), (string) $response->getContent());
        $this->assertStrictMarkup($response->getContent(), 'choose a new password');
        $this->assertStrictMarkup($this->browser('other', 'GET', route('password.reset'))->getContent(), 'can no longer be used');
    }

    public function test_only_the_digest_is_stored_and_the_file_is_deleted_when_the_pass_is_opened(): void
    {
        $secret = $this->menuItem();
        $row = DB::table('password_reset_tokens')->sole();

        $this->assertSame(['odile@example.test', hash('sha256', $secret)], [$row->email, $row->token]);

        if (PHP_OS_FAMILY !== 'Windows') {
            $this->assertSame('0600', substr(sprintf('%o', fileperms(ResetPass::path())), -4));
        }

        $this->assertTrue($this->launches('window'));
        $this->assertFileDoesNotExist(ResetPass::path());
        $this->assertStringNotContainsString($secret, (string) json_encode(DB::table('sessions')->pluck('payload')->map(base64_decode(...))));
    }

    #[DataProvider('sessionDrivers')]
    public function test_setting_it_ends_every_session_signs_nobody_in_and_goes_to_the_sign_in_page(string $driver): void
    {
        $this->sessionsAreKeptIn($driver);

        foreach (['window', 'there', 'locked'] as $name) {
            $this->signInWith($name, 'odile@example.test', self::OLD)->assertRedirect(route('home'));
        }

        $this->signInWith('sam', 'sam2@example.test', self::OLD)->assertRedirect(route('home'));
        app(SettingsStore::class)->updateLockMinutes(60);
        $this->browser('locked', 'POST', route('lock.now'))->assertRedirect(route('lock.show'));
        $this->menuItem();

        $this->assertTrue($this->launches('window'));
        $this->browser('window', 'POST', route('password.reset.store'), ['password' => self::NEW, 'password_confirmation' => self::NEW])->assertRedirect(route('login'));

        $this->browser('window', 'GET', route('login'))->assertOk()->assertSee('Your password was changed. Sign in with the new one.');
        $this->assertTrue(Hash::check(self::NEW, self::hash()));
        $this->assertNotSame('remember-1', DB::table('users')->where('id', 1)->value('remember_token'));

        foreach (['window', 'there', 'locked'] as $name) {
            $this->browser($name, 'GET', '/')->assertRedirect(route('login'));
        }

        $this->browser('sam', 'GET', '/')->assertOk();
        $this->assertTrue(Hash::check(self::OLD, self::hash(2)));
        $this->assertSame(0, DB::table('password_reset_tokens')->count());

        if ($driver === 'database') {
            $this->assertSame(0, DB::table('sessions')->where('user_id', 1)->count());
        }
    }

    public function test_a_reload_works_in_the_same_browser_and_no_other_browser_gets_in(): void
    {
        $this->menuItem();

        $this->assertTrue($this->launches('window'));
        $this->assertTrue($this->opens('window'));
        $this->assertFalse($this->opens('another'));
        $this->assertFalse($this->sets('another'));
        $this->nothingHappened();

        $this->assertTrue($this->opens('window'), 'the other browser used it up');
        $this->assertTrue($this->sets('window'));
    }

    public function test_the_window_gets_a_new_session_and_an_old_one_cannot_be_planted(): void
    {
        $this->browser('window', 'GET', route('login'));
        $planted = $this->sessionOf('window');
        $this->menuItem();
        $this->assertTrue($this->launches('window'));

        $this->assertNotSame($planted, $this->sessionOf('window'));
        $this->jars['planter'] = [config('session.cookie') => (string) $planted];
        $this->assertFalse($this->opens('planter'));

        // The same where the browser does send its cookie.
        $secret = $this->menuItem();
        $this->browser('planter', 'POST', route('password.reset.open'), ['pass' => $secret])->assertStatus(303);
        $this->assertNotSame($planted, $this->sessionOf('planter'));
        $this->assertTrue($this->opens('planter'));
    }

    public function test_it_sets_a_password_once(): void
    {
        $this->menuItem();
        $this->launches('window');
        $held = $this->jars['window'];
        $this->assertTrue($this->sets('window'));

        // Back in the browser's history, and with the cookies it had.
        $this->assertFalse($this->opens('window'));
        $this->assertFalse($this->sets('window', 'a third password, sent again'));
        $this->jars['again'] = $held;
        $this->assertFalse($this->sets('again', 'a third password, sent again'));

        $this->assertTrue(Hash::check(self::NEW, self::hash()));
        $this->assertSame(1, HistoryEntry::query()->count());
    }

    /** Two posts at once have both been let in by the time the first is done: the row decides, inside the transaction. */
    public function test_of_two_posts_at_once_one_succeeds(): void
    {
        $this->menuItem();
        $this->launches('window');
        $request = request();
        $request->setLaravelSession(app('session')->driver());
        $set = app(SetPassword::class);
        $useUp = static fn (): bool => ResetPass::useUp($request);

        $this->assertTrue($set->reset(1, self::NEW, SetPassword::FROM_THE_MENU, $useUp));
        $this->assertFalse($set->reset(1, 'the second of the two', SetPassword::FROM_THE_MENU, $useUp));

        $this->assertTrue(Hash::check(self::NEW, self::hash()));
        $this->assertSame(1, HistoryEntry::query()->count());
    }

    public function test_15_minutes_to_the_second(): void
    {
        $this->menuItem();
        $this->launches('window');

        Carbon::setTestNow('2028-03-29 14:27:00');
        $this->assertTrue($this->opens('window'));

        Carbon::setTestNow('2028-03-29 14:27:01');
        $this->assertFalse($this->opens('window'));
        $this->assertFalse($this->sets('window'));
        $this->nothingHappened();

        // The same for the form, and for a page opened late.
        Carbon::setTestNow('2028-03-29 15:00:00');
        $this->menuItem();
        Carbon::setTestNow('2028-03-29 15:15:01');
        $late = DB::table('password_reset_tokens')->sole();
        $this->assertFalse($this->launches('late'));
        $this->assertEquals($late, DB::table('password_reset_tokens')->sole());
        $this->assertFileExists(ResetPass::path(), 'the next start of the launcher removes it, not a request');

        Carbon::setTestNow('2028-03-29 16:00:00');
        $this->menuItem();
        Carbon::setTestNow('2028-03-29 16:15:00');
        $this->assertTrue($this->launches('just in time'));
        $this->assertTrue($this->sets('just in time'));
    }

    public function test_a_pass_from_later_than_now_is_not_believed(): void
    {
        $this->menuItem();
        $this->launches('window');

        Carbon::setTestNow('2028-03-29 14:11:54');
        $this->assertFalse($this->opens('window'));
        $this->assertFalse($this->sets('window'));
        $this->nothingHappened();
    }

    /** It runs out between the page and the transaction. */
    public function test_the_age_is_checked_again_inside_the_transaction(): void
    {
        $this->menuItem();
        $this->launches('window');
        $request = request();
        $request->setLaravelSession(app('session')->driver());

        $done = app(SetPassword::class)->reset(1, self::NEW, SetPassword::FROM_THE_MENU, static function () use ($request): bool {
            Carbon::setTestNow('2028-03-29 14:27:01');

            return ResetPass::useUp($request);
        });

        $this->assertFalse($done);
        $this->nothingHappened();
    }

    public function test_a_new_pass_replaces_the_one_before(): void
    {
        $this->menuItem();
        $this->launches('first');
        $this->menuItem();

        $this->assertSame(1, DB::table('password_reset_tokens')->count());
        $this->browser('first', 'POST', route('password.reset.store'), ['password' => self::NEW, 'password_confirmation' => self::NEW])->assertForbidden();
        $this->nothingHappened();
        $this->assertFileExists(ResetPass::path());

        $this->assertTrue($this->launches('second'));
        $this->assertTrue($this->sets('second'));
    }

    /** @return array<string, array{array<string, string>, 1?: string}> */
    public static function requestsFromElsewhere(): array
    {
        return [
            'another computer' => [['REMOTE_ADDR' => '203.0.113.9']],
            'another computer on the home network' => [['REMOTE_ADDR' => '192.168.1.20']],
            'through a proxy on this computer' => [['HTTP_X_FORWARDED_FOR' => '127.0.0.1']],
            'through a proxy that says so another way' => [['HTTP_FORWARDED' => 'for=127.0.0.1']],
            'through a proxy that only names itself' => [['HTTP_VIA' => '1.1 proxy']],
            'through a proxy that names the real address' => [['HTTP_X_REAL_IP' => '203.0.113.9']],
            'by a name that is not this computer' => [['HTTP_HOST' => 'books.example.test']],
            'by a name that only starts like this computer' => [['HTTP_HOST' => 'localhost.example.test']],
        ];
    }

    /** @param  array<string, string>  $server */
    #[DataProvider('requestsFromElsewhere')]
    public function test_from_anywhere_else_it_does_not_open_and_the_pass_is_not_used_up(array $server): void
    {
        $secret = $this->menuItem();
        $address = $this->at($server);
        $new = ['password' => self::NEW, 'password_confirmation' => self::NEW];

        // Even with the right pass.
        $this->assertFalse($this->sends('elsewhere', $secret, $server));
        $this->browser('elsewhere', 'GET', $address, server: $server)->assertForbidden()->assertSee('This page can no longer be used')->assertDontSee('Odile');
        $this->browser('elsewhere', 'POST', $address, $new, $server)->assertForbidden();
        $this->assertFileExists(ResetPass::path());

        // Nor with the cookies of the window that was let in.
        $this->assertTrue($this->launches('window'));
        $this->jars['elsewhere'] = $this->jars['window'];
        $this->browser('elsewhere', 'GET', $address, server: $server)->assertForbidden();
        $this->browser('elsewhere', 'POST', $address, $new, $server)->assertForbidden();

        $this->nothingHappened();
        $this->assertTrue($this->sets('window'));
    }

    /**
     * Another person signed in to the same computer can reach the app, and not the file. The
     * app must not read it for them: whatever they ask first, the owner's window still gets in.
     */
    public function test_another_account_on_this_computer_cannot_take_the_pass_before_the_window(): void
    {
        $this->menuItem();

        foreach ([[], ['HTTP_SEC_FETCH_SITE' => 'none'], ['HTTP_SEC_FETCH_SITE' => 'same-origin']] as $server) {
            $this->assertFalse($this->opens('other account', $server));
            $this->browser('other account', 'HEAD', route('password.reset'), server: $server)->assertForbidden();
            $this->assertFalse($this->sets('other account', server: $server));
            $this->assertFalse($this->sends('other account', null, $server));
        }

        $this->nothingHappened();
        $this->assertFileExists(ResetPass::path());
        $this->assertTrue($this->launches('window'));
        $this->assertTrue($this->sets('window'));
    }

    /** @return array<string, array{mixed}> */
    public static function secretsThatAreNotRight(): array
    {
        return [
            'none' => [null],
            'empty' => [''],
            'another secret' => [str_repeat('ab', 32)],
            'with a line end' => ["SECRET\n"],
            'with a space before it' => [' SECRET '],
            'in capitals' => ['UPPER'],
            'not a secret' => ['../../etc/passwd'],
            'a list' => [['SECRET']],
            'the digest in the table' => ['DIGEST'],
            'very long' => [str_repeat('a', 100000)],
        ];
    }

    #[DataProvider('secretsThatAreNotRight')]
    public function test_a_wrong_secret_does_nothing_at_all(mixed $sent): void
    {
        $secret = $this->menuItem();
        $with = ['SECRET' => $secret, 'DIGEST' => hash('sha256', $secret), 'UPPER' => strtoupper($secret)];
        $sent = is_array($sent) ? [$secret] : (is_string($sent) ? strtr($sent, $with) : $sent);
        $row = DB::table('password_reset_tokens')->sole();
        $sessions = DB::table('sessions')->count();

        // Spaces around what is typed are taken off everywhere in the application, so that one is the right secret.
        if (is_string($sent) && trim($sent) === $secret) {
            $this->assertTrue($this->sends('window', $sent));

            return;
        }

        $this->browser('guess', 'POST', route('password.reset.open'), ['pass' => $sent])->assertForbidden()->assertSee('This page can no longer be used')->assertHeader('Cache-Control', 'no-store, private');

        $this->assertSame($sessions, DB::table('sessions')->count(), 'a session was started');
        $this->assertEquals($row, DB::table('password_reset_tokens')->sole());
        $this->assertSame($secret, self::secretInTheFile());
        $this->nothingHappened();
        $this->assertTrue($this->launches('window'));
    }

    public function test_the_secret_opens_once_and_a_second_one_takes_nothing_from_the_first(): void
    {
        $secret = $this->menuItem();
        $made = DB::table('password_reset_tokens')->sole();
        $this->assertTrue($this->sends('window', $secret));

        // The secret is worth nothing any more, and the 15 minutes still count from when the pass was made.
        $row = DB::table('password_reset_tokens')->sole();
        $this->assertNotSame($made->token, $row->token);
        $this->assertSame($made->created_at, $row->created_at);
        $this->assertFileDoesNotExist(ResetPass::path());

        // Another browser; the same one again (the Back button, a second press); with its cookies too.
        $this->assertFalse($this->sends('another', $secret));
        $this->assertFalse($this->opens('another'));
        $this->assertFalse($this->sends('window', $secret));
        $this->assertTrue($this->opens('window'));
        $this->browser('window', 'POST', route('password.reset.open'), ['pass' => $secret])->assertForbidden();
        $this->assertTrue($this->opens('window'));

        // Someone who reads the table has the digest, and it is not what the address takes.
        $this->assertFalse($this->sends('reader', $row->token));
        $this->assertTrue($this->sets('window'));
        $this->assertFalse($this->sends('window', $secret));
    }

    /** Both have found the row by the time the first changes it: the row decides. */
    public function test_of_two_browsers_at_the_same_moment_one_gets_in(): void
    {
        $secret = $this->menuItem();
        $request = request();
        $both = [];

        DB::listen(static function (QueryExecuted $query) use (&$both, $request, $secret): void {
            if ($both === [] && str_starts_with($query->sql, 'select') && str_contains($query->sql, 'password_reset_tokens')) {
                $both[] = 'the second starts';
                $both[] = ResetPass::spend($request, $secret);
            }
        });

        $first = ResetPass::spend($request, $secret);

        $this->assertNull($first);
        $this->assertCount(2, $both);
        $this->assertSame(1, $both[1]['user'] ?? null);
    }

    public function test_the_address_takes_a_form_only_and_has_no_forgery_token_and_no_session(): void
    {
        $secret = $this->menuItem();
        $this->browser('window', 'GET', '/password/reset/open?pass='.$secret)->assertNotFound();
        $this->browser('window', 'HEAD', '/password/reset/open?pass='.$secret)->assertNotFound();

        // In an address the secret is not taken, whatever the method.
        $this->browser('window', 'POST', '/password/reset/open?pass='.$secret)->assertForbidden();

        $route = app('router')->getRoutes()->getByName('password.reset.open');
        $middleware = app('router')->gatherRouteMiddleware($route);
        $this->assertSame([], array_values(array_intersect([StartSession::class, PreventRequestForgery::class], $middleware)));
        $this->assertContains(PreventRequestForgery::class, app('router')->gatherRouteMiddleware(app('router')->getRoutes()->getByName('password.reset.store')));
    }

    public function test_a_locked_or_ended_session_in_the_window_does_not_stop_it(): void
    {
        $this->signInWith('window', 'odile@example.test', self::OLD);
        app(SettingsStore::class)->updateLockMinutes(60);
        $this->browser('window', 'POST', route('lock.now'))->assertRedirect(route('lock.show'));
        $this->menuItem();
        $this->assertTrue($this->launches('window'));

        // The window is not signed in any more, so the lock was not a way round either.
        $this->browser('window', 'GET', '/')->assertRedirect(route('login'));
        $this->assertTrue($this->opens('window'));
        $this->assertTrue($this->sets('window'));
    }

    public function test_a_flood_from_a_web_page_or_another_program_does_not_shut_the_owner_out(): void
    {
        $this->menuItem();
        $codes = [];

        for ($i = 0; $i < 40; $i++) {
            $codes['a page elsewhere'][] = $this->browser('visitor', 'GET', route('password.reset'), server: ['HTTP_SEC_FETCH_SITE' => $i % 2 ? 'cross-site' : 'same-site'])->getStatusCode();
            $codes['wrong secrets'][] = $this->browser('visitor', 'POST', route('password.reset.open'), ['pass' => str_repeat('cd', 32)])->getStatusCode();
        }

        // Someone who was not let in still opens the page after a web page's flood, and there is a limit for it all the same.
        $this->assertSame(200, $this->launches('window') ? 200 : 0, 'the owner\'s window was shut out');

        for ($i = 0; $i < 40; $i++) {
            $codes['another program'][] = $this->browser('program '.$i, 'GET', route('password.reset'))->getStatusCode();
        }

        foreach ($codes as $who => $got) {
            $this->assertSame([403 => 30, 429 => 10], array_count_values($got), $who);
        }

        $this->assertTrue($this->opens('window'));
        $this->assertTrue($this->opens('window', ['HTTP_SEC_FETCH_SITE' => 'cross-site']));
        $this->assertTrue($this->sets('window'));
    }

    public function test_the_local_page_asks_for_nothing_and_says_the_secret_once(): void
    {
        config(['app.url' => 'http://127.0.0.1:48917', 'anvil.name' => 'Books & "Co"']);
        $secret = $this->menuItem();
        $html = (string) file_get_contents(ResetPass::path());

        $this->assertSame(1, substr_count($html, $secret));
        $this->assertStringContainsString('<form method="post" action="http://127.0.0.1:48917/password/reset/open">', $html);
        $this->assertStringContainsString('<title>Books &amp; &quot;Co&quot;: reset my password</title>', $html);
        $this->assertStringContainsString('<button type="submit">Choose a new password</button>', $html);
        $this->assertStringContainsString('<meta name="color-scheme" content="light dark">', $html);
        $this->assertDoesNotMatchRegularExpression('/<link|<img|@import|url\(|\ssrc=|\shref=/i', $html);
        $this->assertSame(2, preg_match_all('~https?://~', $html), 'only the form\'s own address, and the policy that allows it');
        $this->assertStringNotContainsString('Odile', $html);
        $this->assertStringContainsString("'sha256-".base64_encode(hash('sha256', 'document.forms[0].submit();', true))."'", $html);
        $this->assertStringContainsString('<script>document.forms[0].submit();</script>', $html);
    }

    /** Files that could be lying there are replaced, and a link is not followed. */
    public function test_a_link_is_not_followed(): void
    {
        $elsewhere = $this->dataDirectory().DIRECTORY_SEPARATOR.'elsewhere.txt';
        file_put_contents($elsewhere, 'theirs');

        if (! @symlink($elsewhere, ResetPass::path())) {
            $this->markTestSkipped('This computer does not let the tests make a link.');
        }

        $this->menuItem();
        $this->assertFalse(is_link(ResetPass::path()));
        $this->assertSame('theirs', file_get_contents($elsewhere));
    }

    public function test_an_empty_file_the_launcher_made_first_is_written_into(): void
    {
        file_put_contents(ResetPass::path(), '');
        $this->menuItem();

        $this->assertTrue($this->launches('window'));
    }

    public function test_without_a_file_the_command_makes_no_pass(): void
    {
        mkdir(ResetPass::path());

        [$exit, $printed] = $this->artisanRun('anvil:password:reset', ['--launcher' => true]);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('Nothing was changed.', $printed);
        $this->assertSame(0, DB::table('password_reset_tokens')->count());
        rmdir(ResetPass::path());
    }

    public function test_an_account_that_is_gone_opens_nothing(): void
    {
        $this->menuItem();
        $this->launches('window');
        DB::table('users')->where('id', 1)->delete();

        $this->assertFalse($this->opens('window'));
        $this->assertFalse($this->sets('window'));
    }

    public function test_a_refused_password_is_said_as_on_security_and_the_page_still_works(): void
    {
        $this->menuItem();
        $this->launches('window');

        $this->browser('window', 'POST', route('password.reset.store'), ['password' => 'short-one', 'password_confirmation' => 'other-one'])->assertRedirect(route('password.reset'));
        $html = (string) $this->browser('window', 'GET', route('password.reset'))->assertOk()->assertSee('Your password was not changed')->getContent();

        $this->assertStringContainsString('<a href="#field-password">Use at least 12 characters for the new password.</a>', $html);
        $this->assertStringContainsString('<a href="#field-password-confirmation">The two new passwords do not match. Type them again.</a>', $html);
        $this->assertStringNotContainsString('short-one', $html);
        $this->assertStringNotContainsString('other-one', $html);
        $this->assertStrictMarkup($html, 'choose a new password, refused');
        $this->nothingHappened();
        $this->assertTrue($this->sets('window'));
    }

    public function test_when_the_notice_cannot_be_saved_the_old_password_and_the_pass_stay(): void
    {
        $this->menuItem();
        $this->launches('window');
        mkdir(ResetNotice::path(1));

        $this->browser('window', 'POST', route('password.reset.store'), ['password' => self::NEW, 'password_confirmation' => self::NEW])->assertRedirect(route('password.reset'));
        $this->browser('window', 'GET', route('password.reset'))->assertOk()->assertSee('It could not be saved.');

        rmdir(ResetNotice::path(1));
        $this->nothingHappened();
        $this->assertTrue($this->sets('window'));
    }

    public function test_on_a_server_the_page_does_not_exist_and_the_pass_cannot_be_made(): void
    {
        $secret = $this->menuItem();
        config(['anvil.update.install_dir' => null]);

        $this->browser('window', 'GET', route('password.reset'))->assertNotFound()->assertDontSee('can no longer be used');
        $this->browser('window', 'POST', route('password.reset.open'), ['pass' => $secret])->assertNotFound()->assertDontSee('can no longer be used');
        $this->browser('window', 'POST', route('password.reset.store'), ['password' => self::NEW, 'password_confirmation' => self::NEW])->assertNotFound();
        $this->assertSame($secret, self::secretInTheFile());

        [$exit] = $this->artisanRun('anvil:password:reset', ['--launcher' => true]);
        $this->assertSame(1, $exit);
        $this->assertSame($secret, self::secretInTheFile());
        $this->nothingHappened();
    }

    public function test_the_wrong_tries_of_the_lock_and_of_signing_in_are_forgotten(): void
    {
        $owner = User::query()->findOrFail(1);

        for ($i = 0; $i < 4; $i++) {
            app(AppLock::class)->tryPassword($owner, static fn (): bool => false);
        }

        for ($i = 0; $i < 6; $i++) {
            $this->browser('window', 'POST', route('login.store'), ['email' => 'odile@example.test', 'password' => 'wrong '.$i], ['REMOTE_ADDR' => '203.0.113.9']);
        }

        $this->signInWith('sam', 'odile@example.test', self::OLD)->assertRedirect(route('home'));
        $from = ['REMOTE_ADDR' => '203.0.113.9'];
        $this->browser('window', 'POST', route('login.store'), ['email' => 'odile@example.test', 'password' => self::OLD], $from);
        $this->browser('window', 'GET', '/', server: $from)->assertRedirect(route('login'));

        $this->menuItem();
        $this->launches('window');
        $this->sets('window');

        $this->assertSame(0, app(AppLock::class)->wrongTries($owner));
        $this->browser('window', 'POST', route('login.store'), ['email' => 'Odile@Example.test', 'password' => self::NEW], $from)->assertRedirect(route('home'));
        $this->browser('window', 'GET', '/', server: $from)->assertOk();

        // Five wrong ones are still too many afterwards.
        for ($i = 0; $i < 5; $i++) {
            $this->browser('guess', 'POST', route('login.store'), ['email' => 'odile@example.test', 'password' => 'wrong '.$i], $from);
        }

        $this->browser('guess', 'POST', route('login.store'), ['email' => 'odile@example.test', 'password' => self::NEW], $from);
        $this->browser('guess', 'GET', '/', server: $from)->assertRedirect(route('login'));
    }

    public function test_home_says_it_once_to_that_person_only(): void
    {
        $this->menuItem();
        $this->launches('window');
        Carbon::setTestNow('2028-03-29 14:14:00');
        $this->sets('window');

        $this->signInWith('sam', 'sam2@example.test', self::OLD);
        $this->browser('sam', 'GET', '/')->assertOk()->assertDontSee('Your password was reset.');

        // A restart forgets nothing: the notice is in the data folder.
        app('cache')->flush();
        $this->signInWith('window', 'odile@example.test', self::NEW)->assertRedirect(route('home'));
        $this->browser('window', 'GET', route('about.show'))->assertOk()->assertDontSee('Your password was reset.');
        $this->browser('window', 'HEAD', '/')->assertOk();

        $html = (string) preg_replace('/\s+/', ' ', (string) $this->browser('window', 'GET', '/')->assertOk()->getContent());
        $this->assertStringContainsString('<strong>Your password was reset.</strong> On March 29, 2028 at 9:14 AM, on this computer, from the menu. If that was not you, change it now. <a href="'.route('security.edit').'">Change your password</a>', $html);

        $this->browser('window', 'GET', '/')->assertOk()->assertDontSee('Your password was reset.');
        $this->signInWith('another', 'odile@example.test', self::NEW);
        $this->browser('another', 'GET', '/')->assertOk()->assertDontSee('Your password was reset.');
    }

    public function test_the_notice_outlives_another_change_and_is_void_over_a_restored_backup(): void
    {
        ResetNotice::write(1, self::hash(), SetPassword::ON_THE_SERVER);
        $this->signInWith('window', 'odile@example.test', self::OLD);
        $this->browser('window', 'POST', route('security.password.update'), ['current_password' => self::OLD, 'password' => self::NEW, 'password_confirmation' => self::NEW]);
        $this->browser('window', 'GET', '/')->assertSee('by a command on the server');

        // Another password came with another database: the notice is not about that one.
        ResetNotice::write(1, self::hash(), SetPassword::ON_THE_SERVER);
        DB::table('users')->where('id', 1)->update(['password' => Hash::make('the password in the backup')]);
        $this->signInWith('window', 'odile@example.test', 'the password in the backup');
        $this->browser('window', 'GET', '/')->assertOk()->assertDontSee('Your password was reset.');
        $this->assertFileDoesNotExist(ResetNotice::path(1));
    }

    public function test_an_export_has_neither_the_notice_nor_a_pass(): void
    {
        ResetNotice::write(1, self::hash(), SetPassword::FROM_THE_MENU);
        $secret = $this->menuItem();
        $zip = app(Exporter::class)->export($this->dataDirectory().DIRECTORY_SEPARATOR.'out'.DIRECTORY_SEPARATOR.'all.zip');
        $archive = new ZipArchive;
        $this->assertTrue($archive->open($zip->path));
        $held = '';

        for ($i = 0; $i < $archive->numFiles; $i++) {
            $held .= $archive->getNameIndex($i).$archive->getFromIndex($i);
        }

        $archive->close();
        $this->assertStringContainsString('odile@example.test', $held);

        foreach ([$secret, hash('sha256', $secret), 'password_reset_tokens', 'password-reset', 'reset-notice'] as $absent) {
            $this->assertStringNotContainsString($absent, $held);
        }
    }

    public function test_the_history_has_one_line_by_nobody_and_nothing_secret_is_kept_or_logged(): void
    {
        $logged = [];
        Event::listen(MessageLogged::class, static function (MessageLogged $message) use (&$logged): void {
            $logged[] = $message->message.json_encode($message->context);
        });

        // This browser is still signed in: the reset is by nobody all the same.
        $this->signInWith('window', 'odile@example.test', self::OLD);
        $secret = $this->menuItem();
        $this->launches('window');
        $response = $this->browser('window', 'POST', route('password.reset.store'), ['password' => self::NEW, 'password_confirmation' => self::NEW]);

        $line = HistoryEntry::query()->sole();
        $this->assertSame([Action::PASSWORD_RESET, 'user', 1, null], [$line->action, $line->subject_type, $line->subject_id, $line->user_id]);
        $this->assertSame(['name' => 'Odile Brandt', 'how' => 'menu', 'signed_out' => 'all'], $line->new_values);
        $this->assertNull($line->old_values);
        $this->assertStringContainsString('A forgotten password was reset.', implode("\n", $logged));

        $everything = json_encode([$logged, HistoryEntry::query()->get(), (string) $response->headers, $response->getContent(), DB::table('sessions')->pluck('payload')->map(base64_decode(...)), file_get_contents(ResetNotice::path(1))]);

        foreach ([self::OLD, self::NEW, $secret, hash('sha256', $secret), self::hash()] as $hidden) {
            $this->assertStringNotContainsString($hidden, (string) $everything);
        }
    }

    /**
     * Every address of the application, as somebody who is not signed in and has no pass, on this
     * computer: none makes a pass, and only the page itself is about one. So no web address starts
     * a reset.
     */
    public function test_no_address_starts_a_reset_or_opens_it_without_the_pass(): void
    {
        $asked = 0;

        foreach (app('router')->getRoutes() as $route) {
            /** @var Route $route */
            $address = '/'.ltrim((string) preg_replace('/\{[^}]+\}/', '1', $route->uri()), '/');

            foreach (array_intersect($route->methods(), ['GET', 'POST', 'DELETE', 'PUT', 'PATCH']) as $method) {
                $response = $this->browser('visitor '.(++$asked), $method, $address, ['email' => 'odile@example.test', 'password' => self::NEW, 'password_confirmation' => self::NEW, 'account' => 'odile@example.test', 'launcher' => '1', 'token' => 'x', 'pass' => str_repeat('ab', 32)]);

                $this->assertStringNotContainsString('Set the new password', (string) $response->getContent(), "{$method} {$address}");
            }
        }

        $this->assertGreaterThan(200, $asked);
        $this->assertSame(0, DB::table('password_reset_tokens')->count());
        $this->assertFileDoesNotExist(ResetPass::path());
        $this->nothingHappened();
        $this->assertSame(['password.reset', 'password.reset.store', 'password.reset.open'], collect(app('router')->getRoutes())->filter(static fn (Route $route): bool => str_contains($route->getActionName(), 'PasswordReset') || str_contains($route->uri(), 'reset'))->map(static fn (Route $route): ?string => $route->getName())->values()->all());
    }

    public function test_the_sign_in_page_says_where_the_menu_item_is_and_starts_nothing(): void
    {
        $html = (string) $this->browser('visitor', 'GET', route('login'))->getContent();

        $this->assertStringContainsString('<summary>Forgot your password?</summary>', $html);
        $this->assertStringContainsString('open the Start menu (on Linux, the applications menu) and choose <strong>'.config('anvil.name').': reset my password</strong>', $html);
        $this->assertStringContainsString('Nothing on this page resets anything, and nothing is sent by email.', $html);
        $this->assertStringNotContainsString('artisan', $html);
        $this->assertStringNotContainsString('password/reset', $html);
        $this->assertStrictMarkup($html, 'sign-in page on the desktop');

        config(['anvil.update.install_dir' => '']);
        $html = (string) $this->browser('visitor', 'GET', route('login'))->getContent();
        $this->assertStringContainsString('This '.config('anvil.name').' runs on a server.', $html);
        $this->assertStringContainsString('<code>php artisan anvil:password:reset</code>', $html);
        $this->assertStringNotContainsString('Start menu', $html);
        $this->assertStringNotContainsString('password/reset', $html);
        $this->assertStrictMarkup($html, 'sign-in page on a server');
    }
}
