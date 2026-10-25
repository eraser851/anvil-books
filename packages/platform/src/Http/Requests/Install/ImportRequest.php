<?php

namespace Anvil\Platform\Http\Requests\Install;

use Illuminate\Foundation\Http\FormRequest;

/**
 * The setup wizard's import page: an export ZIP was chosen and arrived. This
 * checks only that. What the file really is gets decided from its contents when
 * it is opened (see Anvil\Platform\Transfer\ExportArchive), never from its name or the type
 * the browser reported. The size is limited by the server's own upload limits.
 */
final class ImportRequest extends FormRequest
{
    protected $redirectRoute = 'install.import';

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
            'export' => ['bail', 'required', 'file'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        $message = 'The file could not be uploaded. It may be larger than this server accepts. Use "php artisan anvil:import" if you can run commands on the server, or ask your host to raise the upload limit.';

        return [
            'export.required' => 'Choose the export file made by the other install.',
            'export.file' => $message,
            'export.uploaded' => $message,
        ];
    }
}
