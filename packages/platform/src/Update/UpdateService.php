<?php

namespace Anvil\Platform\Update;

use Anvil\Core\Product;
use Anvil\Core\ReleaseFile;
use Anvil\Platform\Backup\BackupBusyException;
use Anvil\Platform\Backup\BackupException;
use Anvil\Platform\Backup\BackupFormat;
use Anvil\Platform\Backup\BackupResult;
use Anvil\Platform\Backup\BackupService;
use Anvil\Platform\Backup\KeySource;
use Anvil\Platform\DataDirectory;
use Anvil\Platform\InstallState;
use Anvil\Platform\Transfer\TransferException;
use Illuminate\Support\Facades\Log;

/**
 * Installing an update from a package someone downloaded. The PHP half: it
 * checks the package and the install, unpacks the new version beside the program
 * folder, makes the backup before the update and records how it ended. The other
 * half, which has to run while the app is stopped, is the update helper in the
 * launchers (packages/platform/desktop): it stops the scheduler and the server, calls
 * backup() with the old program, swaps the program folders, starts the new
 * version, and puts the old one back if it does not answer. docs/updates.md has
 * the whole sequence.
 *
 * prepare() refuses, and changes nothing, when:
 *
 *  - the computer is one the desktop app is not built for, or this is not the
 *    desktop app (no program folder is known);
 *  - this install does not know its own version, or setup has not finished;
 *  - the program folder is not the one this version runs from (its
 *    app/RELEASE.json names another version), holds the data folder, is inside
 *    it, or its parent folder cannot be written to;
 *  - no backup key is set, or it cannot be used: the update makes a backup first
 *    and there must be a way to open it;
 *  - another update is being put in place;
 *  - the package is not signed by a trusted key, its files are not exactly the
 *    signed list, it is for another product, platform or processor, it is the
 *    same version or older (a downgrade), or it lacks a file every version has;
 *  - the disk beside the program folder does not have room for it.
 *
 * Then it unpacks the package into the program folder's sibling "<name>.next",
 * checking every byte against the signed list as it goes, and records the update
 * as "prepared". Nothing in the program folder or the data folder has changed
 * at that point: a prepared update can be thrown away with discard().
 *
 * The data folder (database, settings, keys, uploads, backups) is never inside
 * the program folder (prepare() refuses that layout), so swapping program folders
 * never touches it.
 */
final class UpdateService
{
    /** What the helper's reason codes mean, for the page and the record. */
    public const REASONS = [
        'stop-failed' => 'The app could not be stopped to swap the program files.',
        'busy' => 'A backup or restore was running, so the update did not start. Try again in a minute.',
        'backup-failed' => 'The backup before the update could not be made.',
        'swap-failed' => 'The program folder could not be swapped. Something has a file or a window open in it (a command prompt opened in that folder, for example); close it and try again.',
        'start-failed' => 'The new version did not start, or did not finish updating the database.',
        'health-failed' => 'The new version started but did not answer its health check.',
        'version-mismatch' => 'The new version started but did not report the version it was meant to be.',
        'restore-failed' => 'Putting the :data back from the backup before the update did not work.',
        'folder-failed' => 'The old program folder could not be put back.',
        'interrupted' => 'The update was interrupted.',
    ];

    public function __construct(
        private readonly UpdateState $state,
        private readonly TrustedKeys $keys,
        private readonly UpdateTarget $target,
        private readonly InstallState $install,
        private readonly KeySource $backupKeys,
        private readonly BackupService $backups,
        private readonly UpdateHelper $helper,
    ) {}

    /** This install's version, or null when it does not know it (no RELEASE.json, or not a version number). */
    public function currentVersion(): ?ReleaseVersion
    {
        $version = config('anvil.version');

        return is_string($version) ? ReleaseVersion::parse($version) : null;
    }

    /** The program folder the launchers named (ANVIL_INSTALL_DIR), or null when this is not the desktop app. */
    public function configuredInstallDir(): ?string
    {
        $folder = config('anvil.update.install_dir');

        return is_string($folder) && trim($folder) !== '' ? rtrim(trim($folder), '/\\') : null;
    }

    /**
     * Check a package without changing anything: is it genuine, whole, for this
     * computer, and newer than this install? Returns its manifest and the key it
     * was signed with.
     *
     * @return array{manifest: UpdateManifest, key_id: string, from: string|null}
     *
     * @throws UpdateException
     */
    public function check(string $package): array
    {
        $opened = $this->open($package);

        try {
            $current = $this->currentVersion();
            $this->requireSuitable($opened, $current, requireNewer: $current !== null);

            return ['manifest' => $opened->manifest, 'key_id' => $opened->keyId, 'from' => $current?->text];
        } finally {
            $opened->close();
        }
    }

