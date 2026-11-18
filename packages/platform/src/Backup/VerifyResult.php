<?php

namespace Anvil\Platform\Backup;

/**
 * What a verified backup holds. Nothing was restored or changed.
 */
final class VerifyResult
{
    /**
     * @param  array<string, int>  $tables  rows per table
     * @param  list<string>  $files  the files the archive holds besides the manifest
     * @param  bool  $sameVersion  whether the backup was made by the version that is running now (only then can it be restored here)
     * @param  array<string, int>  $storedFiles  store name => how many stored files the archive holds, each checked against its checksum
     */
    public function __construct(
        public readonly BackupHeader $header,
        public readonly array $tables,
        public readonly array $files,
        public readonly bool $sameVersion,
        public readonly array $storedFiles = [],
    ) {}

    public function rows(): int
    {
        return array_sum($this->tables);
    }
}
