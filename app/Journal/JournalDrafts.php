<?php

namespace App\Journal;

use App\History\Action;
use App\History\History;
use App\Ledger\Dates;
use App\Ledger\EntryInput;
use App\Ledger\LineInput;
use App\Ledger\Posting;
use App\Ledger\Reasons;
use App\Ledger\Refusal;
use App\Ledger\Refused;
use App\Ledger\Reversal;
use App\Ledger\Source;
use App\Models\JournalDraft;
use App\Models\JournalDraftLine;
use App\Models\LedgerEntry;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Journal entries before they post (the framework plan's sections E and K):
 * a draft may be incomplete, has no number, and changes freely until it posts;
 * posting it goes through Posting with the source ("journal_draft", the
 * draft's id, "posted") and the kind "journal", and then the draft names its
 * entry (posted_entry_id, its last change) and stays as the entry's source,
 * read-only. A draft that is discarded is deleted, with its lines.
 *
 * "Reverse on" (reverse_on; the recurring documents plan's section M): a draft
 * may name a later date on which its entry is turned around again, for a cost
 * of one month whose bill comes in the next. Posting it then writes the entry
 * and its reversal (App\Ledger\Reversal, as one made by hand) in one
 * transaction, or neither. The date must be after the entry's, which is asked
 * when the draft is posted: until then it may be wrong, like the rest of it.
 *
 * Every change writes one history line; posting writes two in one batch, one
 * for the entry (Posting's) and one for the draft, and with "Reverse on" one
 * more for the reversal. Each method joins the caller's transaction when one is
 * open and never commits on its own.
 *
 * A draft started from the new-entry form keeps the form's key (form_key,
 * unique): the same form sent twice, even by two requests at once, makes one
 * draft. Posting a draft twice gives one entry: post() locks the draft's row
 * (MySQL and MariaDB; SQLite lets one writer in at a time), and Posting is
 * idempotent by the draft's source.
 *
 * A line is given as ['account_id' => ?int, 'amount_minor' => ?int,
 * 'contact_id' => ?int, 'memo' => ?string]; any part may be missing.
 */
final class JournalDrafts
{
    public const SOURCE_TYPE = 'journal_draft';

    public const EVENT = 'posted';

    public const KIND = 'journal';

    public function __construct(private readonly Posting $posting, private readonly Reversal $reversal) {}

    /**
     * Start a draft; with a form key, or return the draft that form already made.
     *
     * @param  list<array{account_id?: int|null, amount_minor?: int|null, contact_id?: int|null, memo?: string|null}>  $lines
     */
    public function create(?string $date, ?string $memo, array $lines, ?string $formKey = null, ?string $reverseOn = null): JournalDraft
    {
        // The same form sent again (a double click, a retried request): the draft it made already.
        if ($formKey !== null && ($existing = $this->byFormKey($formKey)) !== null) {
            return $existing;
        }

        try {
            // Its own transaction, or a savepoint inside the caller's: a refused insert is rolled
            // back on its own, so the caller's transaction stays usable on every engine.
            return DB::transaction(function () use ($date, $memo, $lines, $formKey, $reverseOn): JournalDraft {
                $draft = JournalDraft::query()->create([
                    'entry_date' => $date,
                    'memo' => $memo,
                    'version' => 1,
                    'posted_entry_id' => null,
                    'created_by' => auth()->id(),
                    'form_key' => $formKey,
                    'reverse_on' => $reverseOn,
                ]);

                $this->writeLines($draft, $lines);
                History::record(Action::DRAFT_CREATED, Action::SUBJECT_DRAFT, $draft->id, null, $this->describe($draft));

                return $draft;
            });
        } catch (UniqueConstraintViolationException $collision) {
            // Two requests with the same form at the same moment: the other one's insert won, and its draft
            // is the answer. Nothing of this one was written.
            return ($formKey !== null ? $this->byFormKey($formKey) : null) ?? throw $collision;
        }
    }

    /**
     * The draft a new-entry form made, if any. A locking read, so on MySQL and
     * MariaDB it sees a row another request has just committed, even inside an
     * older transaction.
     */
    public function byFormKey(string $formKey): ?JournalDraft
    {
        return JournalDraft::query()->where('form_key', $formKey)->sharedLock()->first();
    }

    /**
     * Copy a posted entry to a new draft: the same lines (accounts, amounts,
     * contacts, line memos) and memo, no date and no date to reverse on (the
     * caller sets them), and the draft names the entry it was copied from. With a reversal this is
     * "Reverse and copy to a new draft": correcting an entry is reversing it
     * and posting a corrected copy. Nothing in the ledger changes.
     */
    public function copyFromEntry(LedgerEntry|int $entry): JournalDraft
    {
        return DB::transaction(function () use ($entry): JournalDraft {
            $entry = $entry instanceof LedgerEntry ? $entry : LedgerEntry::query()->findOrFail($entry);

            $draft = JournalDraft::query()->create([
                'entry_date' => null,
                'memo' => $entry->memo,
                'version' => 1,
                'posted_entry_id' => null,
                'copied_from_entry_id' => $entry->id,
                'created_by' => auth()->id(),
            ]);

            $this->writeLines($draft, $entry->lines()->get()->map(static fn ($line): array => [
                'account_id' => $line->account_id,
                'amount_minor' => $line->amount_minor,
                'contact_id' => $line->contact_id,
                'memo' => $line->memo,
            ])->all());

            History::record(Action::DRAFT_CREATED, Action::SUBJECT_DRAFT, $draft->id, null, ['copied_from' => $entry->number] + $this->describe($draft));

            return $draft;
        });
    }

    /**
     * Change a draft: its date, memo and lines are replaced. $version is the
     * version the person started from; if the draft has changed since (in
     * another tab), the change is refused.
     *
     * $reverseOn is the date to reverse on, or null for none. A caller whose
     * form does not ask for it leaves it out (false), and the draft keeps the
     * date it has: a reversal somebody asked for is not lost without a word.
     *
     * @param  list<array{account_id?: int|null, amount_minor?: int|null, contact_id?: int|null, memo?: string|null}>  $lines
     *
     * @throws Refused the draft is posted, or changed elsewhere
     */
    public function update(JournalDraft|int $draft, int $version, ?string $date, ?string $memo, array $lines, string|false|null $reverseOn = false): JournalDraft
    {
        return DB::transaction(function () use ($draft, $version, $date, $memo, $lines, $reverseOn): JournalDraft {
            $draft = $this->lockedDraft($draft);

            if ($draft->isPosted()) {
                throw Refused::because(Reasons::DRAFT_POSTED);
            }

            if ($draft->version !== $version) {
                throw Refused::because(Reasons::DRAFT_CHANGED_ELSEWHERE);
            }

            $before = $this->describe($draft);

            $draft->entry_date = $date;
            $draft->memo = $memo;
            $draft->reverse_on = $reverseOn === false ? $draft->reverse_on : $reverseOn;
            $draft->version = $version + 1;
            $draft->save();

            JournalDraftLine::query()->where('draft_id', $draft->id)->delete();
            $this->writeLines($draft, $lines);

            History::record(Action::DRAFT_CHANGED, Action::SUBJECT_DRAFT, $draft->id, $before, $this->describe($draft));

            return $draft;
        });
    }

    /**
     * Discard a draft that has not posted: it is deleted, with its lines.
     *
     * @throws Refused the draft is posted
     */
    public function discard(JournalDraft|int $draft): void
    {
        DB::transaction(function () use ($draft): void {
            $draft = $this->lockedDraft($draft);

            if ($draft->isPosted()) {
                throw Refused::because(Reasons::DRAFT_POSTED);
            }

            History::record(Action::DRAFT_DISCARDED, Action::SUBJECT_DRAFT, $draft->id, $this->describe($draft), null);
            $draft->delete();
        });
    }

    /**
     * What posting a draft would do now, writing nothing, for the question a
     * page asks first; post() asks everything again.
     *
     *  - refusals: every one post() would give;
     *  - entry: the entry's date, memo and lines, as the draft has them;
     *  - reversal: with "Reverse on", the second entry's date and lines, or
     *    null. Its memo names the entry's number, which is not given before the
     *    entry is posted, so it is not here.
     *
     * @return array{refusals: list<Refusal>, entry: array{date: string|null, memo: string, lines: list<LineInput>}, reversal: array{date: string, lines: list<LineInput>}|null}
     */
    public function preview(JournalDraft|int $draft): array
    {
        $draft = JournalDraft::query()->findOrFail($draft instanceof JournalDraft ? $draft->id : $draft);
        [$lines, $refusals] = $this->read($draft);

        if ($draft->isPosted()) {
            $refusals = [Refusal::of(Reasons::DRAFT_POSTED)];
        } elseif ($refusals === []) {
            $refusals = $this->refusals($draft, $this->input($draft, $lines));
        }

        return [
            'refusals' => $refusals,
            'entry' => ['date' => $draft->entry_date === null ? null : Dates::plain($draft->entry_date), 'memo' => (string) $draft->memo, 'lines' => $lines],
            'reversal' => $draft->reverse_on === null ? null : ['date' => Dates::plain($draft->reverse_on), 'lines' => self::turned($lines)],
        ];
    }

    /**
     * Post a draft; with "Reverse on", its entry and then the entry's reversal,
     * two numbers one after the other, or neither.
     *
     * Returns the entry. Its reversedBy is the reversal that was posted with
     * it. Posting the draft again returns the same and writes nothing. With
     * $version, the version the person was shown, a draft changed since is
     * refused: what is posted is what the question showed.
     *
     * @throws Refused nothing was written, and the draft is unchanged
     */
    public function post(JournalDraft|int $draft, ?int $version = null): LedgerEntry
    {
        return DB::transaction(function () use ($draft, $version): LedgerEntry {
            $draft = $this->lockedDraft($draft);

            if ($draft->isPosted()) {
                return LedgerEntry::query()->findOrFail($draft->posted_entry_id);
            }

            if ($version !== null && $draft->version !== $version) {
                throw Refused::because(Reasons::DRAFT_CHANGED_ELSEWHERE);
            }

            [$lines, $refusals] = $this->read($draft);

            if ($refusals !== []) {
                throw new Refused($refusals);
            }

            $input = $this->input($draft, $lines);

            if ($draft->reverse_on !== null) {
                // Both are asked before either is written, so a refusal names what is wrong with each. The lock date
                // is read for it, so the contacts and the ledger are held first, as post() would hold them.
                $this->posting->hold(array_map(static fn (LineInput $line): ?int => $line->contactId, $lines));

                if (($refusals = $this->refusals($draft, $input)) !== []) {
                    throw new Refused($refusals);
                }
            }

            $batch = History::batch();
            $entry = $this->posting->post($input, [], $batch);
            $reversal = $draft->reverse_on === null ? null : $this->reversal->reverse($entry, Dates::plain($draft->reverse_on), null, $batch);

            // The draft's last change: it names its entry, and from now on is read-only.
            $draft->posted_entry_id = $entry->id;
            $draft->save();

            History::record(Action::DRAFT_POSTED, Action::SUBJECT_DRAFT, $draft->id, null, [
                'posted_entry_id' => $entry->id,
                'number' => $entry->number,
            ] + ($reversal === null ? [] : ['reversed_by' => $reversal->number]), $batch);

            return $entry;
        });
    }

    /**
     * A draft's lines as they would post, and what keeps it from being asked of
     * the ledger at all: what is missing, and a date to reverse on that is not
     * after the entry's.
     *
     * @return array{list<LineInput>, list<Refusal>}
     */
    private function read(JournalDraft $draft): array
    {
        $refusals = [];

        if ($draft->entry_date === null) {
            $refusals[] = Refusal::of(Reasons::DATE_REQUIRED);
        } elseif ($draft->reverse_on !== null && Dates::plain($draft->reverse_on) <= Dates::plain($draft->entry_date)) {
            $refusals[] = Refusal::of(Reasons::REVERSE_ON_NOT_AFTER_ENTRY, sprintf(
                'The entry is dated %s, so it can\'t be reversed on %s. Give a later date in "Reverse on", or leave it empty.',
                Dates::words(Dates::plain($draft->entry_date)),
                Dates::words(Dates::plain($draft->reverse_on)),
            ));
        }

        $lines = [];

        foreach ($draft->lines()->get() as $index => $line) {
            if ($line->account_id === null) {
                $refusals[] = Refusal::of(Reasons::UNKNOWN_ACCOUNT, sprintf('Line %d names no account.', $index + 1), $index + 1);
            }

            if ($line->amount_minor === null) {
                $refusals[] = Refusal::of(Reasons::ZERO_AMOUNT, sprintf('Line %d has no amount.', $index + 1), $index + 1);
            }

            $lines[] = new LineInput($line->account_id ?? 0, $line->amount_minor ?? 0, $line->contact_id, $line->memo);
        }

        return [$lines, $refusals];
    }

    /** @param list<LineInput> $lines */
    private function input(JournalDraft $draft, array $lines): EntryInput
    {
        return new EntryInput(
            new Source(self::SOURCE_TYPE, $draft->id, self::EVENT),
            (string) $draft->entry_date,
            (string) ($draft->memo ?? ''),
            self::KIND,
            $lines,
        );
    }

    /**
     * What the ledger would refuse of the entry and, with "Reverse on", of its
     * reversal. The two have the same lines, so what is wrong with a line is
     * said once; a date in closed books is said of each.
     *
     * @return list<Refusal>
     */
    private function refusals(JournalDraft $draft, EntryInput $entry): array
    {
        $refusals = $this->posting->refusals($entry);

        if ($draft->reverse_on === null) {
            return $refusals;
        }

        // The entry it reverses has no id yet: 0 is none, so the rules that look that entry up find nothing to say.
        $reversal = new EntryInput(new Source(Reversal::SOURCE_TYPE, 0, Reversal::EVENT), Dates::plain($draft->reverse_on), '', Reversal::KIND, self::turned($entry->lines), 0);
        $said = array_diff(array_map(static fn (Refusal $refusal): string => $refusal->reason, $refusals), [Reasons::DATE_IN_CLOSED_BOOKS]);

        return [...$refusals, ...array_values(array_filter(
            $this->posting->refusals($reversal),
            static fn (Refusal $refusal): bool => ! in_array($refusal->reason, $said, true),
        ))];
    }

    /**
     * @param  list<LineInput>  $lines
     * @return list<LineInput> the lines turned around, as Reversal::lines() does with a posted entry's
     */
    private static function turned(array $lines): array
    {
        return array_map(static fn (LineInput $line): LineInput => new LineInput($line->account, -$line->amountMinor, $line->contactId, $line->memo), $lines);
    }

    private function lockedDraft(JournalDraft|int $draft): JournalDraft
    {
        return JournalDraft::query()->whereKey($draft instanceof JournalDraft ? $draft->id : $draft)->lockForUpdate()->firstOrFail();
    }

    /**
     * @param  list<array{account_id?: int|null, amount_minor?: int|null, contact_id?: int|null, memo?: string|null}>  $lines
     */
    private function writeLines(JournalDraft $draft, array $lines): void
    {
        foreach (array_values($lines) as $index => $line) {
            JournalDraftLine::query()->create([
                'draft_id' => $draft->id,
                'line_no' => $index + 1,
                'account_id' => $line['account_id'] ?? null,
                'amount_minor' => $line['amount_minor'] ?? null,
                'contact_id' => $line['contact_id'] ?? null,
                'memo' => $line['memo'] ?? null,
            ]);
        }
    }

    /** @return array<string, mixed> */
    private function describe(JournalDraft $draft): array
    {
        return [
            'entry_date' => $draft->entry_date,
            'memo' => $draft->memo,
            'reverse_on' => $draft->reverse_on,
            'version' => $draft->version,
            'lines' => JournalDraftLine::query()->where('draft_id', $draft->id)->orderBy('line_no')
                ->get(['account_id', 'amount_minor', 'contact_id', 'memo'])
                ->map(static fn (JournalDraftLine $line): array => $line->only(['account_id', 'amount_minor', 'contact_id', 'memo']))
                ->all(),
        ];
    }
}
