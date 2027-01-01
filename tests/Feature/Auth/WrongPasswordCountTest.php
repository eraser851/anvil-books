<?php

namespace Tests\Feature\Auth;

use Anvil\Platform\Lock\AppLock;
use Anvil\Platform\SettingsStore;
use App\Models\User;
use Closure;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\NullStore;
use Illuminate\Cache\RateLimiter as Limiter;
use Illuminate\Cache\Repository;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\RunsOnEngines;
use Tests\Concerns\StartsSignedOut;
use Tests\Concerns\UsesSeveralBrowsers;
use Tests\TestCase;

/**
 * A wrong password is wrong whatever the count of wrong ones says: below zero, forgotten in
 * the same moment, or not kept at all. Tried on both pages that share the count, the lock
 * page and Settings > Security, and with the right password beside it.
 */
class WrongPasswordCountTest extends TestCase
{
    use RunsOnEngines;
    use StartsSignedOut;
    use UsesSeveralBrowsers;

    private const RIGHT = 'the old long password';

    private const WRONG = 'not the password at all';

    private const NEW = 'a brand new password';

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2028-03-29 14:14:00');
        DB::table('users')->insert(['id' => 1, 'name' => 'Olive Owner', 'email' => 'olive@example.test', 'password' => Hash::make(self::RIGHT), 'remember_token' => 'remember-1']);
        app(SettingsStore::class)->updateLockMinutes(5);
        $this->sessionsAreKeptIn('database');
        $this->signInWith('here', 'olive@example.test', self::RIGHT)->assertRedirect(route('home'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /** @return array<string, array{string, string}> */
    public static function states(): array
    {
        $cases = [];

        foreach (['below zero', 'forgotten while a right one was looked at', 'switched off', 'not answering'] as $state) {
            foreach (['the lock page', 'Settings'] as $page) {
                $cases[$state.', '.$page] = [$state, $page];
            }
        }

        return $cases;
    }

    #[DataProvider('states')]
    public function test_a_wrong_password_is_refused(string $state, string $page): void
    {
        $this->theCountIs($state, $page);

        $this->type($page, self::WRONG);

        $this->assertTrue(Hash::check(self::RIGHT, $this->hash()), 'a wrong password changed the password');
        $next = $this->browser('here', 'GET', '/');

        match (true) {
            in_array($state, ['switched off', 'not answering'], true) => $next->assertRedirect(route('login')),
            $page === 'Settings' => $next->assertOk(),
            default => $next->assertRedirect(route('lock.show')),
        };
    }

    #[DataProvider('states')]
    public function test_the_right_password_is_taken(string $state, string $page): void
    {
        $this->theCountIs($state, $page);

        $this->type($page, self::RIGHT);

        $this->assertSame($page === 'Settings', Hash::check(self::NEW, $this->hash()));
        $this->browser('here', 'GET', route('security.edit'))->assertOk();
        $this->assertSame(0, app(AppLock::class)->wrongTries($this->owner()));
    }

    public function test_the_count_is_right_again_after_it_was_below_zero(): void
    {
        $this->theCountIs('below zero', 'Settings');
        $this->assertSame(0, app(AppLock::class)->wrongTries($this->owner()));

        foreach ([1, 2, 3, 4] as $tries) {
            $this->type('Settings', self::WRONG);
            $this->browser('here', 'GET', route('security.edit'))->assertSee($tries.' of 5 tries used');
        }

        $this->type('Settings', self::WRONG);
        $this->browser('here', 'GET', '/')->assertRedirect(route('login'));
    }

    public function test_no_sequence_of_right_ones_and_forgetting_leaves_the_count_below_zero(): void
    {
        $lock = app(AppLock::class);
        $owner = $this->owner();

        foreach ([0, 1, 4] as $before) {
            for ($i = 0; $i < $before; $i++) {
                $lock->tryPassword($owner, static fn (): bool => false);
            }

            // Two right ones at the same moment, and a sign-in between them.
            $try = $lock->tryPassword($owner, static function () use ($lock, $owner): bool {
                $lock->forgetWrongTries($owner);

                return $lock->tryPassword($owner, static fn (): bool => true)->right;
            });

            $this->assertTrue($try->right);
            $this->assertSame(0, $try->count);
            $this->assertSame(0, (int) RateLimiter::attempts('app-lock|1'));
        }
    }

    public function test_where_nothing_is_counted_one_wrong_one_is_the_last_and_the_log_says_why(): void
    {
        $logged = [];
        Event::listen(MessageLogged::class, static function (MessageLogged $message) use (&$logged): void {
            $logged[] = $message->context['event'] ?? null;
        });
        $this->countIn(new NullStore);

        $wrong = app(AppLock::class)->tryPassword($this->owner(), static fn (): bool => false);
        $this->assertFalse($wrong->right);
        $this->assertTrue($wrong->signsOut());
        $this->assertSame(['lock.not_counted'], $logged);

        $this->browser('new', 'POST', route('login.store'), ['email' => 'olive@example.test', 'password' => self::WRONG]);
        $this->browser('new', 'GET', '/')->assertRedirect(route('login'));
        $this->assertContains('sign_in.not_counted', $logged);
        $this->signInWith('new', 'olive@example.test', self::RIGHT)->assertRedirect(route('home'));
        $this->browser('new', 'GET', '/')->assertOk();
    }

    private function theCountIs(string $state, string $page): void
    {
        if ($page === 'the lock page') {
            $this->browser('here', 'POST', route('lock.now'))->assertRedirect(route('lock.show'));
        }

        match ($state) {
            'below zero' => RateLimiter::decrement('app-lock|1', 900),
            // What a request in another tab does: the right current password, and a new one that is
            // refused. While the first is looked at, the same person signs in somewhere else.
            'forgotten while a right one was looked at' => app(AppLock::class)->tryPassword($this->owner(), function (): bool {
                $this->signInWith('elsewhere', 'olive@example.test', self::RIGHT)->assertRedirect(route('home'));

                return true;
            }),
            'switched off' => $this->countIn(new NullStore),
            'not answering' => $this->countIn(new class extends ArrayStore
            {
                public function increment($key, $value = 1): ?int
                {
                    return null;
                }
            }),
        };

        if ($state === 'below zero') {
            $this->assertSame(-1, RateLimiter::attempts('app-lock|1'));
        }
    }

    /** The limiter keeps its named limits, and counts in this store from now on. */
    private function countIn(NullStore|ArrayStore $store): void
    {
        Closure::bind(function () use ($store): void {
            $this->cache = new Repository($store);
        }, app(Limiter::class), Limiter::class)();
    }

    private function type(string $page, string $password): void
    {
        $page === 'Settings'
            ? $this->browser('here', 'POST', route('security.password.update'), ['current_password' => $password, 'password' => self::NEW, 'password_confirmation' => self::NEW])
            : $this->browser('here', 'POST', route('lock.unlock'), ['password' => $password]);
    }

    private function owner(): User
    {
        return User::query()->findOrFail(1);
    }

    private function hash(): string
    {
        return (string) DB::table('users')->value('password');
    }
}
