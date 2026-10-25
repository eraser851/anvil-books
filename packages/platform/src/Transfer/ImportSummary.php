<?php

namespace Anvil\Platform\Transfer;

/**
 * What an import brought in.
 */
final readonly class ImportSummary
{
    /**
     * @param  array<string, int>  $tables  table => number of rows inserted
     * @param  list<string>  $files  the data-folder files that were written (paths inside the ZIP)
     */
    public function __construct(
        public array $tables,
        public array $files,
        public ?string $appVersion,
        public string $createdAt,
        public string $databaseDriver,
    ) {}

    public function rows(): int
    {
        return array_sum($this->tables);
    }
}
