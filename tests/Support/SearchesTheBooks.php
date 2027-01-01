<?php

namespace Tests\Support;

use App\Search\Search;
use App\Search\SearchReading;
use App\Search\SearchResult;
use App\Search\SearchText;

/** Searches as the tests ask for them, and what they found as plain lists. */
trait SearchesTheBooks
{
    protected function search(mixed $typed, ?string $from = null, ?string $to = null, int $page = 1): SearchReading
    {
        return app(Search::class)->for(SearchText::from($typed), $from, $to, $page);
    }

    /** @return list<SearchResult> a page's results, its groups one after the other */
    protected static function resultsOf(SearchReading $reading): array
    {
        return array_merge(...array_column($reading->groups, 'results'), ...[[]]);
    }

    /** @return array<string, string> what a search found on its first page: name => where */
    protected function foundBy(mixed $typed, ?string $from = null, ?string $to = null): array
    {
        $found = [];

        foreach (self::resultsOf($this->search($typed, $from, $to)) as $result) {
            $this->assertArrayNotHasKey($result->name, $found, "{$result->name} is listed once");
            $found[$result->name] = $result->foundIn;
        }

        return $found;
    }

    /** @return array<string, mixed> searches.json, or pages.json */
    protected static function searchFixture(string $file = 'searches'): array
    {
        return json_decode((string) file_get_contents(base_path("tests/Support/LarkspurSearch/{$file}.json")), true, 512, JSON_THROW_ON_ERROR);
    }
}
