<?php

namespace Anvil\Platform\Http\Requests\Install;

use Anvil\Platform\Support\UploadLimits;
use Illuminate\Foundation\Http\FormRequest;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * The setup wizard's restore page: a backup file arrived, with a key file or a
 * passphrase. This checks only that they arrived and are not absurdly big. What
 * the backup really is gets decided from its contents when it is opened (see
 * Anvil\Platform\Backup\BackupOpener), never from its name or the type the browser
 * reported, and whether the key is the right one is decided by trying it.
 *
 * A file bigger than the server's upload limit is reported with the limit in
 * the message. (A request bigger than PHP's whole-request limit loses its form
 * token too, and is answered before it gets here: see bootstrap/app.php.)
 *
 * The box to keep the key file for new backups (see Anvil\Platform\Backup\KeyKeeper) is a
 * yes-or-no here; whether it can be done is decided by the controller.
 *
 * The passphrase is never put back into the page or the session: see
 * "dontFlash" in bootstrap/app.php.
 */
final class RestoreRequest extends FormRequest
{
    protected $redirectRoute = 'install.restore';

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
            'backup' => ['bail', 'required', 'file'],
            'key_file' => ['nullable', 'file', 'max:16'],
            'passphrase' => ['nullable', 'string', 'max:1024'],
            'keep_key' => ['nullable', 'boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        $uploadProblem = match ($this->uploadError('backup')) {
            UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => app(UploadLimits::class)->tooBigMessage(),
            UPLOAD_ERR_PARTIAL => 'The backup file did not arrive whole. Try uploading it again.',
            UPLOAD_ERR_NO_FILE, null => 'Choose the backup file made by the other install. It ends in .anvilbak.',
            default => 'The backup file could not be uploaded. Try again, or restore with "php artisan anvil:backup:restore" where you can run commands.',
        };

        $keyProblem = 'The key file could not be uploaded, or it is too big to be a key file. A key file is a few short lines of text.';

        return [
            'backup.required' => $uploadProblem,
            'backup.file' => $uploadProblem,
            'backup.uploaded' => $uploadProblem,
            'key_file.file' => $keyProblem,
            'key_file.uploaded' => $keyProblem,
            'key_file.max' => $keyProblem,
            'passphrase.max' => 'That passphrase is too long to be one.',
            'keep_key.boolean' => 'The choice to keep the key was not understood. Tick the box or leave it empty.',
        ];
    }

    /** The PHP upload error code of a file field, or null when nothing was sent under that name. */
    private function uploadError(string $field): ?int
    {
        $file = $this->files->get($field);

        return $file instanceof UploadedFile ? $file->getError() : null;
    }
}
