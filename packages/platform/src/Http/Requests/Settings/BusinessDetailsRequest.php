<?php

namespace Anvil\Platform\Http\Requests\Settings;

use Anvil\Core\Product;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Settings > Branding, business details: the business name, and an address if
 * the person wants one. The limits are the ones the setup wizard uses.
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
        return [
            'name' => ['required', 'string', 'max:150'],
            'address' => ['nullable', 'string', 'max:500'],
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
        ];
    }
}
