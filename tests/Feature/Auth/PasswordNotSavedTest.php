<?php

namespace Tests\Feature\Auth;

use Anvil\Platform\Console\Terminal;
use Anvil\Platform\Password\PasswordWasReset;
use Anvil\Platform\Password\ResetNotice;
use Anvil\Platform\Password\ResetPass;
use App\History\Action;
use App\Models\HistoryEntry;
use Illuminate\Database\Events\TransactionCommitting;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\RunsOnEngines;
use Tests\Concerns\StartsSignedOut;
use Tests\Concerns\UsesSeveralBrowsers;
use Tests\TestCase;

/**
 * The database refuses to save a new password, or a pass: a full disk, a lost server. The
 * person is told in plain words, and nothing of what the statement carried (the new
 * password's hash, the remember token, a pass's digest) is in the log, on the page or in
 * the terminal. Laravel's own message for a failed statement has all of it.
 */
class PasswordNotSavedTest extends TestCase
{
    use RunsOnEngines;
    use StartsSignedOut;
    use UsesSeveralBrowsers;

    private const OLD = 'the old long password';

    private const NEW = 'a brand new password';

    private const FIRST = 'New password, at least 12 characters (what you type is not shown)';

    protected function setUp(): void
    {
        parent::setUp();

        config(['anvil.update.install_dir' => '/opt/the-app', 'logging.default' => 'single', 'logging.channels.single.path' => $this->log()]);
        app('log')->forgetChannel('single');
        Carbon::setTestNow('2028-03-29 14:12:00');
        DB::table('users')->insert(['id' => 1, 'name' => 'Odile Brandt', 'email' => 'odile@example.test', 'password' => Hash::make(self::OLD), 'remember_token' => 'remember-1']);
        $this->sessionsAreKeptIn('database');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function log(): string
    {
        return $this->dataDirectory().DIRECTORY_SEPARATOR.'test.log';
    }

    /** @return array<string, array{string}> */
    public static function failures(): array
    {
        return [
            'the password' => ['before update on users'],
            'the line in the history' => ['before insert on activity_history'],
            'the commit' => ['commit'],
        ];
    }

    private function fails(string $when): void
    {
        $this->requireEngine('sqlite');

        if ($when !== 'commit') {
            DB::statement("create trigger refuses {$when} begin select raise(abort, 'disk I/O error'); end");

            return;
        }

        Event::listen(TransactionCommitting::class, static function (): void {
            if (DB::table('activity_history')->where('action', 'like', 'password.%')->exists()) {
                throw new PDOException('disk I/O error near '.DB::table('users')->value('password'));
            }
        });
    }

    /** @param  list<string>  $more */
    private function nothingWasSaidOf(string $shown, string $event, array $more = []): void
    {
        $logged = (string) @file_get_contents($this->log());

        $this->assertStringContainsString($event, $logged);

        foreach (['$2y$', '\u00242y', self::NEW, self::OLD, 'remember-1', 'update "users"', 'SQL', 'insert into', ...$more] as $hidden) {
            $this->assertStringNotContainsString($hidden, $logged, 'in the log');
            $this->assertStringNotContainsString($hidden, $shown, 'shown');
        }

        $this->assertDoesNotMatchRegularExpression('/[0-9a-f]{64}/', $logged);
        $this->assertTrue(Hash::check(self::OLD, (string) DB::table('users')->value('password')));
        $this->assertSame('remember-1', DB::table('users')->value('remember_token'));
        $this->assertSame(0, HistoryEntry::query()->whereIn('action', [Action::PASSWORD_RESET, Action::PASSWORD_CHANGED])->count());
    }

    #[DataProvider('failures')]
    public function test_a_reset_from_the_page(string $when): void
    {
        $this->artisanRun('anvil:password:reset', ['--launcher' => true]);
        preg_match('/name="pass" value="([^"]+)"/', (string) file_get_contents(ResetPass::path()), $secret);
        $this->browser('window', 'POST', route('password.reset.open'), ['pass' => $secret[1]])->assertStatus(303);
        $this->fails($when);

        $this->browser('window', 'POST', route('password.reset.store'), ['password' => self::NEW, 'password_confirmation' => self::NEW])->assertRedirect(route('password.reset'));
        $html = (string) $this->browser('window', 'GET', route('password.reset'))->assertOk()->assertSee('It could not be saved.')->getContent();

        $this->nothingWasSaidOf($html, 'password.reset_not_saved', [$secret[1]]);
        $this->assertStringContainsString('"user":1', (string) file_get_contents($this->log()));
    }

    #[DataProvider('failures')]
    public function test_a_change_in_settings(string $when): void
    {
        $this->signInWith('window', 'odile@example.test', self::OLD)->assertRedirect(route('home'));
        DB::table('users')->update(['remember_token' => 'remember-1']);
        $this->fails($when);

        $this->browser('window', 'POST', route('security.password.update'), ['current_password' => self::OLD, 'password' => self::NEW, 'password_confirmation' => self::NEW])->assertRedirect(route('security.edit'));
        $html = (string) $this->browser('window', 'GET', route('security.edit'))->assertOk()->assertSee('It could not be saved.')->getContent();

        $this->nothingWasSaidOf($html, 'password.change_not_saved');
    }

    #[DataProvider('failures')]
    public function test_a_reset_in_the_terminal(string $when): void
    {
        $this->app->bind(Terminal::class, static fn (): Terminal => new class extends Terminal
        {
            public function isThere(): bool
            {
                return true;
            }
        });
        $this->fails($when);

        $this->artisan('anvil:password:reset')
            ->expectsQuestion(self::FIRST, self::NEW)
            ->expectsQuestion('The new password again', self::NEW)
            ->expectsOutputToContain('It could not be saved.')
            ->doesntExpectOutputToContain('$2y$')
            ->doesntExpectOutputToContain('SQL')
            ->assertFailed();

        $this->nothingWasSaidOf('', 'password.reset_not_saved');
    }

    /** @return array<string, array{bool}> */
    public static function lostAnswers(): array
    {
        return ['and it was saved' => [true], 'and it was not' => [false]];
    }

    /** The server's answer to "commit" never came: it may have saved it, or not. */
    private function theConnectionIsLostInTheCommit(bool $saved): void
    {
        $this->requireEngine('sqlite');
        // Laravel connects again after a lost connection, so the database has to be a file to be there again.
        $file = $this->dataDirectory().DIRECTORY_SEPARATOR.'lost.sqlite';
        DB::statement("vacuum into '".$file."'");
        config(['database.connections.'.DB::getDefaultConnection().'.database' => $file]);
        DB::purge();
        Event::listen(TransactionCommitting::class, static function () use ($saved): void {
            if (DB::table('activity_history')->where('action', 'like', 'password.%')->exists() && DB::getPdo()->inTransaction()) {
                $hash = DB::table('users')->value('password');
                $saved && DB::getPdo()->commit();

                throw new PDOException('SQLSTATE[HY000]: General error: 2006 MySQL server has gone away near '.$hash);
            }
        });
    }

    private function onlyTheSignInPageSaysIt(bool $saved): void
    {
        $this->browser('window', 'GET', route('login'))->assertOk()
            ->assertSee('The connection to the database was lost while your new password was being saved.')
            ->assertSee('It may not have been saved. Try the new password first.')
            ->assertDontSee('Nothing was changed')
            ->assertDontSee('Your password was changed');
        $this->browser('window', 'GET', route('login'))->assertDontSee('It may not have been saved.');
        $this->assertSame($saved, Hash::check(self::NEW, (string) DB::table('users')->value('password')));
        $this->signInWith('window', 'odile@example.test', $saved ? self::NEW : self::OLD)->assertRedirect(route('home'));
        $this->browser('window', 'GET', route('security.edit'))->assertOk();

        $logged = (string) file_get_contents($this->log());
        $this->assertStringContainsString('"may_be_saved":true', $logged);
        $this->assertStringNotContainsString('$2y$', $logged);
    }

    #[DataProvider('lostAnswers')]
    public function test_a_connection_lost_in_the_commit_of_a_reset(bool $saved): void
    {
        $this->artisanRun('anvil:password:reset', ['--launcher' => true]);
        preg_match('/name="pass" value="([^"]+)"/', (string) file_get_contents(ResetPass::path()), $secret);
        $this->browser('window', 'POST', route('password.reset.open'), ['pass' => $secret[1]])->assertStatus(303);
        $this->theConnectionIsLostInTheCommit($saved);

        $this->browser('window', 'POST', route('password.reset.store'), ['password' => self::NEW, 'password_confirmation' => self::NEW])->assertRedirect(route('login'));

        $this->onlyTheSignInPageSaysIt($saved);
    }

    #[DataProvider('lostAnswers')]
    public function test_a_connection_lost_in_the_commit_of_a_change(bool $saved): void
    {
        $this->signInWith('window', 'odile@example.test', self::OLD)->assertRedirect(route('home'));
        $this->theConnectionIsLostInTheCommit($saved);

        $this->browser('window', 'POST', route('security.password.update'), ['current_password' => self::OLD, 'password' => self::NEW, 'password_confirmation' => self::NEW])->assertRedirect(route('login'));

        $this->onlyTheSignInPageSaysIt($saved);
    }

    #[DataProvider('lostAnswers')]
    public function test_a_connection_lost_in_the_commit_of_a_reset_in_the_terminal(bool $saved): void
    {
        $this->app->bind(Terminal::class, static fn (): Terminal => new class extends Terminal
        {
            public function isThere(): bool
            {
                return true;
            }
        });
        $this->theConnectionIsLostInTheCommit($saved);

        $this->artisan('anvil:password:reset')
            ->expectsQuestion(self::FIRST, self::NEW)
            ->expectsQuestion('The new password again', self::NEW)
            ->expectsOutputToContain('It may not have been saved. Try the new password first.')
            ->doesntExpectOutputToContain('Nothing was changed')
            ->assertFailed();

        $this->assertSame($saved, Hash::check(self::NEW, (string) DB::table('users')->value('password')));
    }

    /** Before the commit there is nothing to wonder about: the server drops what was not committed. */
    public function test_a_connection_lost_before_the_commit_saved_nothing(): void
    {
        $this->signInWith('window', 'odile@example.test', self::OLD)->assertRedirect(route('home'));
        Event::listen('eloquent.saving: '.config('auth.providers.users.model'), static fn () => throw new PDOException('SQLSTATE[HY000]: General error: 2006 MySQL server has gone away'));

        $this->browser('window', 'POST', route('security.password.update'), ['current_password' => self::OLD, 'password' => self::NEW, 'password_confirmation' => self::NEW])->assertRedirect(route('security.edit'));
        $this->browser('window', 'GET', route('security.edit'))->assertOk()->assertSee('It could not be saved.')->assertDontSee('It may not have been saved.');
        $this->assertTrue(Hash::check(self::OLD, (string) DB::table('users')->value('password')));
    }

    /** @return array<string, array{string}> */
    public static function addressesWithoutAPort(): array
    {
        return ['no port' => ['http://127.0.0.1'], 'port 0' => ['http://127.0.0.1:0'], 'too high' => ['http://127.0.0.1:70000'], 'no address' => ['']];
    }

    /** Without the app's port the pass would go to whatever answers on port 80. */
    #[DataProvider('addressesWithoutAPort')]
    public function test_without_the_apps_port_no_pass_is_made(string $address): void
    {
        config(['app.url' => $address]);
        file_put_contents(ResetPass::path(), '');

        [$exit, $printed] = $this->artisanRun('anvil:password:reset', ['--launcher' => true]);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('(APP_URL) has no port', (string) preg_replace('/\s+/', ' ', $printed));
        $this->assertStringContainsString('Nothing was changed.', $printed);
        $this->assertFileDoesNotExist(ResetPass::path());
        $this->assertSame(0, DB::table('password_reset_tokens')->count());
    }

    public function test_a_pass_that_could_not_be_saved_leaves_no_file(): void
    {
        $this->fails('before insert on password_reset_tokens');
        file_put_contents(ResetPass::path(), '');

        [$exit, $printed] = $this->artisanRun('anvil:password:reset', ['--launcher' => true]);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('Nothing was changed.', $printed);
        $this->assertFileDoesNotExist(ResetPass::path());
        $this->nothingWasSaidOf($printed, 'password.pass_not_saved');
    }

    public function test_a_pass_that_cannot_be_opened_says_nothing_of_it_either(): void
    {
        $this->artisanRun('anvil:password:reset', ['--launcher' => true]);
        preg_match('/name="pass" value="([^"]+)"/', (string) file_get_contents(ResetPass::path()), $secret);
        $this->fails('before update on password_reset_tokens');

        $html = (string) $this->browser('window', 'POST', route('password.reset.open'), ['pass' => $secret[1]])->assertForbidden()->assertSee('This page can no longer be used')->getContent();

        $this->nothingWasSaidOf($html, 'password.pass_not_saved', [$secret[1], hash('sha256', $secret[1])]);
    }

    /** Two at once were in each other's way: the whole save is tried again, as before. */
    public function test_a_deadlock_is_still_tried_again(): void
    {
        $this->artisanRun('anvil:password:reset', ['--launcher' => true]);
        preg_match('/name="pass" value="([^"]+)"/', (string) file_get_contents(ResetPass::path()), $secret);
        $this->browser('window', 'POST', route('password.reset.open'), ['pass' => $secret[1]]);
        $times = 0;
        Event::listen(PasswordWasReset::class, static function () use (&$times): void {
            if (++$times < 3) {
                throw new QueryException('sqlite', 'update "users"', [], new PDOException('Deadlock found when trying to get lock; try restarting transaction'));
            }
        });

        $this->browser('window', 'POST', route('password.reset.store'), ['password' => self::NEW, 'password_confirmation' => self::NEW])->assertRedirect(route('login'));

        $this->assertSame(3, $times);
        $this->assertTrue(Hash::check(self::NEW, (string) DB::table('users')->value('password')));
        $this->assertSame(1, HistoryEntry::query()->count());
        $this->assertFileExists(ResetNotice::path(1));
    }

    /** What goes wrong elsewhere in the same moment is not hidden. */
    public function test_another_kind_of_failure_is_not_taken_for_the_databases(): void
    {
        $this->signInWith('window', 'odile@example.test', self::OLD);
        Event::listen('eloquent.saving: '.config('auth.providers.users.model'), static fn () => throw new \LogicException('something else'));

        $this->browser('window', 'POST', route('security.password.update'), ['current_password' => self::OLD, 'password' => self::NEW, 'password_confirmation' => self::NEW])->assertStatus(500);

        $logged = (string) file_get_contents($this->log());
        $this->assertStringContainsString('something else', $logged);
        $this->assertStringNotContainsString('$2y$', $logged);
    }
}
