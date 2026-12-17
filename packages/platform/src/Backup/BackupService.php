<?php

namespace Anvil\Platform\Backup;

use Anvil\Core\Clock;
use Anvil\Platform\InstallState;
use Anvil\Platform\Transfer\ExportArchive;
use Anvil\Platform\Transfer\Exporter;
use Anvil\Platform\Transfer\FileChanges;
use Anvil\Platform\Transfer\Importer;
use Anvil\Platform\Transfer\Manifest;
use Anvil\Platform\Transfer\TransferException;
use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Log;
use LogicException;
use Throwable;

/**
 * Makes, checks and restores encrypted backups, and keeps the folder tidy.
 *
 * A backup is the export archive (see Anvil\Platform\Transfer\Exporter: every table the
 * migrations create, and the settings, accent color and logo from the data
 * folder) sealed with authenticated encryption (BackupSealer). It reuses the
 * export and the import as they are, with all their checks and refusals.
 *
 * backup():
 *   1. exports the install to an archive under a temporary name in the backups
 *      folder (hidden, mode 0600);
 *   2. seals the archive into a backup, also under a temporary name;
 *   3. opens that backup again with the key and checks every checksum in it
 *      (the same check as verify()), so a backup that cannot be restored is
 *      never given its real name;
 *   4. renames it to its name, and records the run;
 *   5. deletes old backups by the retention rules, only after a good backup.
 *   A failure at any step leaves nothing under a real name, deletes the
 *   temporary files, records why, and leaves older backups alone.
 *
 * restore() opens a backup, checks it completely, and only then hands it to the
 * Importer, which refuses a database that is not empty or not the same version
 * and changes nothing when it refuses. Nothing is ever restored into a
 * database that holds rows.
 *
 * The decrypted archive exists on disk only while a verify or restore runs: as
 * a hidden file in the backups folder, mode 0600, deleted afterwards.
 *
 * The application's own secrets (SealedSecrets: a key it keeps wrapped under
 * something a backup does not carry, say) are asked for when a backup is made
 * and go into its archive only; an export never carries them. A restore refuses
 * a backup with a secret this install keeps no keeper for, before anything is
 * changed, and hands each keeper its secret inside the import's transaction.
 * While a backup is made or opened, the unsealed archive in the scratch folder
 * holds them too, like every row.
 */
final class BackupService
{
    public function __construct(
        private readonly Exporter $exporter,
        private readonly Importer $importer,
        private readonly InstallState $state,
        private readonly BackupStore $store,
        private readonly KeySource $keys,
        private readonly BackupSealer $sealer,
        private readonly BackupOpener $opener,
        private readonly BackupRuns $runs,
    ) {}

    /**
     * Make a backup now.
     *
     * @param  string  $trigger  "scheduled", "manual" (the Backups page), "command", "catch-up" or "update" (just before an update; see Anvil\Platform\Update\UpdateService)
     * @param  bool  $prune  delete old backups by the retention rules afterwards
     *
     * @throws BackupException the backup could not be made; the run is in the log, unless setup has not finished or another backup is running
     */
    public function backup(string $trigger, bool $prune = true): BackupResult
    {
        return $this->make($trigger, $prune, null) ?? throw new LogicException('A backup that was not asked to check anything first was not made.');
    }

    /**
     * Make the backup that the daily schedule missed, when one is missing (see
     * CatchUp for the rules), and say what was decided.
     *
     * The rules are checked once without the lock, which is cheap and lets the
     * usual answer ("nothing is missing") cost nothing, and again under the
     * lock, so two checks that start together make at most one backup. A
     * backup or a restore that is running makes this one stop with a
     * BackupBusyException and no record. The run that is made is recorded with
     * the trigger "catch-up", and old backups are cleaned up after it like
     * after a scheduled one.
     *
     * @param  bool  $dryRun  only decide; make nothing and record nothing
     * @param  CarbonImmutable|null  $now  the time to decide at (the clock, unless a test says)
     *
     * @throws BackupException the catch-up backup could not be made, or another backup is running (BackupBusyException)
     */
    public function catchUp(bool $dryRun = false, ?CarbonImmutable $now = null): CatchUpResult
    {
        $decision = $this->catchUpDecision($now ?? Clock::utc());

        if ($dryRun || ! $decision->due() || ! $this->state->isInstalled()) {
            return new CatchUpResult($decision, null);
        }

        $backup = $this->make('catch-up', true, fn (): bool => $this->catchUpDecision($now ?? Clock::utc())->due());

        return new CatchUpResult($decision, $backup);
    }

