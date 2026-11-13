<?php

namespace Anvil\Platform\Http\Controllers;

use Anvil\Core\Clock;
use Anvil\Platform\Backup\BackupException;
use Anvil\Platform\Backup\BackupFormat;
use Anvil\Platform\Backup\BackupKeyFile;
use Anvil\Platform\Backup\BackupKeyState;
use Anvil\Platform\Backup\BackupRuns;
use Anvil\Platform\Backup\BackupSchedule;
use Anvil\Platform\Backup\BackupService;
use Anvil\Platform\Backup\BackupStore;
use Anvil\Platform\Backup\CatchUp;
use Anvil\Platform\Backup\KeyCopy;
use Anvil\Platform\Backup\KeySource;
use Anvil\Platform\Backup\Retention;
use Anvil\Platform\Support\TimeZoneList;
use Anvil\Platform\Transfer\TransferException;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use RuntimeException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;

/**
 * Settings > Backups, for the owner only (the "manage-backups" gate, applied in
 * routes/web.php): the last backup and how it went, the schedule and retention,
 * where the key comes from (never the key itself), a copy of the key file, the
 * backups in the folder, "Back up now", a download of one backup, and how to
 * restore.
 *
 * "Back up now" and "Create a key file" are form posts, limited to a few a
 * minute for each signed-in person. "Back up now" never deletes old backups; the
 * schedule and the command do (see Retention). A download is a form post too, limited the
 * same way as an export, and sends the file from the backups folder as it is
 * (it is encrypted already); only a name that the folder lists is ever served.
 *
 * A copy of the key file is offered after the key file is made (once, in the
 * same session) and, at any time, when the owner types their password. It is
 * sent as a file and never shown on a page; every copy sent is noted in the
 * application log (without the key) and counted in backup-key.json. The owner
 * is reminded until they say a copy is saved. See Anvil\Platform\Backup\KeyCopy.
 *
 * Restoring is not done here: it goes into an install that holds no data, which
 * this one, being signed in to, is not. A person with no command line restores
 * on the setup pages instead (see InstallRestoreController). See
 * Anvil\Platform\Backup\BackupService and docs/backup-restore.md.
 */
class BackupsController
{
    public function show(Request $request, BackupStore $store, BackupRuns $runs, KeySource $keys, KeyCopy $copy, BackupKeyState $keyState): View
    {
        $all = $runs->all();
        $last = $all[0] ?? null;
        $known = $keyState->read();

        return view('anvil-platform::settings.backups', [
            'missing' => BackupFormat::missingRequirement(),
            'key' => $keys->describe(),
            'copy' => [
                'offer' => $copy->offerable(),
                'grant' => $copy->hasGrant($request->session()),
                'saved' => $known['saved_at'] === null ? null : $this->when($known['saved_at']),
                'downloads' => $known['downloads'],
                'lastDownload' => $known['last_download_at'] === null ? null : $this->when($known['last_download_at']),
            ],
            'folder' => $store->path(),
            'backups' => array_map(fn ($file): array => [
                'name' => $file->name,
                'made' => $this->when($file->time->format('Y-m-d\TH:i:s\Z')),
                'size' => BackupFormat::size($file->bytes),
            ], $store->list()),
            'last' => $last === null ? null : $this->describeRun($last),
            'runs' => array_map(fn (array $run): array => $this->describeRun($run), array_slice($all, 0, 8)),
            'schedule' => [
                'enabled' => BackupSchedule::enabled(),
                'time' => BackupSchedule::time(),
                'timezone' => BackupSchedule::timezone(),
                'catchUp' => CatchUp::enabled(),
                'catchUpHours' => CatchUp::hours(),
            ],
            'retention' => Retention::fromConfig(),
            'clock' => TimeZoneList::label(Clock::zone()),
        ]);
    }

    public function run(BackupService $backups): RedirectResponse
    {
        // A big install takes longer than a web request is usually allowed, and a closed tab must not stop it half-way.
        if (function_exists('set_time_limit')) {
            @set_time_limit(0);
        }

        ignore_user_abort(true);

        try {
            // "Back up now" never deletes anything: a backup made before a risky change must still be there afterwards.
            $result = $backups->backup('manual', prune: false);
        } catch (BackupException|TransferException $exception) {
            // The message is a plain sentence that is safe to show.
            return redirect()->route('backups.show')->withErrors(['backup' => $exception->getMessage()]);
        }

        return redirect()->route('backups.show')->with('status', sprintf(
            'Backup made%s: %s (%s).',
            $result->verified ? ' and checked' : '',
            $result->name,
            BackupFormat::size($result->bytes)
        ));
    }

    public function download(Request $request, BackupStore $store): BinaryFileResponse|RedirectResponse
    {
        $name = $request->input('file');
        $file = is_string($name) ? $store->find($name) : null;

        if ($file === null) {
            return redirect()->route('backups.show')->withErrors(['backup' => 'That backup is not in the backups folder, so nothing was downloaded.']);
        }

        $response = response()->download($file->path, $file->name, [
            'Content-Type' => 'application/octet-stream',
            'Cache-Control' => 'no-store',
        ]);

        // A download response is public by default. A backup is encrypted, but its header says what and when, so no shared cache may keep it.
        $response->setPrivate();

        return $response;
    }

