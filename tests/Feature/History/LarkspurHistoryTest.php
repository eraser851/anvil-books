<?php

namespace Tests\Feature\History;

use Anvil\Platform\Password\SetPassword;
use App\History\Action;
use App\History\Group;
use App\History\Lines;
use App\History\Row;
use App\Models\HistoryEntry;
use App\Models\User;
use Carbon\CarbonImmutable;
use DOMXPath;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\ReadsTheHistory;
use Tests\Support\ReplaysLarkspurEstimates;
use Tests\TestCase;

/**
 * The history of the seven Larkspur books: the 10 lines worked out by hand
 * (tests/Support/LarkspurHistory), and what must hold for every record of
 * them. The books are replayed once, as that takes most of the time.
 */
class LarkspurHistoryTest extends TestCase
{
    use ReadsTheHistory;
    use ReplaysLarkspurEstimates;
    use RunsOnEngines;

    public function test_the_history_of_the_seven_books(): void
    {
        $this->replayLarkspurEstimates();
        $owner = User::query()->findOrFail(auth()->id());
        $owner->forceFill(['name' => 'Odile Brandt'])->save();
        $fixture = self::historyFixture();

        // The one event the books have none of: the owner's password, reset from the menu item.
        $this->travelTo('2028-03-29 09:14:00');
        $this->assertTrue(app(SetPassword::class)->reset($owner->id, 'tuning forks at dawn', SetPassword::FROM_THE_MENU));
        $this->travelTo("{$fixture['books_as_of']} 12:00:00");
        $this->actingAs($owner->fresh());

        $lines = $this->everyPageHolds25AndTheyAreAllTheLines();
        $this->theTenLinesAreAsWorkedOut($fixture['history'], $lines);
        $this->everyRecordIsToldInOneLine($lines);
        $this->everyLineStandsInOneGroup($lines);
        $this->nothingIsLeftUntoldOrLeaks($lines);
    }

    /** @return list<array{id: int, when: string, what: string, who: string}> */
    private function everyPageHolds25AndTheyAreAllTheLines(): array
    {
        $lines = [];

        for ($number = 1; ; $number++) {
            $html = $this->historyPage($number === 1 ? [] : ['page' => $number]);
            $on = $this->linesOn($html);
            $lines = [...$lines, ...$on];
            $older = str_contains($html, '>Older changes</a>');
            $this->assertStringContainsString(sprintf('Changes %d to %d', count($lines) - count($on) + 1, count($lines)), $html);

            if (! $older) {
                break;
            }

            $this->assertCount(Lines::PER_PAGE, $on, "page {$number}");
        }

        $this->assertSame(array_unique(array_column($lines, 'id')), array_column($lines, 'id'), 'no line is on two pages');
        $this->assertSame((new Lines)->lines()->count(), count($lines));
        $this->assertSame((new Lines)->lines()->orderByDesc('h.happened_at')->orderByDesc('h.id')->pluck('h.id')->all(), array_column($lines, 'id'));
        $this->assertSame($lines[array_key_last($lines)], $this->linesOn($this->historyPage(['page' => 9999]))[count($on) - 1], 'past the end is the last page');

        return $lines;
    }

