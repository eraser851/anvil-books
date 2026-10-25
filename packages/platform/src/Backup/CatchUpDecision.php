<?php

namespace Anvil\Platform\Backup;

/**
 * The answer to "is a catch-up backup due?": yes or no, and why, in a plain
 * sentence that is safe to print, show and write to a log.
 */
final class CatchUpDecision
{
    /** A backup is due. */
    public const DUE = 'due';

    /** The daily backup or the catch-up check is switched off. */
    public const OFF = 'off';

    /** No backup key is set, so no backup can be made. The daily run records that; the catch-up stays quiet. */
    public const NO_KEY = 'no-key';

    /** Today's backup time has not come yet. */
    public const TOO_EARLY = 'too-early';

    /** There is a backup from the last few hours, so nothing is missing. */
    public const RECENT = 'recent';

    /** A catch-up was already tried since today's backup time. One attempt for each day. */
    public const TRIED = 'tried';

    public function __construct(
        public readonly string $reason,
        public readonly string $message,
    ) {}

    public function due(): bool
    {
        return $this->reason === self::DUE;
    }
}