    /**
     * Check everything, unpack the new version beside the program folder, and
     * record the update as prepared. See the class comment for what is refused.
     *
     * @param  string|null  $installDir  the program folder; null for the one the launchers named
     * @param  string|null  $packageName  the name to record (an upload has a temporary name of its own)
     * @return array<string, string|null> the record
     *
     * @throws UpdateException
     */
    public function prepare(string $package, ?string $installDir = null, ?string $packageName = null): array
    {
        $current = $this->requireUpdatableInstall();
        $installDir = $this->requireInstallDir($installDir ?? $this->configuredInstallDir(), $current);
        $this->requireBackupKey();

        if ($this->state->isApplying()) {
            throw new UpdateException('An update is being put in place right now. Wait for it to finish.');
        }

        $opened = $this->open($package);

        try {
            $this->requireSuitable($opened, $current, requireNewer: true);

            $staging = $installDir.UpdateFormat::STAGING_SUFFIX;
            $needed = (int) ($opened->manifest->totalBytes() * 1.1) + 64 * 1048576;
            $free = Folders::freeBytes(dirname($installDir));

            if ($free !== null && $free < $needed) {
                throw new UpdateException(sprintf('The disk that holds the program folder does not have room for the new version (it needs about %s free). Nothing was changed.', BackupFormat::size($needed)));
            }

            $this->clearStaging($staging);
            $opened->extractTo($staging);
        } finally {
            $opened->close();
        }

        $record = [
            'state' => UpdateState::PREPARED,
            'from' => $current->text,
            'to' => $opened->manifest->version,
            'install_dir' => $installDir,
            'staging_dir' => $staging,
            'previous_dir' => $installDir.UpdateFormat::PREVIOUS_SUFFIX,
            'package' => self::safeName($packageName ?? basename($package)),
            'key_id' => $opened->keyId,
            'prepared_at' => UpdateState::now(),
        ];

        try {
            $this->state->write($record);
        } catch (UpdateException $exception) {
            Folders::removeTree($staging);

            throw $exception;
        }

        Log::info('An update was prepared.', ['event' => 'update.prepared', 'from' => $current->text, 'to' => $opened->manifest->version, 'key' => $opened->keyId]);

        return $this->state->read() ?? $record;
    }

    /**
     * The prepared update, checked again: it is still for this version and this
     * program folder, and the unpacked new version is still there. This is what
     * the helper asks before it stops anything.
     *
     * @return array<string, string|null>
     *
     * @throws UpdateException
     */
    public function ready(): array
    {
        $record = $this->state->read();

        if ($record === null || $record['state'] !== UpdateState::PREPARED) {
            throw new UpdateException('No update is prepared. Choose a package first.');
        }

        $current = $this->currentVersion();

        if ($current === null || $record['from'] !== $current->text) {
            throw new UpdateException('The prepared update was made for another version of this install. Discard it and prepare it again.');
        }

        $staging = $this->foldersOf($record)['staging'];
        $release = $staging.DIRECTORY_SEPARATOR.'app'.DIRECTORY_SEPARATOR.'RELEASE.json';

        if (! is_dir($staging) || self::versionIn($release) !== $record['to']) {
            throw new UpdateException('The unpacked new version is missing or has changed. Discard the prepared update and prepare it again.');
        }

        return $record;
    }

    /**
     * The backup before the update, made by the old version while the app is
     * stopped (the helper runs this). It is a normal encrypted backup, recorded
     * as "update" in the run log, never pruned by this run, and kept by later
     * clean-ups until the next update (see Retention). It needs the prepared
     * update, so a backup is never made for an update that cannot go ahead.
     *
     * @throws UpdateException
     */
    public function backup(): BackupResult
    {
        $this->ready();

        try {
            $result = $this->backups->backup('update', prune: false);
        } catch (BackupBusyException $exception) {
            throw new UpdateBusyException($exception->getMessage());
        } catch (BackupException|TransferException $exception) {
            throw new UpdateException('The backup before the update could not be made: '.$exception->getMessage());
        }

        $this->state->update([
            'state' => UpdateState::BACKED_UP,
            'backup_file' => $result->name,
            'backup_path' => $result->path,
            'backed_up_at' => UpdateState::now(),
        ]);

        return $result;
    }