    /**
     * @param  list<array<string, mixed>>  $worked
     * @param  list<array{id: int, when: string, what: string, who: string}>  $lines
     */
    private function theTenLinesAreAsWorkedOut(array $worked, array $lines): void
    {
        $this->assertCount(10, $worked);

        foreach ($worked as $case) {
            $what = "line {$case['no']}, \"{$case['sentence']}\"";
            $day = CarbonImmutable::parse($case['date'])->format('M j, Y');
            $found = array_values(array_filter($lines, static fn (array $line): bool => $line['what'] === $case['sentence'] && str_starts_with($line['when'], "{$day}, ")));
            $this->assertCount(1, $found, $what);
            $this->assertSame($case['who'], $found[0]['who'], $what);

            if ($case['time'] !== null) {
                $this->assertSame("{$day}, {$case['time']}", $found[0]['when'], $what);
            }

            $record = HistoryEntry::query()->findOrFail($found[0]['id']);
            $behind = [$record->action, ...(new Lines)->foldedInto($record)->pluck('action')->all()];
            // The action was not named yet when the line was worked out.
            $named = $case['no'] === 10 ? [Action::PASSWORD_RESET] : $case['records'];
            $this->assertEqualsCanonicalizing($named, $behind, $what);

            $group = array_values(array_filter(Group::cases(), static fn (Group $of): bool => $of->label() === $case['group']));
            $this->assertCount(1, $group, $what);
            $this->assertContains($found[0]['id'], array_column($this->linesOn($this->historyPage(['what' => $group[0]->value, 'from' => $case['date'], 'to' => $case['date']])), 'id'), $what);

            // What the opened page shows, and not only what it was given to show.
            $html = (string) $this->get(route('history.show', $found[0]['id']))->assertOk()->getContent();
            $this->assertStrictMarkup($html, $what);
            $page = new DOMXPath($this->loadHtml($html));
            $pairs = static fn (string $in): array => array_map(static fn ($of): array => [self::spaced($page->query('dt', $of)->item(0)->textContent), self::spaced($page->query('dd', $of)->item(0)->textContent)], iterator_to_array($page->query("{$in}//dl/div"), false));
            $changes = static fn (string $in): array => array_map(static fn ($of): array => array_map(static fn ($cell): string => self::spaced($cell->textContent), iterator_to_array($page->query('td', $of), false)), iterator_to_array($page->query("{$in}//tbody/tr"), false));

            $this->assertSame($case['recorded'], $pairs('//section[@aria-labelledby="c-what"]'), $what);
            $this->assertSame($case['before_and_after'], $changes('//section[@aria-labelledby="c-what"]'), $what);
            $this->assertSame($case['before_and_after'] === [] ? 'What was recorded' : 'Before and after', self::spaced($page->query('//h2[@id="c-what"]')->item(0)->textContent), $what);
            $this->assertSame(array_column($case['recorded_with_it'], 'what'), array_map(static fn ($of): string => self::spaced($of->textContent), iterator_to_array($page->query('//section[@aria-labelledby="c-with"]//h3'), false)), $what);
            $this->assertSame(array_merge(...array_column($case['recorded_with_it'], 'change'), ...[[]]), $changes('//section[@aria-labelledby="c-with"]'), $what);
            $this->assertSame($case['sentence'], self::spaced($page->query('//h1')->item(0)->textContent), $what);
            $about = array_column($pairs('//section[@aria-labelledby="c-about"]'), 1, 0);
            $this->assertSame($case['who'], $about['Who'], $what);
            $this->assertStringStartsWith(CarbonImmutable::parse($case['date'])->format('F j, Y').', ', $about['When'], $what);
        }
    }

    /** @param  list<array{id: int, when: string, what: string, who: string}>  $lines */
    private function everyRecordIsToldInOneLine(array $lines): void
    {
        $in = [];

        foreach ($lines as $line) {
            $record = HistoryEntry::query()->findOrFail($line['id']);
            $in[$record->id][] = $record->id;

            foreach ((new Lines)->foldedInto($record) as $with) {
                $in[$with->id][] = $record->id;
                $this->assertSame($record->id, (new Lines)->lineOf($with)->id, "{$with->action} {$with->id} leads to its line");
                $this->assertContains($with->action, [
                    Action::ENTRY_POSTED, Action::ENTRY_REVERSED, Action::CONTACT_CHANGED, Action::CONTACT_BECAME_CUSTOMER, Action::RECEIPT_ATTACHED,
                    Action::INVOICE_DRAFT_CREATED, Action::DRAFT_CREATED, Action::EXPENSE_RECORDED, Action::VENDOR_BILL_RECORDED,
                ], 'nothing of weight is folded');
            }
        }

        $all = HistoryEntry::query()->orderBy('id')->pluck('id')->all();
        ksort($in);
        $this->assertSame($all, array_keys($in), 'every record is a line, or told in one');
        $this->assertSame([], array_filter($in, static fn (array $of): bool => count($of) !== 1), 'and in one only');
        $this->assertLessThan(count($all), count($lines));
    }

