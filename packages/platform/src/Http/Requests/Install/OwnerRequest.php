<?php

namespace Anvil\Platform\Http\Requests\Install;

use Anvil\Platform\Install\Wizard;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * The owner step: the first account. When this step is already done and the
 * person comes back to it, the password boxes may stay empty to keep the
 * password that was chosen.
 */
final class OwnerRequest extends FormRequest
{
    /** bcrypt, which hashes the password, ignores everything past this many bytes. */
    private const MAX_PASSWORD_BYTES = 72;

    protected $redirectRoute = 'install.owner';

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'string', 'email:rfc', 'max:190'],
            'password' => [
                Rule::requiredIf(! $this->hasChosenPassword()),
                'nullable',
                'string',
                'min:12',
                'confirmed',
                static function (string $attribute, mixed $value, Closure $fail): void {
                    if (is_string($value) && strlen($value) > self::MAX_PASSWORD_BYTES) {
                        $fail('That password is too long. Use '.self::MAX_PASSWORD_BYTES.' characters or fewer.');
                    }
                },
            ],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'name.required' => 'Enter your name.',
            'name.max' => 'Use a name of 120 characters or fewer.',
            'email.required' => 'Enter your email address.',
            'email.email' => 'Enter an email address like name@example.com.',
            'email.max' => 'Use an email address of 190 characters or fewer.',
            'password.required' => 'Choose a password.',
            'password.min' => 'Use a password of at least 12 characters. A few ordinary words in a row is a good choice.',
            'password.confirmed' => 'The two passwords are not the same. Type the same password in both boxes.',
        ];
    }

    private function hasChosenPassword(): bool
    {
        return is_string(Wizard::for($this)->data('owner')['password_hash'] ?? null);
    }
}
