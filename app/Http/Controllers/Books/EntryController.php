<?php

namespace App\Http\Controllers\Books;

use Anvil\Core\Clock;
use Anvil\Core\Money;
use App\Http\Banking\AtTheBank;
use App\Http\Books\Figures;
use App\Http\Books\Problems;
use App\Http\Controllers\Controller;
use App\Http\Recurring\Repeats;
use App\Journal\JournalDrafts;
use App\Ledger\Dates;
use App\Ledger\EntrySources;
use App\Ledger\Lock;
use App\Ledger\Reasons;
use App\Ledger\Refused;
use App\Ledger\Reversal;
use App\Models\JournalDraft;
use App\Models\LedgerEntry;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

/**
 * A posted entry, and its reversal (mockups/books-0.6: entry-posted,
 * entry-reversed, entry-reversal, reverse, reverse-closed). A posted entry
 * never changes; it is corrected by a reversal (App\Ledger\Reversal) and,
 * when asked, a new draft with the entry's lines as they were
 * (JournalDrafts::copyFromEntry). Sending the same reversal again (the same
 * date and memo) returns the reversal already posted, and the copy already
 * made, so a double submit posts once. An entry a document posted (an
 * invoice, a payment; App\Ledger\EntrySources) is named after it and is
 * corrected from the document, so its page offers no Reverse and the reverse
 * addresses send back to it.
 */
class EntryController extends Controller
{
    public function __construct(
        private readonly Lock $lock,
    ) {}

    public function show(LedgerEntry $entry, EntrySources $sources): Response
    {
        $entry->load(['lines.account', 'lines.contact', 'reversedBy', 'reverses']);
        $closedThrough = $this->lock->closedThrough();
        $copiedFrom = null;
        $together = false;

        if ($entry->source_type === 'journal_draft') {
            $draft = JournalDraft::query()->find($entry->source_id);
            $copiedFrom = $draft?->copied_from_entry_id === null ? null : LedgerEntry::query()->find($draft->copied_from_entry_id);
        }

        // The pair's one draft says whether "Reverse on" posted the two, or a person reversed the first by hand.
        $first = $entry->reverses ?? ($entry->reversedBy === null ? null : $entry);

        if ($first?->source_type === 'journal_draft') {
            $together = JournalDraft::query()->whereKey($first->source_id)->whereNotNull('reverse_on')->exists();
        }

        return response()->view('books.journal.entry', [
            'entry' => $entry,
            'closedThrough' => $closedThrough,
            'inClosedBooks' => $closedThrough !== null && Dates::plain($entry->entry_date) <= $closedThrough,
            'postedBy' => $entry->posted_by === null ? null : DB::table('users')->where('id', $entry->posted_by)->value('name'),
            'copiedFrom' => $copiedFrom,
            'together' => $together,
            'repeats' => Repeats::entryAsks($entry),
            'source' => $sources->describe([$entry])[$entry->id] ?? null,
            'lines' => self::lines($entry),
            'atTheBank' => app(AtTheBank::class)->of($entry->id, $entry->reversedBy === null),
        ]);
    }

    public function reverseForm(LedgerEntry $entry, EntrySources $sources): Response|RedirectResponse
    {
        if ($entry->reversedBy()->exists() || $entry->reverses_entry_id !== null || $entry->kind === 'opening' || $sources->isRegistered($entry->source_type)) {
            return redirect()->route('journal.entry', $entry);
        }

        return $this->reversePage($entry, $this->defaultDate($entry), "Reverses {$entry->number}", new Problems);
    }

