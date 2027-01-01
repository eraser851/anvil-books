<?php

namespace App\History;

use Anvil\Core\Clock;
use App\Models\HistoryEntry;
use App\Models\Schedule;
use App\Models\ScheduleOccurrence;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * The lines of the history page (rules 31 to 36, gaps G19 and G20): which
 * records are a line of their own, which are told inside another's, and the
 * lines of one page. It only reads.
 *
 * A record is folded into another, its line, in two ways.
 *
 * 1. They carry the same batch mark. What an action does by the way
 *    (ALWAYS_WITH) goes under what it was for; an account added or changed
 *    (WITH_MORE) goes under a document or a whole chart; of several of one of
 *    these kinds the last is the line. Every other record is always a line,
 *    so nothing of weight can be hidden by a mark it shares.
 * 2. They carry no mark, and one made what the other names: a document made
 *    from a schedule under the answer to its date, and the draft that an
 *    estimate's lines were copied to under the copying. What was made is
 *    looked up in the app's own rows (schedule_occurrences,
 *    estimate_invoicings), not in the values of the history, which no
 *    database reads the same way. A number given again after a draft was
 *    discarded is told apart by when it was made (MADE below).
 *
 * The one question decides the page, the count and the filter alike, so a
 * page holds 25 lines whatever lies behind them.
 */
final class Lines
{
    public const PER_PAGE = 25;

    /** Told with what they were part of, when they share its mark. */
    private const ALWAYS_WITH = [Action::ENTRY_POSTED, Action::ENTRY_REVERSED, Action::CONTACT_CHANGED, Action::CONTACT_BECAME_CUSTOMER, Action::RECEIPT_ATTACHED];

    /** Told with what they were part of when that is more than one of these: an account whose role passed to another, or a whole chart. */
    private const WITH_MORE = [Action::ACCOUNT_CREATED, Action::ACCOUNT_CHANGED, Action::ACCOUNT_RETIRED, Action::ACCOUNT_RESTORED];

    /** What a schedule can have made: the record of it => the document it is about. */
    private const MADE = [
        Action::INVOICE_DRAFT_CREATED => Action::SUBJECT_INVOICE_DRAFT,
        Action::DRAFT_CREATED => Action::SUBJECT_DRAFT,
        Action::EXPENSE_RECORDED => Action::SUBJECT_EXPENSE,
        Action::VENDOR_BILL_RECORDED => Action::SUBJECT_VENDOR_BILL,
    ];

    /** These stand in the filter with the documents they are about, not by their action. */
    public const BY_WHAT_THEY_ARE_ABOUT = [
        Action::SCHEDULE_CREATED, Action::SCHEDULE_CHANGED, Action::SCHEDULE_RETIRED, Action::SCHEDULE_DATE_ANSWERED,
        Action::RECEIPT_ATTACHED, Action::RECEIPT_REMOVED,
    ];

    /** Which group a schedule stands in, by what it makes. */
    private const SCHEDULES = [
        Schedule::KIND_INVOICE => Group::Invoices,
        Schedule::KIND_BILL => Group::Expenses,
        Schedule::KIND_EXPENSE => Group::Expenses,
        Schedule::KIND_JOURNAL => Group::Journal,
    ];

    /**
     * One page of lines, newest first; past the end it is the last. Nothing is counted while nothing is filtered: whether there are older ones is known from one line more.
     *
     * @param  string|null  $from  a local day, counted
     * @param  string|null  $to  a local day, counted
     */
    public function page(?Group $group, ?string $from, ?string $to, int $page): Page
    {
        $of = fn (): Builder => $this->within($this->lines(), $group, $from, $to);
        $count = $group === null && $from === null && $to === null ? null : $of()->count();
        $page = max(1, min($page, $count === null ? 1_000_000 : self::pages($count)));
        $found = self::onPage($of(), $page);

        if ($found->isEmpty() && $page > 1) {
            $page = self::pages($of()->count());
            $found = self::onPage($of(), $page);
        }

        return new Page($found->take(self::PER_PAGE)->values(), $page, $found->count() > self::PER_PAGE, $count);
    }

