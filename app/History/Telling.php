<?php

namespace App\History;

use App\Models\HistoryEntry;
use Illuminate\Support\Collection;

/** Turns records into what the history page shows: a sentence and who for each line, and everything behind one of them. */
final class Telling
{
    /** Said when something was recorded that nothing here has words for; the thing itself is not shown. */
    public const UNTOLD = 'Something else was recorded here that this version has no words for.';

    public function __construct(private readonly Names $names = new Names) {}

    /**
     * @param  Collection<int, HistoryEntry>  $records
     * @return array<int, array{sentence: string, who: string}> by the record's id
     */
    public function lines(Collection $records): array
    {
        return $this->names->told(fn (): array => $records->mapWithKeys(fn (HistoryEntry $entry): array => [
            $entry->id => ['sentence' => self::sentence(new Record($entry, $this->names)), 'who' => $this->who($entry)],
        ])->all());
    }

    /** @param  Collection<int, HistoryEntry>  $with  what is folded into it (Lines::foldedInto()) */
    public function opened(HistoryEntry $line, Collection $with): Opened
    {
        return $this->names->told(fn (): Opened => new Opened(
            $this->told($line),
            $this->who($line),
            // The entry is named by its number in the list, and is not told again.
            $with->reject(static fn (HistoryEntry $entry): bool => in_array($entry->action, [Action::ENTRY_POSTED, Action::ENTRY_REVERSED], true))->map($this->told(...))->values()->all(),
        ));
    }

    private function told(HistoryEntry $entry): Told
    {
        $record = new Record($entry, $this->names);
        $kind = Kinds::of($entry->action);

        if ($kind === null) {
            return new Told($entry, Kinds::unknown(), Kinds::unknown(), null, [], false);
        }

        $sentence = self::sentence($record);
        $rows = array_values(array_filter(($kind->lists)($record), static fn (?Row $row): bool => $row !== null && ! $row->isEmpty()));
        $about = $kind->about === null ? null : ($kind->about)($record);

        // What it is about is often the first thing in the list: then the link is there, and it is said once.
        foreach ($rows as $place => $row) {
            if ($about !== null && ! $row->isChange() && $row->text === $about->text && ($row->url === null || $row->url === $about->url)) {
                $rows[$place] = new Row($row->label, $row->text, null, $about->url);
                $about = null;
            }
        }

        return new Told($entry, $sentence, $kind->title === null ? $sentence : ($kind->title)($record), $about, $rows, [...$record->was->untold(), ...$record->is->untold()] !== []);
    }

    private static function sentence(Record $record): string
    {
        $kind = Kinds::of($record->entry->action);

        return $kind === null ? Kinds::unknown() : ($kind->says)($record);
    }

    private function who(HistoryEntry $entry): string
    {
        return $entry->user_id === null ? 'Nobody signed in' : (string) ($this->names->get('user', $entry->user_id)->name ?? 'Someone no longer listed');
    }
}
