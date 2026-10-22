<?php

namespace App\Http\Controllers;

use App\Backup\BackupException;
use App\Backup\BackupFormat;
use App\Backup\BackupKeyFile;
use App\Backup\BackupRuns;
use App\Backup\BackupSchedule;
use App\Backup\BackupService;
use App\Backup\BackupStore;
use App\Backup\KeySource;
use App\Backup\Retention;
use App\Transfer\TransferException;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;

/**
 * Settings > Backups, for the owner only (the "manage-backups" gate, applied in
 * routes/web.php): the last backup and how it went, the schedule and retention,
 * where the key comes from (never the key itself), the backups in the folder,
 * "Back up now", a download of one backup, and how to restore.
 *
 * "Back up now" and "Create a key file" are form posts, limited to a few a
 * minute for each signed-in person. "Back up now" never deletes old backups; the
 * schedule and the command do (see Retention). A download is a form post too, limited the
 * same way as an export, and sends the file from the backups folder as it is
 * (it is encrypted already); only a name that the folder lists is ever served.
 * Restoring is not done here: it goes into an install that holds no data, which
 * this one, being signed in to, is not. See App\Backup\BackupService and
 * docs/backup-restore.md.
 */
class BackupsController extends Controller
{
    public function show(BackupStore $store, BackupRuns $runs, KeySource $keys): View
    {
        $all = $runs->all();
        $last = $all[0] ?? null;

        return view('settings.backups', [
            'missing' => BackupFormat::missingRequirement(),
            'key' => $keys->describe(),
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
            ],
            'retention' => Retention::fromConfig(),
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

    public function createKey(KeySource $keys): RedirectResponse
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

        return redirect()->route('backups.show')->with('status', 'The key file was made. Copy it somewhere other than this computer now: it is the only way to open your backups.');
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
                default => 'Command',
            },
            'startedBy' => match ($run['trigger']) {
                'scheduled' => 'the schedule',
                'manual' => '"Back up now"',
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
            return CarbonImmutable::parse($iso, 'UTC')->format('Y-m-d H:i').' UTC';
        } catch (Throwable) {
            // The run log is a file that a person can edit; a time that is not a time must not break the page.
            return '(unknown time)';
        }
    }
}
