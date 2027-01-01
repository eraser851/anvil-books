<?php

namespace Anvil\Platform\Http\Requests\Auth;

use Anvil\Platform\Lock\AppLock;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * The sign-in form: a sign-in name or an email address, and a password.
 *
 * What is typed is compared with the user's "email" column, in lower case, and
 * need not look like an email address: a product may keep a plain sign-in name
 * there (in lower case).
 *
 * Five wrong tries for one name or address from one network address lock that
 * pair out for a minute. A wrong name and a wrong password get the same
 * answer, so the form does not tell anyone which accounts exist. Signing in also
 * forgets the wrong passwords typed on the lock page and in Settings > Security.
 */
final class SignInRequest extends FormRequest
{
    /** Wrong tries allowed per sign-in name or email address and network address, per minute. */
    public const ATTEMPTS = 5;

    private const SECONDS = 60;

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'email' => ['required', 'string', 'max:190'],
            'password' => ['required', 'string', 'max:256'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'email.required' => 'Enter your sign-in name or email address.',
            'email.max' => 'That sign-in name or email address is too long.',
            'password.required' => 'Enter your password.',
            'password.max' => 'That password is too long.',
        ];
    }

    /**
     * Sign the person in, or say why not.
     *
     * @throws ValidationException
     */
    public function authenticate(): void
    {
        $key = $this->throttleKey();

        if (RateLimiter::tooManyAttempts($key, self::ATTEMPTS)) {
            throw ValidationException::withMessages([
                'email' => 'Too many tries. Wait '.RateLimiter::availableIn($key).' seconds, then try again.',
            ]);
        }

        $credentials = [
            'email' => Str::lower((string) $this->validated('email')),
            'password' => (string) $this->validated('password'),
        ];

        if (! Auth::attempt($credentials)) {
            // It is refused whatever the count says. A count that is not kept limits nothing, so the log says it.
            if ((int) RateLimiter::hit($key, self::SECONDS) < 1) {
                Log::error('Wrong passwords on the sign-in page cannot be counted, because the cache keeps nothing.', ['event' => 'sign_in.not_counted']);
            }

            throw ValidationException::withMessages([
                'email' => 'That sign-in name or email address and password do not match an account.',
            ]);
        }

        RateLimiter::clear($key);
        app(AppLock::class)->forgetWrongTries(Auth::user());
    }

    /**
     * Forget the wrong tries for one name or address, from every network address (its
     * password was changed or reset). The counts are kept under a name this cannot list,
     * so it starts new ones: the old counts are never looked at again, and are gone after
     * their minute.
     */
    public static function forgetTries(string $email): void
    {
        self::counts()->put(self::startedKey($email), bin2hex(random_bytes(8)), self::SECONDS * 2);
    }

    private function throttleKey(): string
    {
        $email = (string) $this->input('email');
        $started = self::counts()->get(self::startedKey($email));

        return 'sign-in|'.self::plain($email).'|'.$this->ip().(is_string($started) ? '|'.$started : '');
    }

    private static function startedKey(string $email): string
    {
        return 'sign-in-started|'.hash('sha256', self::plain($email));
    }

    private static function plain(string $email): string
    {
        return Str::transliterate(Str::lower($email));
    }

    /** Where the rate limiter keeps its counts. */
    private static function counts(): Repository
    {
        return Cache::store(config('cache.limiter'));
    }
}
