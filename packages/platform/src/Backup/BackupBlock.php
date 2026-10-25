<?php

namespace Anvil\Platform\Backup;

/**
 * A backup file whose header has been read and checked, without the key.
 * Reading it has changed nothing.
 */
final class BackupBlock
{
    public function __construct(
        public readonly string $path,
        public readonly BackupHeader $header,
        /** The magic, the length and the header, exactly as stored: the associated data of the wrapped key. */
        public readonly string $headerBlock,
        /** The wrapped data key (BackupFormat::WRAP_BYTES bytes). */
        public readonly string $wrapped,
        /** Where the payload starts in the file. */
        public readonly int $payloadOffset,
    ) {}
}
