<?php

namespace Anvil\Platform\Password;

use Closure;
use Illuminate\Support\Facades\Validator;

/**
 * What a password must be, in one place for setup, Settings > Security, the page
 * that resets a forgotten password and the command that does the same on a server:
 * at least 12 characters, and no more than the hash can hold.
 */
final class PasswordRule
{
    public const MIN = 12;

    /** bcrypt, which hashes the password, ignores everything past this many bytes. */
    public const MAX_BYTES = 72;

    /** @return list<string|Closure> the rules for the password itself, as the validator takes them */
    public static function rules(): array
    {
        return [
            'string',
            'min:'.self::MIN,
            static function (string $attribute, mixed $value, Closure $fail): void {
                if (is_string($value) && strlen($value) > self::MAX_BYTES) {
                    $fail('That password is too long. Use '.self::MAX_BYTES.' characters or fewer.');
                }

                // bcrypt cannot hash one. Nobody types it; a program might send it.
                if (is_string($value) && str_contains($value, "\0")) {
                    $fail('That password has a character that cannot be used. Type another one.');
                }
            },
        ];
    }

    /**
     * What is wrong with a new password typed twice: the field's name => what to say,
     * for the fields "password" and "password_confirmation". Empty when it is right.
     *
     * @return array<string, string>
     */
    public static function problems(#[\SensitiveParameter] mixed $password, #[\SensitiveParameter] mixed $again): array
    {
        $short = 'Use at least '.self::MIN.' characters for the new password.';

        $validator = Validator::make(
            ['password' => $password, 'password_confirmation' => $again],
            ['password' => ['required', ...self::rules()]],
            ['password.required' => $short, 'password.string' => $short, 'password.min' => $short],
        );

        $problems = $validator->errors()->has('password') ? ['password' => $validator->errors()->first('password')] : [];

        if ($password !== $again) {
            $problems['password_confirmation'] = 'The two new passwords do not match. Type them again.';
        }

        return $problems;
    }
}
