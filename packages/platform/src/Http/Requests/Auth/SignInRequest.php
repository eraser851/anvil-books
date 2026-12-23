<?php

namespace Anvil\Platform\Http\Requests\Auth;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Auth;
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
 * answer, so the form does not tell anyone which accounts exist.
 */
final class SignInRequest extends FormRequest
{
    /** Wrong tries allowed per sign-in name or email address and network address, per minute. */
    public const ATTEMPTS = 5;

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
            RateLimiter::hit($key, 60);

            throw ValidationException::withMessages([
                'email' => 'That sign-in name or email address and password do not match an account.',
            ]);
        }

        RateLimiter::clear($key);
    }

    private function throttleKey(): string
    {
        return 'sign-in|'.Str::transliterate(Str::lower((string) $this->input('email'))).'|'.$this->ip();
    }
}
