<?php

namespace Tests\Feature\Search;

use App\Search\SearchReading;
use DOMXPath;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\AssertsStrictMarkup;
use Tests\Support\ReplaysLarkspurEstimates;
use Tests\Support\SearchesTheBooks;
use Tests\TestCase;

/**
 * The worked searches (tests/Support/LarkspurSearch): every one of them over
 * the seven Larkspur books as they stand at the end of March 31, 2028, each
 * result of each page with its order, date, amount, state and where it was
 * found; and what the page shows for six of them.
 */
class LarkspurSearchTest extends TestCase
{
    use AssertsStrictMarkup;
    use ReplaysLarkspurEstimates;
    use RunsOnEngines;
    use SearchesTheBooks;

    public function test_every_worked_search_finds_what_was_worked_out_by_hand(): void
    {
        $this->replayLarkspurEstimates();
        $fixture = self::searchFixture();
        $this->travelTo("{$fixture['books_as_of']} 12:00:00");
        $this->assertCount(26, $fixture['searches']);

        foreach ($fixture['searches'] as $case) {
            $ask = fn (int $page): SearchReading => $this->search($case['typed'], $case['from'], $case['to'], $page);
            $what = "search {$case['no']}, \"{$case['typed']}\"";
            $first = $ask(1);
            $found = [];
            $pages = [];

            for ($page = 1; $page <= $first->lastPage; $page++) {
                $reading = $ask($page);
                $this->assertSame([$page, $case['count']], [$reading->page, $reading->count], $what);
                $names = [];

                foreach ($reading->groups as $group) {
                    foreach ($group['results'] as $result) {
                        $names[] = $result->name;
                        $found[] = [$group['group'], $result->name, $result->date, $result->totalMinor, $result->state, $result->foundIn];
                    }
                }

                $pages[] = $names;
            }

            $this->assertSame(array_map(static fn (array $result): array => [$result['group'], $result['name'], $result['date'], $result['amount_minor'], $result['state'], $result['found_in']], $case['results']), $found, $what);
            $this->assertSame($case['pages'], $pages === [[]] ? [] : $pages, $what);
            $this->assertSame($case['contacts'], array_map(static fn (array $contact): array => ['name' => $contact['name'], 'is' => $contact['is']], $first->contacts), $what);
        }

        $this->thePagesShowTheSixOfThem();
    }

    /** The same books, as replaying them takes most of the time. */
    private function thePagesShowTheSixOfThem(): void
    {
        foreach (self::searchFixture('pages')['pages'] as $page) {
            $html = (string) $this->get(route('search', array_filter(['q' => $page['typed'], 'from' => $page['from'], 'to' => $page['to']])))->assertOk()->getContent();
            $this->assertStrictMarkup($html, $page['typed']);
            $xpath = new DOMXPath($this->loadHtml($html));
            $text = static fn (string $path): array => array_map(static fn ($node): string => trim((string) preg_replace('/\s+/u', ' ', $node->textContent)), iterator_to_array($xpath->query($path), false));

            $this->assertSame([$page['says']], $text('//main//*[@role="status"]'), $page['typed']);
            $this->assertSame($page['contacts'], $text('//section[@aria-labelledby="k-contacts"]//li'));
            $this->assertSame(array_column($page['groups'], 'heading'), $text('//section[.//table]//h2'));
            $this->assertSame($page['typed'] === '850' ? ['9 of 14 on this page'] : [], $text('//section//h2/following-sibling::p'), 'only a group that goes on says so');

            foreach ($page['groups'] as $at => $group) {
                $rows = [];

                foreach ($xpath->query('(//table)['.($at + 1).']/tbody/tr') as $tr) {
                    $cells = [];

                    foreach ($xpath->query('td', $tr) as $td) {
                        foreach ($xpath->query('span[@class="why"]', $td) as $why) {
                            $why->textContent = ' | '.$why->textContent;
                        }

                        $cells[] = trim((string) preg_replace('/\s+/u', ' ', $td->textContent));
                    }

                    $rows[] = $cells;
                }

                $this->assertSame($group['rows'], $rows, "{$page['typed']}: {$group['heading']}");
            }
        }
    }
}
