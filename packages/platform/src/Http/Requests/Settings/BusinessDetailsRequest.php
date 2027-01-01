<?php

namespace Anvil\Platform\Http\Requests\Settings;

use Anvil\Core\Product;
use Anvil\Platform\BusinessContact;
use Closure;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Settings > Branding, business details: the business name, and an address if
 * the person wants one. The limits are the ones the setup wizard uses. In a
 * product that prints documents also a phone and an email, each optional, by
 * the rules of BusinessContact; in any other product neither is looked at.
 */
final class BusinessDetailsRequest extends FormRequest
{
    protected $redirectRoute = 'branding.edit';

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        $rules = [
            'name' => ['required', 'string', 'max:150'],
            'address' => ['nullable', 'string', 'max:500'],
        ];

        if (Product::printedOn() !== null) {
            foreach (BusinessContact::FIELDS as $field) {
                $rules[$field] = ['nullable', 'bail', 'string', static function (string $attribute, string $value, Closure $fail) use ($field): void {
                    $value = BusinessContact::clean($value);
                    $problem = $value === null ? null : BusinessContact::problem($field, $value);

                    if ($problem !== null) {
                        $fail($problem);
                    }
                }];
            }
        }

        return $rules;
    }

    /**
     * The phone and email to save, null for one that was left empty; nothing at all in a
     * product that prints no documents.
     *
     * @return array{phone?: string|null, email?: string|null}
     */
    public function contact(): array
    {
        if (Product::printedOn() === null) {
            return [];
        }

        return ['phone' => BusinessContact::clean($this->validated('phone')), 'email' => BusinessContact::clean($this->validated('email'))];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'name.required' => 'Enter the name of your '.Product::word('organization').'.',
            'name.max' => 'Use a '.Product::word('organization').' name of 150 characters or fewer.',
            'address.max' => 'Use an address of 500 characters or fewer.',
            'phone.string' => 'Type the phone as text.',
            'email.string' => 'Type the email as text.',
        ];
    }
}
