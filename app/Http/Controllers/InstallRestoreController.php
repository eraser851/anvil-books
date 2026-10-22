<?php

namespace App\Http\Controllers;

use Anvil\Platform\InstallState;
use Anvil\Platform\StorageException;
use App\Backup\BackupException;
use App\Backup\BackupFormat;
use App\Backup\BackupSecret;
use App\Backup\BackupStore;
use App\Backup\KeySource;
use App\Http\Requests\Install\RestoreRequest;
use App\Install\InstallException;
use App\Install\RestoreInstall;
use App\Install\Wizard;
use App\Support\UploadLimits;
use App\Transfer\TransferException;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * The setup wizard's restore page at /install/restore: bring books back from an
 * encrypted backup instead of creating a new owner. It is for a person with no
 * command line (the desktop app, a web host without a terminal); anyone who has
 * one can run "php artisan anvil:backup:restore", which does the same.
 *
 * It is a side road of the wizard, like the import page, not a step: the routes
 * keep it closed until the setup code has been entered and the database step is
 * done, limit how often it can be used (by network address, because every try
 * opens and decrypts a whole backup), and close it with the rest of the wizard
 * once setup has finished (see InstallGuard), so a finished install can never be
 * overwritten from the browser. The restore itself refuses a database that
 * already has data, a different version, and every other thing the command
 * refuses, and changes nothing when it does (see App\Install\RestoreInstall).
 *
 * What is uploaded is handled as little as possible:
 *
 *  - the backup is moved at once into the private tmp folder of the data folder
 *    (never the backups folder), and is deleted when the request ends, however
 *    it ends, and at shutdown after a fatal error;
 *  - the key file is read once and let go; the passphrase is held in a value that
 *    cannot be printed or logged, is never put back into the page or the session,
 *    and is never written anywhere;
 *  - the decrypted archive is made, checked and deleted by the restore itself.
 *
 * The page shows the server's upload limit, and a file over it gets a message
 * that names the limit. No key, passphrase, setup code or database detail is
 * ever shown or logged.
 */
class InstallRestoreController extends Controller
{
    public function show(Request $request, UploadLimits $limits): View
    {
        return view('install.restore', [
            'missing' => BackupFormat::missingRequirement(),
            'uploadsOn' => $limits->enabled(),
            'uploadLimit' => $limits->human(),
            // Set by the error page for a request that was bigger than PHP lets through (see bootstrap/app.php).
            'tooBig' => $request->query('too_large') !== null ? $limits->tooBigMessage() : null,
        ]);
    }

    public function store(RestoreRequest $request, RestoreInstall $restore, InstallState $state, BackupStore $store): RedirectResponse
    {
        // The guard that runs first already sends a finished install away; this keeps
        // the rule in the one place that would do the damage as well.
        if ($state->isInstalled()) {
            return redirect()->route('login');
        }

        $wizard = Wizard::for($request);

        // A big backup takes longer than a web request is usually allowed, and a closed tab must not stop it half-way.
        if (function_exists('set_time_limit')) {
            @set_time_limit(0);
        }

        ignore_user_abort(true);

        $keyUpload = $request->file('key_file');
        $staged = null;

        try {
            // Cheap checks first: a request with no usable key is refused before the backup is stored.
            $secret = $this->secretFrom($request);
            $staged = $store->stageUpload($request->file('backup'));
            $result = $restore($wizard, $staged, $secret);
        } catch (BackupException|TransferException|InstallException|StorageException $exception) {
            // All of them carry a plain sentence that is safe to show.
            return redirect()->route('install.restore')->withErrors(['backup' => $exception->getMessage()]);
        } finally {
            // The backup and the key file do not stay on this server a moment longer than the request.
            if ($staged !== null && is_file($staged)) {
                @unlink($staged);
            }

            $keyPath = $keyUpload?->getRealPath();

            if (is_string($keyPath) && $keyPath !== '' && is_file($keyPath)) {
                @unlink($keyPath);
            }
        }

        // Setup is finished: forget what was collected, and end this session so
        // nothing from it is left behind, as when setup finishes the usual way.
        $wizard->forget();
        $request->session()->invalidate();

        // A restore does not bring the key back (it never travels with the backups), so say what is next.
        $request->session()->flash('status', 'Your books were restored from the backup made on '.$result->header->createdAt.'. Sign in with an account from the install it came from. This install has no backup key yet: after signing in, make one in Settings > Backups.');

        return redirect()->route('login');
    }

    /**
     * The secret that opens the backup: the key file that was uploaded, or the
     * passphrase that was typed, and exactly one of them.
     *
     * @throws BackupException
     */
    private function secretFrom(RestoreRequest $request): BackupSecret
    {
        $keyFile = $request->file('key_file');
        $passphrase = $request->input('passphrase');
        $passphrase = is_string($passphrase) && $passphrase !== '' ? $passphrase : null;

        if ($keyFile !== null && $passphrase !== null) {
            throw new BackupException('Give either the key file or the passphrase, not both.');
        }

        if ($keyFile !== null) {
            if (! $keyFile->isValid()) {
                throw new BackupException('The key file did not arrive whole. Try uploading it again.');
            }

            return KeySource::fromKeyFile((string) $keyFile->getRealPath());
        }

        if ($passphrase !== null) {
            try {
                return BackupSecret::passphrase($passphrase);
            } finally {
                sodium_memzero($passphrase);
            }
        }

        throw new BackupException('Give the key file that opens this backup, or the passphrase it was made with.');
    }
}
