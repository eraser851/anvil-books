<?php

namespace Anvil\Platform\Http\Requests\Settings;

use Anvil\Ui\AccentCheck;
use Anvil\Ui\Color;
use Closure;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Settings > Branding, accent color: a hex color that passes the same contrast
 * rules as the Custom theme (see Anvil\Ui\AccentCheck), or nothing, which goes
 * back to the default.
 */
final class AccentRequest extends FormRequest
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
            'accent' => [
                'bail',
                'nullable',
                'string',
                'regex:/^#?([0-9a-f]{3}|[0-9a-f]{6})$/i',
                static function (string $attribute, mixed $value, Closure $fail): void {
                    $problem = is_string($value) && Color::isHex($value) ? AccentCheck::problem($value) : null;

                    if ($problem !== null) {
                        $fail($problem);
                    }
                },
            ],
        ];
    }

    /**
     * The accent as "#rrggbb", or null when the field was left empty.
     */
    public function accent(): ?string
    {
        $accent = $this->validated('accent');

        return is_string($accent) && $accent !== '' ? Color::normalize($accent) : null;
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'accent.string' => 'The accent color must be a hex value like #1d5fbf.',
            'accent.regex' => 'The accent color must be a hex value like #1d5fbf.',
        ];
    }
}
