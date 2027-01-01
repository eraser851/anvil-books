<?php

namespace App\Http\Controllers\Books;

use Anvil\Core\Clock;
use App\Http\Books\Problems;
use App\Http\Controllers\Controller;
use App\Http\Sales\ReadingDates;
use App\Ledger\Dates;
use App\Search\Search;
use App\Search\SearchText;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Search (mockups/books-0.14: BM387 to BM392, and BM405 on a phone): one box,
 * two optional dates and what was found. What is found is App\Search\Search's.
 * What was typed is in the address of the page and nowhere else: it is not
 * logged and leaves no line in the history.
 */
class SearchController extends Controller
{
    /** With nothing typed the page is its box only. What can't be searched for is said at its field (422). */
    public function __invoke(Request $request, Search $search): Response
    {
        $text = SearchText::from($request->query('q'));
        $problems = new Problems;
        $from = $to = null;

        if ($text->isTooLong()) {
            $problems->add('That is longer than '.SearchText::LIMIT.' characters. The first '.SearchText::LIMIT.' are in the box. Search for fewer words.', 's-q');
        } elseif (! $text->isEmpty()) {
            $from = self::dateAsked($request, 'from', '"From"', 's-from', $problems);
            $to = self::dateAsked($request, 'to', '"To"', 's-to', $problems);

            if ($from !== null && $to !== null && $from > $to) {
                $problems->add('"From" is after "To": '.Dates::words($from).' comes after '.Dates::words($to).'. Choose a first date on or before the last.', 's-from');
            }
        }

        $page = $request->query('page');

        return response()->view('books.search', [
            'text' => $text,
            'found' => $text->isEmpty() || $problems->any() ? null : $search->for($text, $from, $to, is_string($page) && ctype_digit($page) ? (int) $page : 1),
            'problems' => $problems,
            'typed' => ['from' => (string) ReadingDates::typed($request, 'from'), 'to' => (string) ReadingDates::typed($request, 'to')],
        ], $problems->any() ? 422 : 200);
    }

    /** One of the two dates, or null when none was given or it can't be read (then said at its field). */
    private static function dateAsked(Request $request, string $name, string $label, string $field, Problems $problems): ?string
    {
        return ReadingDates::typed($request, $name) === null ? null : ReadingDates::one($request, $name, Clock::date(), $label, $field, $problems);
    }
}
