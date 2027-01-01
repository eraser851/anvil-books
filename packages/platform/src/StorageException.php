<?php

namespace Anvil\Platform;

use RuntimeException;

/**
 * A file in the data folder could not be read, created or replaced.
 *
 * The message is plain language and never contains a value that was being
 * saved, so it is safe to show to a person and to write to a log.
 */
final class StorageException extends RuntimeException
{
    /** The code of one that cannot tell whether it was saved: the database went away while it was finishing. */
    public const MAY_BE_SAVED = 1;

    public function mayBeSaved(): bool
    {
        return $this->getCode() === self::MAY_BE_SAVED;
    }
}