    public function reverse(Request $request, Reversal $reversal, JournalDrafts $drafts, EntrySources $sources, LedgerEntry $entry): Response|RedirectResponse
    {
        // An entry a document posted is corrected from the document (a void, a credit note), never reversed here.
        if ($sources->isRegistered($entry->source_type)) {
            return redirect()->route('journal.entry', $entry);
        }

        $date = trim((string) $request->input('date', ''));
        $memo = trim((string) $request->input('memo', ''));
        $copy = $request->boolean('copy');
        $problems = new Problems;

        if ($date === '') {
            $problems->add('Enter the date of the reversal.', 'rev-date');
        } elseif (! Dates::isDate($date)) {
            $problems->add('Enter the date of the reversal as a whole date, such as 2026-04-24.', 'rev-date');
        }

        if ($problems->any()) {
            return $this->reversePage($entry, $date, $memo, $problems, 422);
        }

        try {
            $made = DB::transaction(function () use ($reversal, $drafts, $entry, $date, $memo, $copy): array {
                $posted = $reversal->reverse($entry, $date, $memo === '' ? null : $memo);
                $draft = null;

                if ($copy) {
                    // A retried "Reverse and copy" finds the copy it made, unless that has been posted since.
                    $draft = $posted->wasRecentlyCreated ? null : JournalDraft::query()->where('copied_from_entry_id', $entry->id)->whereNull('posted_entry_id')->orderByDesc('id')->first();
                    $draft ??= $drafts->copyFromEntry($entry);
                }

                return [$posted, $draft];
            });
        } catch (Refused $refused) {
            return $this->reversePage($entry, $date, $memo, $this->refusals($refused, $entry), 422);
        }

        [$posted, $draft] = $made;

        if ($draft !== null) {
            return redirect()->route('journal.edit', $draft)->with('status', "{$entry->number} was reversed by {$posted->number}. Its lines are copied here as they were: correct them, then post.");
        }

        return redirect()->route('journal.entry', $posted)->with('status', "{$entry->number} was reversed by {$posted->number}.");
    }

    private function reversePage(LedgerEntry $entry, string $date, string $memo, Problems $problems, int $code = 200): Response
    {
        $entry->load(['lines.account', 'lines.contact']);
        $closedThrough = $this->lock->closedThrough();

        return response()->view('books.journal.reverse', [
            'entry' => $entry,
            'date' => $date,
            'memo' => $memo,
            'problems' => $problems,
            'closedThrough' => $closedThrough,
            'lines' => self::lines($entry, true),
        ], $code);
    }

    /** The refusals of a reversal, in the mockups' words. */
    private function refusals(Refused $refused, LedgerEntry $entry): Problems
    {
        $problems = new Problems;
        $through = $this->lock->closedThrough();
        $atTheBank = app(AtTheBank::class)->leads($refused->refusals(), $entry->id);

        foreach ($refused->refusals() as $index => $refusal) {
            match ($refusal->reason) {
                Reasons::DATE_IN_CLOSED_BOOKS => $problems->add(sprintf('The books are closed through %1$s. Date the reversal after %1$s.', Figures::words((string) $through)), 'rev-date'),
                Reasons::REVERSAL_BEFORE_ORIGINAL => $problems->add(sprintf('A reversal can\'t be dated before the entry it reverses (dated %s).', Figures::words(Dates::plain($entry->entry_date))), 'rev-date'),
                Reasons::BEFORE_BOOKS_START => $problems->add(sprintf('The books start on %s. Date the reversal on or after it.', Figures::words((string) $this->lock->booksStart())), 'rev-date'),
                Reasons::ALREADY_REVERSED => $problems->add("{$entry->number} has been reversed already. An entry is reversed once."),
                Reasons::OPENING_ENTRY_LOCKED => $problems->add(sprintf('%s is in closed books (closed through %s), so the opening entry can\'t be reversed now. Correct an opening balance with an ordinary journal entry, dated in open books.', Figures::words(Dates::plain($entry->entry_date)), Figures::words((string) $through))),
                default => $problems->add($refusal->sentence, lead: $atTheBank[$index] ?? null),
            };
        }

        return $problems;
    }

    /** Today, unless that is before the entry or in closed books. */
    private function defaultDate(LedgerEntry $entry): string
    {
        $date = Clock::date();
        $original = Dates::plain($entry->entry_date);
        $through = $this->lock->closedThrough();

        if ($date < $original) {
            $date = $original;
        }

        if ($through !== null && $date <= $through) {
            $date = Dates::addDays($through, 1);
        }

        return $date;
    }

    /**
     * The entry's lines for a table, turned around for a reversal.
     *
     * @return list<array{code: string, account: string, contact: string|null, debit: Money, credit: Money}>
     */
    private static function lines(LedgerEntry $entry, bool $turned = false): array
    {
        return $entry->lines->map(static function ($line) use ($turned): array {
            $amount = $turned ? $line->amount()->negated() : $line->amount();

            return [
                'code' => (string) $line->account?->code,
                'account' => (string) $line->account?->name,
                'contact' => $line->contact?->name,
                'debit' => $amount->isPositive() ? $amount : Money::zero($amount->currency()),
                'credit' => $amount->isNegative() ? $amount->abs() : Money::zero($amount->currency()),
                'memo' => $line->memo,
            ];
        })->all();
    }
}