    /**
     * Record how the update ended, as the helper reports it.
     *
     * @param  string  $outcome  one of UpdateState::OUTCOMES
     * @param  string|null  $reason  a key of REASONS
     * @return array<string, string|null>
     *
     * @throws UpdateException
     */
    public function finish(string $outcome, ?string $reason = null): array
    {
        if (! in_array($outcome, UpdateState::OUTCOMES, true)) {
            throw new UpdateException('"'.$outcome.'" is not how an update can end. Use one of: '.implode(', ', UpdateState::OUTCOMES).'.');
        }

        if ($reason !== null && ! isset(self::REASONS[$reason])) {
            throw new UpdateException('"'.$reason.'" is not a reason this version knows.');
        }

        $record = $this->state->read() ?? throw new UpdateException('There is no update to finish.');

        $record = $this->state->update([
            'state' => $outcome,
            'finished_at' => UpdateState::now(),
            'reason' => $reason,
            'message' => $this->outcomeMessage($outcome, $reason, $record),
        ]);

        Log::info('An update ended.', ['event' => 'update.finished', 'outcome' => $outcome, 'reason' => $reason, 'from' => $record['from'], 'to' => $record['to']]);

        return $record;
    }

    /**
     * Where a recorded update's folders are: the unpacked new version and the old
     * program folder. They are worked out here from the program folder the record
     * is for ("<folder>.next" and "<folder>.previous"), which is the only place
     * prepare() ever puts them. The record's own "staging_dir" and "previous_dir"
     * are only compared with them: update.json is a file in the data folder, and a
     * path read from a file must never decide which folder is used, moved or
     * deleted. A record that names any other folder (or none) is refused.
     *
     * @param  array<string, string|null>  $record
     * @return array{staging: string, previous: string}
     *
     * @throws UpdateException
     */
    private function foldersOf(array $record): array
    {
        $install = rtrim(trim((string) $record['install_dir']), '/\\');

        $folders = [
            'staging' => $install.UpdateFormat::STAGING_SUFFIX,
            'previous' => $install.UpdateFormat::PREVIOUS_SUFFIX,
        ];

        foreach (['staging' => 'staging_dir', 'previous' => 'previous_dir'] as $which => $field) {
            $named = trim((string) $record[$field]);

            if ($install === '' || $named === '' || ! self::samePath($named, $folders[$which])) {
                throw new UpdateException('The record of the prepared update names a folder that is not this program folder\'s own, so it was not used and nothing was changed. Prepare the update again.');
            }
        }

        return $folders;
    }

    /**
     * Throw a prepared update away: the unpacked new version is removed. Only a
     * prepared update can be, never one being put in place.
     *
     * @throws UpdateException
     */
    public function discard(): void
    {
        $record = $this->state->read();

        if ($record === null || $record['state'] !== UpdateState::PREPARED) {
            throw new UpdateException('No update is prepared, so there is nothing to discard.');
        }

        if ($this->state->isApplying()) {
            throw new UpdateException('The update is being put in place right now, so it cannot be discarded.');
        }

        // The folder to remove is worked out from the program folder, never taken from the record.
        $staging = $this->foldersOf($record)['staging'];

        if (is_dir($staging) && ! Folders::removeTree($staging)) {
            throw new UpdateException('The unpacked new version could not be removed ('.$staging.'). Remove that folder by hand.');
        }

        $this->state->update(['state' => UpdateState::DISCARDED, 'finished_at' => UpdateState::now(), 'reason' => null, 'message' => 'The prepared update was discarded. Nothing was changed.']);
    }

    /**
     * Start the helper that puts the prepared update in place (the Updates
     * page's "Install now"). The app stops shortly after this returns.
     *
     * @throws UpdateException
     */
    public function startHelper(): void
    {
        $record = $this->ready();
        $installDir = $this->configuredInstallDir();

        if ($installDir === null || ! self::samePath($installDir, (string) $record['install_dir'])) {
            throw new UpdateException('This update was prepared for another program folder. Discard it and prepare it again.');
        }

        if ($this->state->isApplying()) {
            throw new UpdateException('The update is being put in place already.');
        }

        $port = config('anvil.update.port');
        $port = is_numeric($port) && (int) $port >= 1 && (int) $port <= 65535 ? (int) $port : null;

        $this->helper->start((string) $this->target->platform, $installDir, $port, DataDirectory::path());
    }

    /** @return array<string, string|null>|null */
    public function status(): ?array
    {
        return $this->state->read();
    }

    /**
     * Why updates cannot be installed here at all, or null when they can be tried.
     */
    public function unavailableReason(): ?string
    {
        if (! $this->target->isSupported()) {
            return 'The desktop app is not built for this computer ('.$this->target->label().').';
        }

        if ($this->configuredInstallDir() === null) {
            return 'Updates are installed by the desktop app\'s launcher, and this is not the desktop app (no program folder is known). On a web host, install a new version by hand for now: see docs/updates.md.';
        }

        if ($this->currentVersion() === null) {
            return 'This install does not know its own version (its app folder has no RELEASE.json), so it cannot tell whether a package is newer.';
        }

        if ($this->keys->all() === []) {
            return 'This copy of the app holds no key to check an update package with, so it cannot install any update.';
        }

        return null;
    }

