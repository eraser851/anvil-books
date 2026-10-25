<?php

namespace Anvil\Platform\Backup;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Session\Session;

/**
 * Saving a copy of the backup key file: when the app may offer one, and the
 * reminder to the owner until the owner says a copy is saved.
 *
 * A backup can be opened only with its key, and a key kept only beside the
 * backups protects them from someone who has the backups alone, not from losing
 * the computer. So the owner is asked to keep a copy somewhere else. This class
 * decides what is offered; BackupsController does the download, and
 * BackupKeyState remembers what happened.
 *
 * The rules (the conservative defaults):
 *
 *  - Only the key file that this app made (backup.key in the data folder) is
 *    ever offered. A passphrase, or a key file that the environment names, is
 *    the owner's own and is never read back to them.
 *  - The key is never shown on a page, only sent as a file download.
 *  - A copy is sent only right after the key file was made (a one-time grant
 *    held in the signed-in owner's session, good for a quarter of an hour), or
 *    when the owner types the account password with the request.
 */
final class KeyCopy
{
    /** The session key of the one-time grant. */
    private const GRANT = 'backups.key_copy_grant';

    /** How long after the key file was made the grant is good for, in seconds. */
    private const GRANT_SECONDS = 900;

    /** The reminders: no key yet, or a key whose copy is not confirmed. */
    public const REMINDER_NO_KEY = 'no-key';

    public const REMINDER_SAVE_COPY = 'save-copy';

    public function __construct(
        private readonly KeySource $keys,
        private readonly BackupKeyState $state,
    ) {}

    /** The file name a downloaded copy has. */
    public function downloadName(): string
    {
        return 'anvil-'.config('anvil.product').'-backup.key';
    }

    /** The key file that a copy is made of. Fixed: never anything a request names. */
    public function path(): string
    {
        return $this->keys->defaultKeyFilePath();
    }

    /**
     * Whether the secret that seals backups is the key file this app made and
     * can be used, so a copy can be offered.
     */
    public function offerable(): bool
    {
        $status = $this->keys->describe();

        return $status['set']
            && $status['kind'] === 'key file'
            && $status['path'] === $this->keys->defaultKeyFilePath()
            && $status['problem'] === null;
    }

    /**
     * The reminder to show the owner, or null when there is none:
     *
     *  - "no-key": nothing seals backups yet and the daily backup is on, so
     *    none is being made;
     *  - "save-copy": the key file that this app made has no confirmed copy.
     */
    public function reminder(): ?string
    {
        $status = $this->keys->describe();

        if (! $status['set']) {
            return BackupSchedule::enabled() ? self::REMINDER_NO_KEY : null;
        }

        if ($this->offerable() && $this->state->read()['saved_at'] === null) {
            return self::REMINDER_SAVE_COPY;
        }

        return null;
    }

    /**
     * Prove that the file is a key file before it is sent, so a damaged file is
     * not "saved" as a copy. The key is read and let go of at once.
     *
     * @throws BackupException
     */
    public function check(): void
    {
        $key = BackupKeyFile::read($this->path());
        sodium_memzero($key);
    }

    // The one-time grant --------------------------------------------------------------

    /** Allow one download without the password, to this session, for a quarter of an hour. */
    public function grant(Session $session): void
    {
        $session->put(self::GRANT, [
            'made_at' => $this->state->read()['made_at'],
            'until' => CarbonImmutable::now()->getTimestamp() + self::GRANT_SECONDS,
        ]);
    }

    /** Whether this session may download once more without the password. */
    public function hasGrant(Session $session): bool
    {
        $grant = $session->get(self::GRANT);

        if (! is_array($grant) || ! is_int($grant['until'] ?? null)) {
            return false;
        }

        // A grant is for the key file that was made then, and not for a later one.
        return $grant['until'] >= CarbonImmutable::now()->getTimestamp()
            && ($grant['made_at'] ?? null) === $this->state->read()['made_at'];
    }

    /** Use the grant up: true when there was one. */
    public function consumeGrant(Session $session): bool
    {
        $valid = $this->hasGrant($session);
        $session->forget(self::GRANT);

        return $valid;
    }
}
