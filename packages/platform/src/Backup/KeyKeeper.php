<?php

namespace Anvil\Platform\Backup;

use Illuminate\Support\Facades\Log;

/**
 * Keeping the key file that opened a backup, as the backup key of the install
 * that was just restored from it ("keep this key for future backups").
 *
 * A restore does not bring a key back: the key never travels with the backups,
 * so the install it lands in starts with none, no backup is made until the owner
 * makes one, and the owner then holds two keys, the old one for the old backups
 * and a new one. A person who restores with a key file on a new computer usually
 * wants to go on with the same key, and this is the choice to say so. It is
 * offered on the setup wizard's restore page and as --keep-key on
 * "anvil:backup:restore". It is never on by default (see below).
 *
 * The rules, which are the conservative ones:
 *
 *  - It is off unless asked for, on both doors. Putting a secret on a disk is a
 *    thing the person should choose, the way the app never makes a key silently
 *    (see KeySource). A person who restores a backup from a key kept on a USB
 *    stick may not want it copied onto this disk.
 *  - Only a key file is ever kept, never a passphrase. A passphrase would have to
 *    be written out as a file in the clear, which is a new place for a secret that
 *    is otherwise held only for the moment it is used. A person who wants to back
 *    up with a passphrase sets ANVIL_BACKUP_PASSPHRASE (or the _FILE setting)
 *    themselves, which is the explicit choice.
 *  - It is written only where the app's own key file goes (backup.key in the data
 *    folder), with the protections of a key the app made: private to its owner
 *    (mode 0600 where the platform has modes), written whole in one step, and never
 *    replacing a file. The file is the lines this app writes for its own keys, not
 *    a copy of the uploaded file, so nothing else in that file is carried over.
 *  - It is refused, before anything is restored, when this install already has a
 *    key (named by the environment or already in the data folder): the key that is
 *    set stays, and nothing is changed.
 *  - It is recorded: backup-key.json notes the time it was kept and starts without
 *    a confirmed copy, so the owner is reminded to save one, like for a key made
 *    here; and the application log notes it, without the key.
 *
 * The key is read from the file, written out again in this app's format and
 * let go of; it is never put in a message, a log or a session.
 */
final class KeyKeeper
{
    public function __construct(
        private readonly KeySource $keys,
        private readonly BackupKeyState $state,
    ) {}

    /**
     * Why a key file cannot be kept by this install, or null when it can: a plain
     * sentence with no path in it, safe to show on a page.
     */
    public function refusal(): ?string
    {
        $status = $this->keys->describe();

        if ($status['set']) {
            return 'This install already has a backup key ('.lcfirst((string) $status['label']).'), so the key file was not kept and nothing was changed.';
        }

        if (! $status['canCreate']) {
            return 'There is already a file where the backup key goes, so the key file was not kept and the file was not replaced.';
        }

        return null;
    }

    /** The sentence for asking to keep a passphrase. It is never stored. */
    public static function passphraseRefusal(): string
    {
        return 'Only a key file can be kept. A passphrase is never stored by this app, so the box to keep the key does not apply to it. Restore without it, then set ANVIL_BACKUP_PASSPHRASE or ANVIL_BACKUP_PASSPHRASE_FILE yourself if you want to go on with a passphrase.';
    }

    /**
     * Put the key in the key file at $path where this install's backup key goes,
     * and record it. Call it after the restore has worked, with the key file that
     * opened the backup.
     *
     * @throws BackupException the file is not a key file, this install already has a key, or the key file could not be written
     */
    public function keep(string $path): void
    {
        $refusal = $this->refusal();

        if ($refusal !== null) {
            throw new BackupException($refusal);
        }

        $key = BackupKeyFile::read($path);

        try {
            $made = BackupKeyFile::createFrom($this->keys->defaultKeyFilePath(), $key);
        } finally {
            sodium_memzero($key);
        }

        if (! $made) {
            throw new BackupException('There is already a file where the backup key goes, so the key file was not kept and the file was not replaced.');
        }

        // Not being able to write this note is no reason to say the key was not kept: it is in place and works.
        $this->state->noteKept();

        // The application's record of what was done, until the audit trail exists. Never the key.
        Log::info('A backup key file was kept after a restore.', ['event' => 'backup.key.kept']);
    }
}
