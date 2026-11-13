<?php

namespace Anvil\Platform\Http\Requests\Install;

use Anvil\Core\Clock;
use Anvil\Core\Product;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * The business or household step (OrganizationStep): its name, an address if
 * the person wants to give one, and the install's time zone (one of the zones PHP
 * knows; a form that sends none is on UTC). The words come from the product.
 */
final class BusinessRequest extends FormRequest
{
    protected $redirectRoute = 'install.business';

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
            'name' => ['required', 'string', 'max:150'],
            'address' => ['nullable', 'string', 'max:500'],
            'timezone' => ['nullable', 'string', Rule::in(Clock::zones())],
        ];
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
            'timezone.string' => 'Choose a time zone from the list.',
            'timezone.in' => 'Choose a time zone from the list.',
        ];
    }
}
