<?php

namespace Anvil\Platform\Http\Requests\Settings;

use Anvil\Platform\LogoImage;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Settings > Branding, upload a logo. This only checks that a file arrived and
 * is not too big. What the file really is gets decided from its contents when
 * it is processed (see Anvil\Platform\LogoImage), never from its name or the
 * type the browser reported.
 */
final class LogoRequest extends FormRequest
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
            // "max" is in kilobytes.
            'logo' => ['bail', 'required', 'file', 'max:'.intdiv(LogoImage::MAX_BYTES, 1024)],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'logo.required' => 'Choose a PNG, JPEG or WebP picture to upload.',
            'logo.file' => 'The picture could not be uploaded. Try a smaller file: logos up to 1 MB are accepted here, and the server may allow less.',
            'logo.uploaded' => 'The picture could not be uploaded. Try a smaller file: logos up to 1 MB are accepted here, and the server may allow less.',
            'logo.max' => 'The logo is larger than 1 MB. Choose a smaller picture.',
        ];
    }
}
