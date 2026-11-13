<?php

namespace Anvil\Platform\Http\Requests\Settings;

use Anvil\Core\Clock;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Settings > General: the install's time zone, which must be one of the zones
 * PHP knows, by its exact name (the list on the page is the same list).
 */
final class GeneralRequest extends FormRequest
{
    protected $redirectRoute = 'general.edit';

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
            'timezone' => ['required', 'string', Rule::in(Clock::zones())],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'timezone.required' => 'Choose a time zone from the list.',
            'timezone.string' => 'Choose a time zone from the list.',
            'timezone.in' => 'Choose a time zone from the list.',
        ];
    }
}