    /** Whether a catch-up backup is due at this time, by the rules in CatchUp. Changes nothing. */
    public function catchUpDecision(CarbonImmutable $now): CatchUpDecision
    {
        $keySet = CatchUp::enabled() && $this->keys->describe()['set'];

        return CatchUp::decide(
            $this->runs->all(),
            array_map(static fn (BackupFile $file): CarbonImmutable => $file->time, $this->store->list()),
            $now,
            $keySet,
        );
    }

    /**
     * The one place a backup is made.
     *
     * @param  (callable(): bool)|null  $stillNeeded  asked once the lock is held: false means another process made the backup first, and nothing is made (null is returned)
     */
    private function make(string $trigger, bool $prune, ?callable $stillNeeded): ?BackupResult
    {
        $at = Clock::utc();

        if (! $this->state->isInstalled()) {
            throw new BackupException('Setup has not finished, so there is nothing to back up yet.');
        }

        try {
            BackupFormat::requireSupport();
            $secret = $this->keys->resolve();
            $kdf = KdfParams::fromConfig();
            $this->store->prepare();
            $this->store->prepareScratch();
        } catch (BackupException $exception) {
            $this->recordFailure($trigger, $at, $exception->getMessage());

            throw $exception;
        }

        // Not recorded as a failure: the run that holds the lock records itself.
        $lock = $this->lock();
        $temporary = [];

        try {
            // The rules are checked again with the lock held: another check may have made the backup since the first look.
            if ($stillNeeded !== null && ! $stillNeeded()) {
                return null;
            }

            $this->store->sweepStale();

            // The archive is the whole install in the clear: it goes in the private scratch folder, never
            // beside the backups, and is deleted even if this process is killed.
            $archive = $this->store->scratchName('archive');
            $sealed = $this->store->temporaryName('tmp');
            $temporary = [$archive, $sealed];
            $this->store->deleteAtShutdown($archive);
            $this->store->deleteAtShutdown($sealed);

            // The application's own secrets go into this archive only, which is sealed at once (see SealedSecrets).
            $secrets = SealedSecrets::gather();

            try {
                $summary = $this->exporter->export($archive, null, $secrets);
            } finally {
                SealedSecrets::forget($secrets);
            }

            $header = $this->sealer->seal($archive, $sealed, $secret, $kdf, (string) config('anvil.product'), self::appVersion(), $at);
            @unlink($archive);

            // The backup is opened again with the key and every checksum in it is checked,
            // before it gets its name: a backup that could not be restored is not kept.
            $verify = BackupFormat::flag('verify', true);

            if ($verify) {
                $this->verify($sealed, $secret);
            }

            $name = $this->store->nextName($at);
            $path = $this->store->path().DIRECTORY_SEPARATOR.$name;

            if (! @rename($sealed, $path)) {
                throw new BackupException('The backup could not be put in place. Check that this site may write to the backups folder.');
            }

            clearstatcache(true, $path);
            $bytes = (int) filesize($path);

            $this->runs->record([
                'at' => $at->format('Y-m-d\TH:i:s\Z'),
                'trigger' => $trigger,
                'status' => $verify ? BackupRuns::STATUS_VERIFIED : BackupRuns::STATUS_MADE,
                'file' => $name,
                'bytes' => $bytes,
                'error' => null,
            ]);
        } catch (Throwable $exception) {
            $message = $this->explain($exception);
            $this->recordFailure($trigger, $at, $message);

            throw new BackupException($message);
        } finally {
            foreach ($temporary as $file) {
                if (is_file($file)) {
                    @unlink($file);
                }
            }

            $this->unlock($lock);
        }

        $deleted = [];
        $pruneProblem = null;

        if ($prune && BackupFormat::flag('prune', true)) {
            try {
                $deleted = $this->prune(false)['deleted'];
            } catch (Throwable) {
                $pruneProblem = 'Old backups could not be cleaned up. The new backup is safe.';
            }
        }

        return new BackupResult($name, $path, $bytes, $verify, $summary->tables, $deleted, $pruneProblem, $header);
    }