    public function createKey(Request $request, KeySource $keys, BackupKeyState $keyState, KeyCopy $copy): RedirectResponse
    {
        $status = $keys->describe();

        if ($status['set'] || ! $status['canCreate']) {
            return redirect()->route('backups.show')->withErrors(['backup' => 'A backup key is already set, or a file is in the way, so no new key was made and nothing was changed.']);
        }

        try {
            $made = BackupKeyFile::create($status['defaultPath']);
        } catch (BackupException $exception) {
            return redirect()->route('backups.show')->withErrors(['backup' => $exception->getMessage()]);
        }

        if (! $made) {
            return redirect()->route('backups.show')->withErrors(['backup' => 'A file is already there, so no new key was made and nothing was changed.']);
        }

        // The owner may download one copy now without typing the password, and is reminded until they say a copy is saved.
        $keyState->noteMade();
        $copy->grant($request->session());

        return redirect()->route('backups.show')->with('status', 'The key file was made. Copy it somewhere other than this computer now: it is the only way to open your backups.');
    }

    /**
     * Send a copy of the key file as a download. Allowed only for the key file
     * this app made, and only right after it was made (once) or when the owner
     * types the account password with the request. Wrong passwords are limited
     * to five in 15 minutes for each person, on top of the route's own limit.
     */
    public function copyKey(Request $request, KeyCopy $copy, BackupKeyState $keyState): BinaryFileResponse|RedirectResponse
    {
        $user = $request->user();
        $person = (string) $user?->getAuthIdentifier();

        if (! $copy->offerable()) {
            return $this->keyCopyError('A copy can be downloaded only of the key file this app made. The key in use comes from the environment, so keep your own copy of it.');
        }

        $password = $request->input('password');
        $limitKey = 'backup-key-copy:'.$person;

        if (is_string($password) && $password !== '') {
            if (RateLimiter::tooManyAttempts($limitKey, 5)) {
                return $this->keyCopyError('Too many wrong passwords. Wait a few minutes, then try again.');
            }

            if (! $this->passwordIsRight($password, (string) $user?->getAuthPassword())) {
                RateLimiter::hit($limitKey, 900);
                Log::warning('A copy of the backup key file was refused: wrong password.', ['event' => 'backup.key.copy_refused', 'user' => $person]);

                return $this->keyCopyError('That password is not right, so no copy was sent.');
            }

            RateLimiter::clear($limitKey);
            $how = 'password';
        } elseif ($copy->consumeGrant($request->session())) {
            $how = 'new key';
        } else {
            return $this->keyCopyError('Type your password to download a copy of the key file.');
        }

        try {
            $copy->check();
        } catch (BackupException $exception) {
            return $this->keyCopyError($exception->getMessage());
        }

        $keyState->noteDownloaded();

        // The application's record of who did what, until the audit trail exists. Never the key.
        Log::info('A copy of the backup key file was downloaded.', ['event' => 'backup.key.copied', 'user' => $person, 'how' => $how]);

        $response = response()->download($copy->path(), $copy->downloadName(), [
            'Content-Type' => 'application/octet-stream',
            'Cache-Control' => 'no-store',
        ]);

        // The key must not be kept by a shared cache.
        $response->setPrivate();

        return $response;
    }

    /** The owner says a copy of the key file is saved somewhere other than this computer. */
    public function keySaved(Request $request, KeyCopy $copy, BackupKeyState $keyState): RedirectResponse
    {
        $destination = $request->input('back') === 'home' ? redirect()->route('home') : redirect()->route('backups.show');

        if (! $copy->offerable()) {
            return $destination;
        }

        if (! $keyState->confirmSaved()) {
            return $destination->withErrors(['backup' => 'That could not be saved. Check that this site may write to the data folder, then try again.']);
        }

        return $destination->with('status', 'Thank you. The reminder to save a copy of the key is gone.');
    }

    /** A stored hash that is not one this application makes (or is empty) is a password that does not match. */
    private function passwordIsRight(string $password, string $hash): bool
    {
        try {
            return $hash !== '' && Hash::check($password, $hash);
        } catch (RuntimeException) {
            return false;
        }
    }

    private function keyCopyError(string $message): RedirectResponse
    {
        return redirect()->route('backups.show')->withErrors(['key_copy' => $message]);
    }

    /**
     * A run for the page: the time in words, the status, the file, the size.
     *
     * @param  array{at: string, trigger: string, status: string, file: string|null, bytes: int|null, error: string|null}  $run
     * @return array{when: string, trigger: string, startedBy: string, status: string, ok: bool, file: string|null, size: string|null, error: string|null}
     */
    private function describeRun(array $run): array
    {
        return [
            'when' => $this->when($run['at']),
            'trigger' => match ($run['trigger']) {
                'scheduled' => 'Scheduled',
                'manual' => 'Back up now',
                'catch-up' => 'Catch-up',
                'update' => 'Before an update',
                default => 'Command',
            },
            'startedBy' => match ($run['trigger']) {
                'scheduled' => 'the schedule',
                'manual' => '"Back up now"',
                'catch-up' => 'the catch-up check, because a scheduled backup was missed',
                'update' => 'an update, just before it was installed',
                default => 'a command',
            },
            'status' => match ($run['status']) {
                'verified' => 'Checked',
                'made' => 'Made, not checked',
                default => 'Failed',
            },
            'ok' => $run['status'] !== 'failed',
            'file' => $run['file'],
            'size' => $run['bytes'] === null ? null : BackupFormat::size($run['bytes']),
            'error' => $run['error'],
        ];
    }

    private function when(string $iso): string
    {
        try {
            // On the install's own clock, with its name: "2026-11-10 21:12 CST".
            return Clock::shown($iso);
        } catch (Throwable) {
            // The run log is a file that a person can edit; a time that is not a time must not break the page.
            return '(unknown time)';
        }
    }
}