    /** @return Builder<HistoryEntry> the records that are a line of their own */
    public function lines(): Builder
    {
        return HistoryEntry::query()->from('activity_history as h')->select('h.*')
            ->whereNot(fn (Builder $query) => $query->whereNotNull('h.batch')->where(fn (Builder $query) => $query
                ->where(fn (Builder $query) => $query->whereIn('h.action', self::ALWAYS_WITH)->whereExists(self::inBatch(self::ALWAYS_WITH)))
                ->orWhere(fn (Builder $query) => $query->whereIn('h.action', self::WITH_MORE)->whereExists(self::inBatch(self::WITH_MORE, self::ALWAYS_WITH)))))
            ->whereNot(fn (Builder $query) => $query->where('h.action', Action::INVOICE_DRAFT_CREATED)->whereExists(fn ($query) => $query->selectRaw('1')
                ->from('estimate_invoicings as c')->join('estimate_lines as l', 'l.id', '=', 'c.estimate_line_id')
                ->join('activity_history as p', 'p.subject_id', '=', 'l.estimate_id')
                ->whereColumn('c.invoice_draft_id', 'h.subject_id')
                ->where('p.subject_type', Action::SUBJECT_ESTIMATE)->where('p.action', Action::ESTIMATE_COPIED_TO_INVOICE)->whereColumn('p.id', '>', 'h.id')
                ->whereColumn('c.recorded_at', '>=', 'h.happened_at')
                ->whereNotExists(self::madeAgain('c'))))
            ->whereNot(fn (Builder $query) => $query->whereIn('h.action', array_keys(self::MADE))->whereExists(fn ($query) => $query->selectRaw('1')
                ->from('schedule_occurrences as o')
                ->join('activity_history as p', 'p.subject_id', '=', 'o.schedule_id')
                ->whereColumn('o.document_type', 'h.subject_type')->whereColumn('o.document_id', 'h.subject_id')->where('o.answer', ScheduleOccurrence::MADE)
                ->where('p.subject_type', Action::SUBJECT_SCHEDULE)->where('p.action', Action::SCHEDULE_DATE_ANSWERED)->whereColumn('p.id', '>', 'h.id')
                ->whereColumn('o.recorded_at', '>=', 'h.happened_at')
                ->whereNotExists(self::madeAgain('o'))));
    }

    /** The line a record is told in: itself, or what it is folded into. */
    public function lineOf(HistoryEntry $record): HistoryEntry
    {
        // A record goes into one at most of each way, a document's entry into the document and that into a schedule's answer.
        for ($step = 0; $step < 4; $step++) {
            $into = self::isLine($this->lines(), $record) ? null : ($this->overInBatch($record) ?? $this->overMade($record));

            if ($into === null) {
                break;
            }

            $record = $into;
        }

        return $record;
    }

    /**
     * What is told inside a line, in the order it was recorded.
     *
     * @return Collection<int, HistoryEntry>
     */
    public function foldedInto(HistoryEntry $line): Collection
    {
        $with = new Collection;
        $look = [$line];

        while (($record = array_shift($look)) !== null) {
            foreach ([...$this->underInBatch($record), ...$this->underMade($record)] as $under) {
                if (! $with->has($under->id) && $under->id !== $line->id) {
                    $with->put($under->id, $under);
                    $look[] = $under;
                }
            }
        }

        return $with->sortKeys()->values();
    }

    /**
     * @param  Builder<HistoryEntry>  $lines
     * @return Builder<HistoryEntry>
     */
    private function within(Builder $lines, ?Group $group, ?string $from, ?string $to): Builder
    {
        $moment = static fn (string $day, int $later): string => CarbonImmutable::parse("{$day} 00:00:00", Clock::zone())->addDays($later)->utc()->format('Y-m-d H:i:s');

        return $lines
            ->when($from !== null, static fn (Builder $query) => $query->where('h.happened_at', '>=', $moment((string) $from, 0)))
            ->when($to !== null, static fn (Builder $query) => $query->where('h.happened_at', '<', $moment((string) $to, 1)))
            ->when($group !== null, fn (Builder $query) => $this->inGroup($query, $group));
    }

    /**
     * A schedule stands with what it makes, and a receipt with what it is kept with; everything else by its action.
     *
     * @param  Builder<HistoryEntry>  $query
     */
    private function inGroup(Builder $query, Group $group): void
    {
        $schedules = array_keys(self::SCHEDULES, $group, true);

        $query->where(static fn (Builder $query) => $query
            ->whereIn('h.action', Kinds::actionsIn($group))
            ->when($schedules !== [], static fn (Builder $query) => $query->orWhere(static fn (Builder $query) => $query
                ->whereIn('h.action', array_filter(self::BY_WHAT_THEY_ARE_ABOUT, static fn (string $action): bool => str_starts_with($action, 'schedule.')))
                ->whereIn('h.subject_id', static fn ($query) => $query->select('id')->from('schedules')->whereIn('kind', $schedules))))
            ->when($group === Group::Expenses || $group === Group::Journal, static fn (Builder $query) => $query->orWhere(static fn (Builder $query) => $query
                ->whereIn('h.action', [Action::RECEIPT_ATTACHED, Action::RECEIPT_REMOVED])
                ->where('h.subject_type', $group === Group::Journal ? '=' : '<>', Action::SUBJECT_TRANSFER))));
    }