    /**
     * Open a backup with the secret and check everything in it, without
     * restoring: the header, the checksum of the sealed bytes, every block, and
     * then every checksum and row count of the archive inside. Nothing is
     * changed. A backup made by another version can be verified; it can only be
     * restored by the version that made it.
     *
     * @throws BackupException|TransferException
     */
    public function verify(string $path, BackupSecret $secret): VerifyResult
    {
        BackupFormat::requireSupport();

        $block = $this->opener->inspect($path);
        $this->requireThisProduct($block->header);
        $this->opener->checkPayloadHash($block);

        return $this->withArchive($block, $secret, function (ExportArchive $archive) use ($block): VerifyResult {
            $manifest = $archive->manifest();
            $this->requireConsistent($block->header, $manifest);

            $tables = [];

            foreach ($manifest->tables as $table) {
                $tables[$table['name']] = $table['rows'];
            }

            return new VerifyResult(
                $block->header,
                $tables,
                array_keys($manifest->files),
                $block->header->appVersion === self::appVersion(),
                $manifest->storedCounts(),
                array_keys($archive->secrets()),
            );
        });
    }

    /**
     * Check a backup file's header, its size and the SHA-256 of its sealed bytes
     * against the header. No key is needed and nothing is opened: this shows
     * that a copy arrived as it left, not that the backup can be restored.
     *
     * @throws BackupException
     */
    public function checkIntact(string $path): BackupHeader
    {
        BackupFormat::requireSupport();

        $block = $this->opener->inspect($path);
        $this->opener->checkPayloadHash($block);

        return $block->header;
    }

    /**
     * Restore a backup into this install, which must hold no data and be the
     * same version. The backup is opened and checked completely first; then the
     * Importer refuses anything it refuses for an export, and changes nothing
     * when it does.
     *
     * The command restores into the database this install is set up to use. The
     * setup wizard's restore page (see Anvil\Platform\Install\RestoreInstall) names the
     * database in $destination instead: a function that is called only after the
     * backup has been opened and checked completely, so a backup that is refused
     * has not touched the database at all, and that returns where to restore to.
     *
     * @param  (callable(): array{0: array<string, string|int>|null, 1: string|null})|null  $destination  returns the database section settings.json is to have afterwards and the connection to import into; null means this install's own settings and default connection
     *
     * @throws BackupException|TransferException
     */
    public function restore(string $path, BackupSecret $secret, ?callable $destination = null): RestoreResult
    {
        BackupFormat::requireSupport();

        $block = $this->opener->inspect($path);
        $this->requireThisProduct($block->header);
        $this->requireThisVersion($block->header);
        $this->opener->checkPayloadHash($block);

        $this->store->prepare();
        $lock = $this->lock();

        try {
            $summary = $this->withArchive($block, $secret, function (ExportArchive $archive) use ($block, $destination) {
                $this->requireConsistent($block->header, $archive->manifest());

                // Every secret the backup carries needs a keeper here; refused before anything is touched.
                $secrets = $archive->secrets();
                $keepers = SealedSecrets::keepersFor($secrets);

                [$database, $connection] = $destination === null
                    ? [$this->importer->currentDatabaseSettings(), null]
                    : $destination();

                // Each keeper gets its secret (or null) inside the import's transaction, after the rows and files.
                $handOver = $keepers === [] ? null : static function (Connection $database, FileChanges $files) use ($keepers, $secrets): void {
                    foreach ($keepers as $name => $keeper) {
                        $keeper->restoreSecret($secrets[$name] ?? null, $database, $files);
                    }
                };

                return $this->importer->import($archive, $database, $connection, $handOver);
            });
        } finally {
            $this->unlock($lock);
        }

        return new RestoreResult($block->header, $summary);
    }

    /**
     * Delete the backups that the retention rules do not keep, or only list
     * them. Only files whose names are those of this product's backups are
     * considered; the newest backup and the newest one the run log records as
     * made are never deleted.
     *
     * @return array{plan: list<array{file: BackupFile, keep: bool, reasons: list<string>}>, deleted: list<string>, failed: list<string>}
     */
    public function prune(bool $dryRun): array
    {
        $plan = Retention::fromConfig()->plan($this->store->list(), $this->runs->lastSuccess()['file'] ?? null, $this->runs->lastBeforeUpdate());

        $deleted = [];
        $failed = [];

        if (! $dryRun) {
            foreach ($plan as $entry) {
                if ($entry['keep']) {
                    continue;
                }

                if (@unlink($entry['file']->path)) {
                    $deleted[] = $entry['file']->name;
                } else {
                    $failed[] = $entry['file']->name;
                }
            }
        }

        return ['plan' => $plan, 'deleted' => $deleted, 'failed' => $failed];
    }

