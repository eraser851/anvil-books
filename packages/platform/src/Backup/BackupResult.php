<?php

namespace Anvil\Platform\Backup;

/**
 * What a finished backup run made.
 */
final class BackupResult
{
    /**
     * @param  array<string, int>  $tables  rows per table, as the export counted them
     * @param  list<string>  $deleted  the old backups that retention deleted after this one
     * @param  string|null  $pruneProblem  why retention could not run, when it could not
     */
    public function __construct(
        public readonly string $name,
        public readonly string $path,
        public readonly int $bytes,
        public readonly bool $verified,
        public readonly array $tables,
        public readonly array $deleted,
        public readonly ?string $pruneProblem,
        public readonly BackupHeader $header,
    ) {}

    public function rows(): int
    {
        return array_sum($this->tables);
    }
}