    /**
     * @throws UpdateException
     */
    private function open(string $package): UpdatePackage
    {
        $missing = BackupFormat::missingRequirement();

        if ($missing !== null) {
            throw new UpdateException($missing);
        }

        return UpdatePackage::open($package, $this->keys->all());
    }

    /**
     * @throws UpdateException
     */
    private function requireSuitable(UpdatePackage $package, ?ReleaseVersion $current, bool $requireNewer): void
    {
        $manifest = $package->manifest;

        if ($manifest->product !== (string) config('anvil.product')) {
            throw new UpdateException('This package is for another product, so it was not installed.');
        }

        if ($manifest->platform !== $this->target->platform || $manifest->arch !== $this->target->arch) {
            throw new UpdateException(sprintf('This package is for %s %s, and this computer is %s. Download the package for this computer.', $manifest->platform, $manifest->arch, $this->target->label()));
        }

        foreach ([...UpdateFormat::REQUIRED_FILES, ...UpdateFormat::platformFiles($manifest->platform)] as $required) {
            if ($manifest->file($required) === null) {
                throw new UpdateException('The package lacks "'.$required.'", which every version has, so it was not installed.');
            }
        }

        // The app inside must say it is the version the signed list says, or the launcher would record the wrong one.
        $release = json_decode($package->readListed('app/RELEASE.json', 4096), true);

        if (! is_array($release) || ($release['version'] ?? null) !== $manifest->version) {
            throw new UpdateException('The app inside the package does not say it is version '.$manifest->version.', as the package\'s list does, so it was not installed.');
        }

        if ($requireNewer && $current !== null) {
            $new = ReleaseVersion::parse($manifest->version);
            $order = $new?->compare($current) ?? 0;

            if ($order === 0) {
                throw new UpdateException(sprintf('This install is already version %s, so there is nothing to install.', $current->text));
            }

            if ($order < 0) {
                throw new UpdateException(sprintf('The package is version %s, older than this install (%s). Going back to an older version is not done by an update: restore a backup made by that version into an install of it.', $manifest->version, $current->text));
            }
        }
    }

    /**
     * @throws UpdateException
     */
    private function requireUpdatableInstall(): ReleaseVersion
    {
        if (! $this->target->isSupported()) {
            throw new UpdateException('The desktop app is not built for this computer ('.$this->target->label().'). Nothing was changed.');
        }

        $current = $this->currentVersion() ?? throw new UpdateException('This install does not know its own version (its app folder has no RELEASE.json), so it cannot tell whether a package is newer. Nothing was changed.');

        if (! $this->install->isInstalled()) {
            throw new UpdateException('Setup has not finished, so there is nothing to keep: install the new version by unpacking it instead. Nothing was changed.');
        }

        return $current;
    }

    /**
     * @throws UpdateException
     */
    private function requireInstallDir(?string $folder, ReleaseVersion $current): string
    {
        if ($folder === null || trim($folder) === '') {
            throw new UpdateException('No program folder is known. Run the update from the desktop app\'s launcher, or give the folder with --install-dir. Nothing was changed.');
        }

        $real = realpath($folder);

        if ($real === false || ! is_dir($real) || ! Folders::isSafeToRemove($real)) {
            throw new UpdateException('The program folder "'.$folder.'" is not a folder this update can replace. Nothing was changed.');
        }

        if (self::versionIn($real.DIRECTORY_SEPARATOR.'app'.DIRECTORY_SEPARATOR.'RELEASE.json') !== $current->text) {
            throw new UpdateException('The program folder "'.$real.'" does not hold this version ('.$current->text.'), so it is not the one to replace. Nothing was changed.');
        }

        $data = realpath(DataDirectory::path());

        if ($data !== false && (self::inside($data, $real) || self::inside($real, $data))) {
            throw new UpdateException('The data folder and the program folder are inside each other, so swapping the program would touch your data. Move the program folder elsewhere first. Nothing was changed.');
        }

        // Only a folder that came from a package is swapped whole: never a shared folder such as ~/.local/bin.
        if (! is_file($real.DIRECTORY_SEPARATOR.UpdateFormat::MANIFEST)) {
            throw new UpdateException('The program folder "'.$real.'" did not come from an update package (it has no '.UpdateFormat::MANIFEST.'), so the updater does not replace it. Install the new version by hand. Nothing was changed.');
        }

        if (! is_writable(dirname($real))) {
            throw new UpdateException('The folder that holds the program folder ("'.dirname($real).'") cannot be written to, and the update puts the new version beside the old one there. Nothing was changed.');
        }

        return $real;
    }