    /** @param  list<array{id: int, when: string, what: string, who: string}>  $lines */
    private function everyLineStandsInOneGroup(array $lines): void
    {
        $of = [];

        foreach (Group::cases() as $group) {
            $first = (new Lines)->page($group, null, null, 1);

            for ($number = 1; ; $number++) {
                $page = (new Lines)->page($group, null, null, $number);

                foreach ($page->lines as $line) {
                    $of[$line->id][] = $group;
                }

                if (! $page->hasOlder) {
                    break;
                }
            }

            $this->assertSame($first->count, count(array_filter($of, static fn (array $in): bool => in_array($group, $in, true))), $group->value);
        }

        $this->assertEqualsCanonicalizing(array_column($lines, 'id'), array_keys($of));
        $this->assertSame([], array_filter($of, static fn (array $in): bool => count($in) !== 1));
    }

    /** @param  list<array{id: int, when: string, what: string, who: string}>  $lines */
    private function nothingIsLeftUntoldOrLeaks(array $lines): void
    {
        $digests = [];
        $keys = [];

        foreach (HistoryEntry::query()->get() as $record) {
            $values = [...(array) $record->old_values, ...(array) $record->new_values];
            array_walk_recursive($values, function (mixed $value, int|string $key) use (&$digests, &$keys): void {
                $keys[(string) $key] = true;

                if (is_string($value) && preg_match('/^[0-9a-f]{40,}$/', $value) === 1) {
                    $digests[$value] = true;
                }
            });
        }

        $digests += array_fill_keys(DB::table('bank_accounts')->whereNotNull('file_key')->pluck('file_key')->all(), true);
        $this->assertGreaterThan(20, count($digests), 'there are digests to look for');
        $internal = array_filter(array_keys($keys), static fn (string $key): bool => str_contains($key, '_'));
        $this->assertGreaterThan(50, count($internal));
        $told = '';

        foreach ($lines as $line) {
            $opened = $this->opened($line['id']);

            foreach ([$opened->line, ...$opened->with] as $of) {
                $this->assertFalse($of->untold, "{$of->entry->action} {$of->entry->id} holds something without words");
                $this->assertNotSame('', trim($of->sentence));
                $told .= "\n{$of->sentence}\n{$of->title}\n".implode("\n", array_map(static fn (Row $row): string => "{$row->label}\n{$row->text}\n{$row->before}", $of->rows));
            }

            // The page itself, without its frame: what it says is in <main>.
            $html = (string) $this->get(route('history.show', $line['id']))->assertOk()->getContent();
            $main = (new DOMXPath($this->loadHtml($html)))->query('//main')->item(0);
            $told .= "\n".$main?->textContent;
            $this->assertDoesNotMatchRegularExpression('/[0-9a-f]{40}/', (string) preg_replace('/<head>.*<\/head>/s', '', $html));
        }

        foreach (array_keys($digests) as $digest) {
            $this->assertStringNotContainsString($digest, $told);
        }

        $this->assertDoesNotMatchRegularExpression('/\bnull\b|[{}]|\[\]|sha256|password_hash/i', $told);

        foreach ([...$internal, 'version', 'sort_order'] as $key) {
            $this->assertDoesNotMatchRegularExpression('/\b'.preg_quote($key, '/').'\b/', $told);
        }

        $this->assertDoesNotMatchRegularExpression('/\d{9,}/', $told, 'no full account number');
    }
}
