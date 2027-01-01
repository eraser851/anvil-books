<?php

namespace App\Search;

/** What one search found (Search): the contacts, how many results there are, and one page of them. */
final readonly class SearchReading
{
    /**
     * @param  list<array{id: int, name: string, is: string}>  $contacts  "is": what the contact is, such as "customer and vendor"; on page 1 only
     * @param  int  $count  the results on every page; contacts are counted apart
     * @param  list<array{group: string, count: int, results: list<SearchResult>}>  $groups  of this page; "count" is the group's on every page
     */
    public function __construct(
        public SearchText $text,
        public ?string $from,
        public ?string $to,
        public array $contacts,
        public int $contactCount,
        public int $count,
        public array $groups,
        public int $page,
        public int $lastPage,
    ) {}

    /** The place of the page's first result among all of them, counted from 1; 0 when there is none. */
    public function first(): int
    {
        return $this->count === 0 ? 0 : ($this->page - 1) * Search::PER_PAGE + 1;
    }

    public function last(): int
    {
        return min($this->count, $this->page * Search::PER_PAGE);
    }
}