    /**
     * @throws UpdateException
     */
    private function requireBackupKey(): void
    {
        $missing = BackupFormat::missingRequirement();

        if ($missing !== null) {
            throw new UpdateException($missing.' An update makes a backup first, so nothing was changed.');
        }

        $key = $this->backupKeys->describe();

        if (! $key['set']) {
            throw new UpdateException('No backup key is set. An update makes a backup first, and a backup needs a key: open Settings > Backups and choose "Create a key file" (or run the launcher with "-Artisan anvil:backup:key" on Windows, "--artisan anvil:backup:key" on Linux), save a copy of it somewhere else, then try again. Nothing was changed.');
        }

        if ($key['problem'] !== null) {
            throw new UpdateException('The backup key cannot be used ('.$key['problem'].'). An update makes a backup first, so nothing was changed.');
        }
    }

    /**
     * A leftover "<name>.next" from an earlier try is removed, but only when it
     * is ours (it holds a package manifest, or nothing at all).
     *
     * @throws UpdateException
     */
    private function clearStaging(string $staging): void
    {
        clearstatcache();

        if (! file_exists($staging)) {
            return;
        }

        $ours = is_dir($staging) && (is_file($staging.DIRECTORY_SEPARATOR.UpdateFormat::MANIFEST) || (@scandir($staging) ?: []) === ['.', '..']);

        if (! $ours || ! Folders::removeTree($staging)) {
            throw new UpdateException('Something is already at "'.$staging.'", where the new version goes. Move it away, then try again. Nothing was changed.');
        }
    }

    /** @param  array<string, string|null>  $record */
    private function outcomeMessage(string $outcome, ?string $reason, array $record): string
    {
        $why = $reason === null ? '' : ' '.str_replace(':data', Product::word('data'), self::REASONS[$reason]);
        $backup = $record['backup_file'] === null ? '' : ' The backup made just before the update is '.$record['backup_file'].'.';

        return match ($outcome) {
            UpdateState::INSTALLED => sprintf('Updated from %s to %s. The old program folder was kept as %s.%s', $record['from'], $record['to'], (string) $record['previous_dir'], $backup),
            UpdateState::NOT_INSTALLED => sprintf('The update to %s was not installed.%s Nothing was changed: version %s is still in use.', $record['to'], $why, $record['from']),
            UpdateState::ROLLED_BACK => sprintf('The update to %s did not work.%s Version %s was put back, and your %s were restored from the backup made just before the update%s. The new version\'s files were kept as %s, and its database in the update folder of the data folder, in case they are needed to find out what went wrong.', $record['to'], $why, $record['from'], Product::word('data'), $record['backup_file'] === null ? '' : ' ('.$record['backup_file'].')', (string) $record['install_dir'].UpdateFormat::FAILED_SUFFIX),
            default => sprintf('The update to %s did not work, and putting version %s back did not finish either.%s Your %s are in the backup made just before the update%s. See docs/updates.md, "If an update cannot be undone", before doing anything else.', $record['to'], $record['from'], $why, Product::word('data'), $record['backup_path'] === null ? '' : ' ('.$record['backup_path'].')'),
        };
    }

    /** The version in a RELEASE.json file, or null. */
    private static function versionIn(string $file): ?string
    {
        return ReleaseFile::version($file);
    }

    /** Whether $child is $parent or inside it. */
    private static function inside(string $child, string $parent): bool
    {
        $child = self::comparable($child);
        $parent = self::comparable($parent);

        return $child === $parent || str_starts_with($child, rtrim($parent, '/').'/');
    }

    private static function samePath(string $a, string $b): bool
    {
        $realA = realpath($a);
        $realB = realpath($b);

        return self::comparable($realA === false ? $a : $realA) === self::comparable($realB === false ? $b : $realB);
    }

    private static function comparable(string $path): string
    {
        $path = rtrim(str_replace('\\', '/', $path), '/');

        return PHP_OS_FAMILY === 'Windows' ? strtolower($path) : $path;
    }

    /** A package name fit to show: its last part, at most 120 characters of printable text. */
    private static function safeName(string $name): string
    {
        $name = (string) preg_replace('/[^\x20-\x7E]/', '', basename(str_replace('\\', '/', $name)));

        return $name === '' ? 'package.zip' : mb_substr($name, 0, 120);
    }
}
