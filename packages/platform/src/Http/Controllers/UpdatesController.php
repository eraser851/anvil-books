<?php

namespace Anvil\Platform\Http\Controllers;

use Anvil\Platform\Backup\BackupException;
use Anvil\Platform\Backup\BackupStore;
use Anvil\Platform\Backup\KeySource;
use Anvil\Platform\DataDirectory;
use Anvil\Platform\Support\UploadLimits;
use Anvil\Platform\Update\TrustedKeys;
use Anvil\Platform\Update\UpdateException;
use Anvil\Platform\Update\UpdateService;
use Anvil\Platform\Update\UpdateState;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\File\Exception\FileException;
use Throwable;

/**
 * Settings > Updates, for the owner only (the "manage-updates" gate, applied in
 * routes/web.php): this version, the latest update and how it ended, and
 * installing a newer version from a package the owner downloaded.
 *
 * Installing is two steps, both form posts limited to a few a minute:
 *
 *  1. "Check and prepare": the package is uploaded, moved at once into the
 *     private tmp folder of the data folder, checked (signature, every file,
 *     platform, a newer version, a usable backup key) and unpacked beside the
 *     program folder by UpdateService::prepare(), then deleted. Nothing in use
 *     has changed; the page shows what is ready and offers "Install now" and
 *     "Discard".
 *  2. "Install now" starts the launcher's update helper (UpdateService::
 *     startHelper()), which stops this app, makes the backup, swaps the program
 *     folders, starts the new version and checks it, and puts the old version
 *     back if it does not work. This request answers with a page that says the
 *     app is restarting; the page shows the outcome when it is reloaded.
 *
 * This app never looks for updates by itself (config anvil.update.check_url is
 * null): there are no public releases yet, and a check would be the app talking
 * to someone on its own. See docs/updates.md.
 */
class UpdatesController
{
    public function show(Request $request, UpdateService $updates, UpdateState $state, KeySource $keys, UploadLimits $limits, TrustedKeys $trusted): View
    {
        $record = $updates->status();
        $ready = null;
        $readyProblem = null;

        if ($record !== null && $record['state'] === UpdateState::PREPARED) {
            try {
                $ready = $updates->ready();
            } catch (UpdateException $exception) {
                $readyProblem = $exception->getMessage();
            }
        }

        $key = $keys->describe();

        return view('anvil-platform::settings.updates', [
            'version' => $updates->currentVersion()?->text,
            'installDir' => $updates->configuredInstallDir(),
            'dataDir' => DataDirectory::path(),
            'unavailable' => $updates->unavailableReason(),
            'record' => $record === null ? null : $this->describe($record),
            'ready' => $ready,
            'readyProblem' => $readyProblem,
            'applying' => $state->isApplying(),
            'keyReady' => $key['set'] && $key['problem'] === null,
            'trustedKeys' => array_keys($trusted->all()),
            'uploadLimit' => $limits->human(),
            'tooBig' => $request->query('too_large') !== null ? $limits->tooBigMessage() : null,
        ]);
    }

    public function prepare(Request $request, UpdateService $updates, BackupStore $store): RedirectResponse
    {
        $upload = $request->file('package');

        if ($upload === null || is_array($upload)) {
            return $this->back('Choose the update package (a ZIP file) to upload.');
        }

        if (! $upload->isValid()) {
            return $this->back('The package did not arrive whole. Try uploading it again.');
        }

        // Checking and unpacking a whole package takes longer than a web request is usually allowed.
        if (function_exists('set_time_limit')) {
            @set_time_limit(0);
        }

        ignore_user_abort(true);

        $staged = null;

        try {
            $staged = $this->stage($upload, $store);
            $record = $updates->prepare($staged, null, $upload->getClientOriginalName());
        } catch (UpdateException $exception) {
            return $this->back($exception->getMessage());
        } finally {
            // The package is not kept: what is needed of it is unpacked beside the program folder.
            if ($staged !== null && is_file($staged)) {
                @unlink($staged);
            }
        }

        return redirect()->route('updates.show')->with('status', sprintf('Version %s is checked and ready to install. Nothing has changed yet.', $record['to']));
    }

    public function install(UpdateService $updates): View|RedirectResponse
    {
        try {
            $record = $updates->ready();
            $updates->startHelper();
        } catch (UpdateException $exception) {
            return $this->back($exception->getMessage());
        }

        Log::info('An update was started from Settings > Updates.', ['event' => 'update.started', 'from' => $record['from'], 'to' => $record['to']]);

        return view('anvil-platform::settings.updates-installing', ['from' => $record['from'], 'to' => $record['to']]);
    }

    public function discard(UpdateService $updates): RedirectResponse
    {
        try {
            $updates->discard();
        } catch (UpdateException $exception) {
            return $this->back($exception->getMessage());
        }

        return redirect()->route('updates.show')->with('status', 'The prepared update was discarded. Nothing else was changed.');
    }

    /**
     * Move the upload into the private tmp folder of the data folder at once, under a hidden name
     * that the backup clean-up recognises, and have it deleted at shutdown even after a fatal error.
     *
     * @throws UpdateException
     */
    private function stage(UploadedFile $upload, BackupStore $store): string
    {
        try {
            $store->prepareScratch();
            $store->sweepStale();
        } catch (BackupException $exception) {
            throw new UpdateException($exception->getMessage());
        }

        $path = $store->scratchName('update');
        $store->deleteAtShutdown($path);

        try {
            $upload->move(dirname($path), basename($path));
        } catch (FileException) {
            throw new UpdateException('The uploaded package could not be stored. Check that the data folder has free space.');
        }

        return $path;
    }

    private function back(string $message): RedirectResponse
    {
        return redirect()->route('updates.show')->withErrors(['update' => $message]);
    }

    /**
     * @param  array<string, string|null>  $record
     * @return array<string, string|bool|null>
     */
    private function describe(array $record): array
    {
        return $record + [
            'label' => match ($record['state']) {
                UpdateState::PREPARED => 'Ready to install',
                UpdateState::BACKED_UP => 'Being installed',
                UpdateState::INSTALLED => 'Installed',
                UpdateState::ROLLED_BACK => 'Did not work; put back',
                UpdateState::ROLLBACK_FAILED => 'Did not work; needs you',
                UpdateState::NOT_INSTALLED => 'Not installed',
                default => 'Discarded',
            },
            'tone' => match ($record['state']) {
                UpdateState::INSTALLED => 'success',
                UpdateState::ROLLED_BACK, UpdateState::NOT_INSTALLED, UpdateState::PREPARED, UpdateState::BACKED_UP => 'warning',
                UpdateState::ROLLBACK_FAILED => 'danger',
                default => 'neutral',
            },
            'when' => $this->when($record['finished_at'] ?? $record['backed_up_at'] ?? $record['prepared_at']),
        ];
    }

    private function when(?string $iso): ?string
    {
        if ($iso === null) {
            return null;
        }

        try {
            return CarbonImmutable::parse($iso, 'UTC')->format('Y-m-d H:i').' UTC';
        } catch (Throwable) {
            return null;
        }
    }
}
