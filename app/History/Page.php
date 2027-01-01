<?php

namespace App\History;

use App\Models\HistoryEntry;
use Illuminate\Support\Collection;

/** The lines of one page of the history. */
final readonly class Page
{
    /**
     * @param  Collection<int, HistoryEntry>  $lines
     * @param  int|null  $count  how many there are in all, or null when nothing was filtered and they were not counted
     */
    public function __construct(public Collection $lines, public int $number, public bool $hasOlder, public ?int $count) {}

    public function first(): int
    {
        return ($this->number - 1) * Lines::PER_PAGE + 1;
    }

    public function last(): int
    {
        return $this->first() + max(0, $this->lines->count() - 1);
    }
}
