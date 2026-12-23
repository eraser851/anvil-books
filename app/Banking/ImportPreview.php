<?php

namespace App\Banking;

/**
 * What an import would do now, for the page to show before the person says so.
 * While something is asked ($read->asks) there are no lines and no counts yet.
 */
final readonly class ImportPreview
{
    /**
     * @param  WaitingFile|null  $file  null for typed lines
     * @param  list<SortedLine>  $lines  every line, in the file's order, with its group
     * @param  ImportCounts  $counts  as the ticks given leave them
     */
    public function __construct(
        public ?WaitingFile $file,
        public ReadStatement $read,
        public array $lines,
        public ImportCounts $counts,
    ) {}

    /** @return list<SortedLine> */
    public function group(LineGroup $group): array
    {
        return array_values(array_filter($this->lines, static fn (SortedLine $line): bool => $line->group === $group));
    }
}
