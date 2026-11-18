<?php

namespace Anvil\Platform\Transfer;

/**
 * What an export made: where the file is and what is in it.
 */
final readonly class ExportSummary
{
    /**
     * @param  array<string, int>  $tables  table => number of rows, in the order of the manifest
     * @param  list<string>  $files  the data-folder files that went in (paths inside the ZIP)
     * @param  array<string, int>  $storedFiles  store name => how many of its stored files went in
     */
    public function __construct(
        public string $path,
        public int $bytes,
        public array $tables,
        public array $files,
        public string $fingerprint,
        public array $storedFiles = [],
    ) {}

    public function rows(): int
    {
        return array_sum($this->tables);
    }
}
