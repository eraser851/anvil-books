<?php

namespace Anvil\Platform\Http\Controllers;

use Anvil\Platform\Backup\BackupException;
use Anvil\Platform\Backup\BackupFormat;
use Anvil\Platform\Backup\BackupSecret;
use Anvil\Platform\Backup\BackupStore;
use Anvil\Platform\Backup\KeyKeeper;
use Anvil\Platform\Backup\KeySource;
use Anvil\Platform\Http\Requests\Install\RestoreRequest;
use Anvil\Platform\Install\InstallException;
use Anvil\Platform\Install\RestoredNotice;
use Anvil\Platform\Install\RestoreInstall;
use Anvil\Platform\Install\Wizard;
use Anvil\Platform\InstallState;
use Anvil\Platform\StorageException;
use Anvil\Platform\Support\UploadLimits;
use Anvil\Platform\Transfer\TransferException;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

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
 * refuses, and changes nothing when it does (see Anvil\Platform\Install\RestoreInstall).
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
 *
 * A restore does not bring a key back, so the install starts with none. The page
 * offers a box, off unless ticked, to keep the key file that opened the backup as
 * this install's backup key for new backups (see Anvil\Platform\Backup\KeyKeeper). It applies
 * to a key file only, never a passphrase, and is refused before the backup is
 * stored when it cannot be done. A restore that worked is never undone because the
 * key could not be kept afterwards: the sign-in page says so, and what to do (see Anvil\Platform\Install\RestoredNotice).
 */
class InstallRestoreController
{
    public function show(Request $request, UploadLimits $limits, KeyKeeper $keeper): View
    {
        return view('anvil-platform::install.restore', [
            'missing' => BackupFormat::missingRequirement(),
            'uploadsOn' => $limits->enabled(),
            'uploadLimit' => $limits->human(),
            // Null when a key file can be kept here, else why not (this install already has a key).
            'keepRefusal' => $keeper->refusal(),
            // Set by the error page for a request that was bigger than PHP lets through (see bootstrap/app.php).
            'tooBig' => $request->query('too_large') !== null ? $limits->tooBigMessage() : null,
        ]);
    }

    public function store(RestoreRequest $request, RestoreInstall $restore, InstallState $state, BackupStore $store, KeyKeeper $keeper): RedirectResponse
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
        $keep = $request->boolean('keep_key');
        $keyOutcome = RestoredNotice::NONE;
        $staged = null;

        try {
            // Cheap checks first: a request with no usable key is refused before the backup is stored.
            $secret = $this->secretFrom($request);
            $this->requireKeepable($request, $keeper, $keep);
            $staged = $store->stageUpload($request->file('backup'));
            $result = $restore($wizard, $staged, $secret);

            // The restore worked. Keeping the key is the last step, and a problem with it does not undo the restore.
            if ($keep) {
                try {
                    $keeper->keep((string) $keyUpload?->getRealPath());
                    $keyOutcome = RestoredNotice::KEPT;
                } catch (BackupException $exception) {
                    $keyOutcome = RestoredNotice::FAILED;

                    // The sentence is plain and safe to write down (no key, no path); the sign-in page only says it failed.
                    Log::warning('A backup key file could not be kept after a restore.', ['event' => 'backup.key.keep_failed', 'reason' => $exception->getMessage()]);
                }
            }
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

        // A restore does not bring the key back (it never travels with the backups), so the sign-in page says what is
        // next. The message travels in a cookie, not in the session: see Anvil\Platform\Install\RestoredNotice for why.
        return redirect()->route('login')->withCookie(RestoredNotice::cookie($result->header->createdAt, $keyOutcome));
    }

    /**
     * Keeping the key is asked for with a key file and with nothing in the way. Checked before the backup is
     * stored, so a request that cannot keep its key restores nothing and the person can try again without the box.
     *
     * @throws BackupException
     */
    private function requireKeepable(RestoreRequest $request, KeyKeeper $keeper, bool $keep): void
    {
        if (! $keep) {
            return;
        }

        if ($request->file('key_file') === null) {
            throw new BackupException(KeyKeeper::passphraseRefusal());
        }

        $refusal = $keeper->refusal();

        if ($refusal !== null) {
            throw new BackupException($refusal.' Leave the "Keep this key file" box empty to restore anyway; nothing was restored this time.');
        }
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