    /**
     * Unlock a backup, decrypt it to a private temporary file, open the archive
     * and give it to $use. The temporary file and the data key are gone when
     * this returns, whatever happens.
     *
     * @template T
     *
     * @param  callable(ExportArchive): T  $use
     * @return T
     */
    private function withArchive(BackupBlock $block, BackupSecret $secret, callable $use): mixed
    {
        $dataKey = $this->opener->unlock($block, $secret);
        $temporary = null;
        $archive = null;

        try {
            // The decrypted archive is the whole install in the clear: private scratch folder, never beside the backups.
            $this->store->prepareScratch();
            $this->store->sweepStale();
            $temporary = $this->store->scratchName('archive');
            $this->store->deleteAtShutdown($temporary);
            $this->opener->decryptTo($block, $dataKey, $temporary);

            // The one place an archive may carry secrets: it was just decrypted and authenticated with the backup's key.
            $archive = ExportArchive::open($temporary, secretsAllowed: true);

            return $use($archive);
        } finally {
            sodium_memzero($dataKey);

            $archive?->close();

            if ($temporary !== null && is_file($temporary)) {
                @unlink($temporary);
            }
        }
    }

    /**
     * @throws BackupException
     */
    private function requireThisProduct(BackupHeader $header): void
    {
        if ($header->product !== (string) config('anvil.product')) {
            $product = BackupHeader::safeLabel($header->product);

            throw new BackupException(sprintf(
                'This backup was made by a different product%s, so it cannot be used by %s. Nothing was restored.',
                $product === null ? '' : ' ("'.$product.'")',
                config('anvil.name')
            ));
        }
    }

    /**
     * @throws BackupException
     */
    private function requireThisVersion(BackupHeader $header): void
    {
        if ($header->appVersion !== self::appVersion()) {
            $version = BackupHeader::safeLabel($header->appVersion);

            throw new BackupException(sprintf(
                'This backup was made by a different version of %s%s. Nothing was restored. Restore between the same version: install the version that made it, restore, then upgrade.',
                config('anvil.name'),
                $version === null ? '' : ' (version '.$version.')'
            ));
        }
    }

    /**
     * The header and the archive inside must agree. They are made together, so
     * a difference means something is wrong with the backup.
     *
     * @throws BackupException
     */
    private function requireConsistent(BackupHeader $header, Manifest $manifest): void
    {
        if ($header->product !== $manifest->product || $header->appVersion !== $manifest->appVersion) {
            throw new BackupException('The header of this backup and the archive inside it disagree about where it came from, so it cannot be trusted. Nothing was restored.');
        }
    }

    /**
     * @return resource
     *
     * @throws BackupBusyException another backup or restore is running
     * @throws BackupException the lock file cannot be used
     */
    private function lock()
    {
        $handle = @fopen($this->store->lockPath(), 'c');

        if ($handle === false) {
            throw new BackupException('The backups folder cannot be written to.');
        }

        @chmod($this->store->lockPath(), 0600);

        if (! flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);

            throw new BackupBusyException('Another backup or restore is running right now, so this one did not start. Wait for it to finish, then try again.');
        }

        return $handle;
    }

    /**
     * @param  resource  $handle
     */
    private function unlock($handle): void
    {
        flock($handle, LOCK_UN);
        fclose($handle);
    }

    /** The plain sentence to show and to record for whatever went wrong. */
    private function explain(Throwable $exception): string
    {
        if ($exception instanceof BackupException || $exception instanceof TransferException) {
            return $exception->getMessage();
        }

        // The text of an error can name the host, the user or a path, so only its kind is kept.
        Log::error('A backup failed and was undone.', ['error' => $exception::class, 'code' => (string) $exception->getCode()]);

        return 'The backup failed with an unexpected error ('.class_basename($exception).') and was undone. The application log has the kind of error.';
    }

    private function recordFailure(string $trigger, CarbonImmutable $at, string $message): void
    {
        $this->runs->record([
            'at' => $at->format('Y-m-d\TH:i:s\Z'),
            'trigger' => $trigger,
            'status' => BackupRuns::STATUS_FAILED,
            'file' => null,
            'bytes' => null,
            'error' => $message,
        ]);
    }

    private static function appVersion(): ?string
    {
        $version = config('anvil.version');

        return is_string($version) && $version !== '' ? $version : null;
    }
}
