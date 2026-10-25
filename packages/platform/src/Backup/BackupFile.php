<?php

namespace Anvil\Platform\Backup;

use Carbon\CarbonImmutable;

/**
 * One backup in the backups folder, described by its name (which carries the
 * time it was made, in UTC), its size and where it is. Reading the name opens
 * nothing: a header is read only when a backup is verified or restored.
 */
final class BackupFile
{
    public function __construct(
        public readonly string $name,
        public readonly string $path,
        public readonly int $bytes,
        public readonly CarbonImmutable $time,
        public readonly int $serial,
    ) {}
}
