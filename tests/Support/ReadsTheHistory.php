<?php

namespace Tests\Support;

use App\History\Lines;
use App\History\Opened;
use App\History\Telling;
use App\Models\HistoryEntry;
use DOMElement;
use DOMXPath;
use Illuminate\Support\Facades\DB;

/** The history page as the tests read it: its lines, one of them opened, and records written by hand. */
trait ReadsTheHistory
{
    use AssertsStrictMarkup;

    /** @param array<string, mixed> $ask */
    protected function historyPage(array $ask = [], int $status = 200): string
    {
        $html = (string) $this->get('/settings/history'.($ask === [] ? '' : '?'.http_build_query($ask)))->assertStatus($status)->getContent();
        $this->assertStrictMarkup($html, (string) json_encode($ask, JSON_INVALID_UTF8_SUBSTITUTE));

        return $html;
    }

    /** @return list<array{id: int, when: string, what: string, who: string}> the lines of a page */
    protected function linesOn(string $html): array
    {
        $page = new DOMXPath($this->loadHtml($html));
        $lines = [];

        foreach ($page->query('//table[contains(@class, "history-table")]/tbody/tr') as $row) {
            $cells = iterator_to_array($page->query('td', $row), false);
            $link = $page->query('td[2]/a', $row)->item(0);
            $this->assertInstanceOf(DOMElement::class, $link);
            $lines[] = ['id' => (int) basename($link->getAttribute('href')), 'when' => self::spaced($cells[0]->textContent), 'what' => self::spaced($cells[1]->textContent), 'who' => self::spaced($cells[2]->textContent)];
        }

        return $lines;
    }

    protected function opened(HistoryEntry|int $line): Opened
    {
        $line = is_int($line) ? HistoryEntry::query()->findOrFail($line) : $line;

        return (new Telling)->opened($line, app(Lines::class)->foldedInto($line));
    }

    /**
     * A record written by hand, as a writer of this version, an older or a later one might.
     *
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>|null  $after
     */
    protected function recordOf(string $action, string $subject, ?int $id, ?array $before, ?array $after, string $at = '2027-05-10 15:00:00', ?string $batch = null): int
    {
        return DB::table('activity_history')->insertGetId([
            'happened_at' => $at, 'user_id' => auth()->id(), 'action' => $action, 'subject_type' => $subject, 'subject_id' => $id, 'batch' => $batch,
            'old_values' => $before === null ? null : json_encode($before), 'new_values' => $after === null ? null : json_encode($after),
        ]);
    }

    /** @return array<string, mixed> history.json */
    protected static function historyFixture(): array
    {
        return json_decode((string) file_get_contents(base_path('tests/Support/LarkspurHistory/history.json')), true, 512, JSON_THROW_ON_ERROR);
    }

    protected static function spaced(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }
}
