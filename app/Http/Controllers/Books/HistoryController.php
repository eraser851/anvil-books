<?php

namespace App\Http\Controllers\Books;

use Anvil\Core\Clock;
use App\History\Group;
use App\History\Lines;
use App\History\Telling;
use App\Http\Books\Problems;
use App\Http\Controllers\Controller;
use App\Http\Sales\ReadingDates;
use App\Ledger\Dates;
use App\Models\HistoryEntry;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Settings > History (mockups/books-0.14: BM393 to BM396, and BM406 on a
 * phone): what was recorded and changed, and one of these opened. The pages
 * only read, and leave no line themselves. Which records make a line is
 * App\History\Lines', and the words are App\History\Kinds'.
 */
class HistoryController extends Controller
{
    /** A kind of change that is not in the list reads as Everything; dates that can't be read are said at their field (422). */
    public function index(Request $request, Lines $lines): Response
    {
        $problems = new Problems;
        $what = $request->query('what');
        $group = is_string($what) ? Group::tryFrom($what) : null;
        $from = self::dateAsked($request, 'from', '"From"', 'h-from', $problems);
        $to = self::dateAsked($request, 'to', '"To"', 'h-to', $problems);

        if ($from !== null && $to !== null && $from > $to) {
            $problems->add('"From" is after "To": '.Dates::words($from).' comes after '.Dates::words($to).'. Choose a first date on or before the last.', 'h-from');
        }

        $asked = $request->query('page');
        $page = $problems->any() ? null : $lines->page($group, $from, $to, is_string($asked) && ctype_digit($asked) ? (int) $asked : 1);

        return response()->view('books.history.index', [
            'group' => $group,
            'from' => $from,
            'to' => $to,
            'page' => $page,
            'told' => $page === null ? [] : (new Telling)->lines($page->lines),
            'problems' => $problems,
            'typed' => ['from' => (string) ReadingDates::typed($request, 'from'), 'to' => (string) ReadingDates::typed($request, 'to')],
        ], $problems->any() ? 422 : 200);
    }

    /** A record that is told inside another has no page of its own: its address leads to that one. */
    public function show(Lines $lines, int $record): Response|RedirectResponse
    {
        $entry = HistoryEntry::query()->findOrFail($record);
        $line = $lines->lineOf($entry);

        if ($line->id !== $entry->id) {
            return redirect()->route('history.show', $line->id);
        }

        return response()->view('books.history.show', ['opened' => (new Telling)->opened($line, $lines->foldedInto($line))]);
    }

    /** One of the two dates, or null when none was given or it can't be read (then said at its field). */
    private static function dateAsked(Request $request, string $name, string $label, string $field, Problems $problems): ?string
    {
        return ReadingDates::typed($request, $name) === null ? null : ReadingDates::one($request, $name, Clock::date(), $label, $field, $problems);
    }
}