    /**
     * Another record with the mark of h that h goes under: one of a heavier kind, or a later one of its own.
     *
     * @param  list<string>  $own
     * @param  list<string>  $lighter
     */
    private static function inBatch(array $own, array $lighter = []): Closure
    {
        return static fn ($query) => $query->selectRaw('1')->from('activity_history as m')->whereColumn('m.batch', 'h.batch')
            ->whereNotIn('m.action', $lighter)
            ->where(static fn ($query) => $query->whereNotIn('m.action', $own)->orWhereColumn('m.id', '>', 'h.id'));
    }

    /** A later record that says another document was given the number of h, before what a row names was made: then the row is about that one. */
    private static function madeAgain(string $row): Closure
    {
        return static fn ($query) => $query->selectRaw('1')->from('activity_history as n')
            ->whereColumn('n.subject_type', 'h.subject_type')->whereColumn('n.subject_id', 'h.subject_id')->whereColumn('n.action', 'h.action')
            ->whereColumn('n.id', '>', 'h.id')->whereColumn('n.happened_at', '<=', "{$row}.recorded_at");
    }

    /** @param  Builder<HistoryEntry>  $lines */
    private static function isLine(Builder $lines, HistoryEntry $record): bool
    {
        return $lines->where('h.id', $record->id)->exists();
    }

    private static function weight(HistoryEntry $record): int
    {
        return match (true) {
            in_array($record->action, self::ALWAYS_WITH, true) => 0,
            in_array($record->action, self::WITH_MORE, true) => 1,
            default => 2,
        };
    }

    /** @return Collection<int, HistoryEntry> the records with the same mark, the line of them last */
    private static function batch(HistoryEntry $record): Collection
    {
        return $record->batch === null ? new Collection : HistoryEntry::query()->where('batch', $record->batch)->orderBy('id')->get()
            ->sortBy(static fn (HistoryEntry $of): array => [self::weight($of), $of->id])->values();
    }

    private function overInBatch(HistoryEntry $record): ?HistoryEntry
    {
        $top = self::weight($record) === 2 ? null : self::batch($record)->last();

        return $top === null || $top->id === $record->id ? null : $top;
    }

    /** @return list<HistoryEntry> */
    private function underInBatch(HistoryEntry $record): array
    {
        $batch = self::batch($record);

        return $batch->last()?->id === $record->id ? array_values($batch->filter(static fn (HistoryEntry $of): bool => self::weight($of) < 2 && $of->id !== $record->id)->all()) : [];
    }

    /** The record that says what made this document: the first of its kind, after it, that names it. */
    private function overMade(HistoryEntry $record): ?HistoryEntry
    {
        if (! isset(self::MADE[$record->action])) {
            return null;
        }

        $later = HistoryEntry::query()->where('id', '>', $record->id)->whereIn('action', [Action::SCHEDULE_DATE_ANSWERED, Action::ESTIMATE_COPIED_TO_INVOICE])->orderBy('id');

        foreach ($later->lazyById(50) as $maker) {
            if ($this->made($maker)?->id === $record->id) {
                return $maker;
            }
        }

        return null;
    }

    /** @return list<HistoryEntry> */
    private function underMade(HistoryEntry $record): array
    {
        $made = $this->made($record);

        return $made === null || self::isLine($this->lines(), $made) ? [] : [$made];
    }

    /** The record of the document that a schedule's answer, or the copying of an estimate, says it made: the last one of its number before it. */
    private function made(HistoryEntry $maker): ?HistoryEntry
    {
        $values = (array) $maker->new_values;
        [$type, $id] = match (true) {
            $maker->action === Action::ESTIMATE_COPIED_TO_INVOICE => [Action::SUBJECT_INVOICE_DRAFT, $values['invoice_draft_id'] ?? null],
            $maker->action === Action::SCHEDULE_DATE_ANSWERED && ($values['answer'] ?? null) === ScheduleOccurrence::MADE => [$values['document_type'] ?? null, $values['document_id'] ?? null],
            default => [null, null],
        };
        $action = array_search($type, self::MADE, true);

        return $action === false || ! is_int($id) ? null : HistoryEntry::query()
            ->where('subject_type', $type)->where('subject_id', $id)->where('action', $action)->where('id', '<', $maker->id)->orderByDesc('id')->first();
    }

    /**
     * @param  Builder<HistoryEntry>  $lines
     * @return Collection<int, HistoryEntry> the lines of a page and, when there is one, the first of the next
     */
    private static function onPage(Builder $lines, int $page): Collection
    {
        return $lines->orderByDesc('h.happened_at')->orderByDesc('h.id')->offset(($page - 1) * self::PER_PAGE)->limit(self::PER_PAGE + 1)->get();
    }

    private static function pages(int $count): int
    {
        return max(1, (int) ceil($count / self::PER_PAGE));
    }
}
