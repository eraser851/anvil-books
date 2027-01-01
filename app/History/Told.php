<?php

namespace App\History;

use App\Models\HistoryEntry;

/** One record in words. */
final readonly class Told
{
    /**
     * @param  string  $title  the heading when it is opened
     * @param  Row|null  $about  what it is about, when the list does not say it
     * @param  list<Row>  $rows  what was recorded or changed
     * @param  bool  $untold  whether something was recorded that has no words here
     */
    public function __construct(
        public HistoryEntry $entry,
        public string $sentence,
        public string $title,
        public ?Row $about,
        public array $rows,
        public bool $untold,
    ) {}

    /** @return list<Row> */
    public function changes(): array
    {
        return array_values(array_filter($this->rows, static fn (Row $row): bool => $row->isChange()));
    }

    /** @return list<Row> */
    public function facts(): array
    {
        return array_values(array_filter($this->rows, static fn (Row $row): bool => ! $row->isChange()));
    }

    /** Whether something was changed and saved without being any different. */
    public function isUnchanged(): bool
    {
        return $this->entry->old_values !== null && $this->entry->new_values !== null && $this->rows === [] && ! $this->untold;
    }
}
