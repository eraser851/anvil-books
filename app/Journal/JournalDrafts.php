<?php

namespace App\Journal;

use App\History\Action;
use App\History\History;
use App\Ledger\EntryInput;
use App\Ledger\LineInput;
use App\Ledger\Posting;
use App\Ledger\Reasons;
use App\Ledger\Refusal;
use App\Ledger\Refused;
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
 * Every change writes one history line; posting writes two in one batch, one
 * for the entry (Posting's) and one for the draft. Each method joins the
 * caller's transaction when one is open and never commits on its own.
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

    public function __construct(private readonly Posting $posting) {}

    /**
     * Start a draft; with a form key, or return the draft that form already made.
     *
     * @param  list<array{account_id?: int|null, amount_minor?: int|null, contact_id?: int|null, memo?: string|null}>  $lines
     */
    public function create(?string $date, ?string $memo, array $lines, ?string $formKey = null): JournalDraft
    {
        // The same form sent again (a double click, a retried request): the draft it made already.
        if ($formKey !== null && ($existing = $this->byFormKey($formKey)) !== null) {
            return $existing;
        }

        try {
            // Its own transaction, or a savepoint inside the caller's: a refused insert is rolled
            // back on its own, so the caller's transaction stays usable on every engine.
            return DB::transaction(function () use ($date, $memo, $lines, $formKey): JournalDraft {
                $draft = JournalDraft::query()->create([
                    'entry_date' => $date,
                    'memo' => $memo,
                    'version' => 1,
                    'posted_entry_id' => null,
                    'created_by' => auth()->id(),
                    'form_key' => $formKey,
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
     * contacts, line memos) and memo, no date (the caller sets one), and the
     * draft names the entry it was copied from. With a reversal this is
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
     * @param  list<array{account_id?: int|null, amount_minor?: int|null, contact_id?: int|null, memo?: string|null}>  $lines
     *
     * @throws Refused the draft is posted, or changed elsewhere
     */
    public function update(JournalDraft|int $draft, int $version, ?string $date, ?string $memo, array $lines): JournalDraft
    {
        return DB::transaction(function () use ($draft, $version, $date, $memo, $lines): JournalDraft {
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
     * Post a draft. Posting it again returns the entry it posted.
     *
     * @throws Refused nothing was written, and the draft is unchanged
     */
    public function post(JournalDraft|int $draft): LedgerEntry
    {
        return DB::transaction(function () use ($draft): LedgerEntry {
            $draft = $this->lockedDraft($draft);

            if ($draft->isPosted()) {
                return LedgerEntry::query()->findOrFail($draft->posted_entry_id);
            }

            $refusals = [];

            if ($draft->entry_date === null) {
                $refusals[] = Refusal::of(Reasons::DATE_REQUIRED);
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

            if ($refusals !== []) {
                throw new Refused($refusals);
            }

            $batch = History::batch();
            $entry = $this->posting->post(new EntryInput(
                new Source(self::SOURCE_TYPE, $draft->id, self::EVENT),
                (string) $draft->entry_date,
                (string) ($draft->memo ?? ''),
                self::KIND,
                $lines,
            ), [], $batch);

            // The draft's last change: it names its entry, and from now on is read-only.
            $draft->posted_entry_id = $entry->id;
            $draft->save();

            History::record(Action::DRAFT_POSTED, Action::SUBJECT_DRAFT, $draft->id, null, ['posted_entry_id' => $entry->id, 'number' => $entry->number], $batch);

            return $entry;
        });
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
            'version' => $draft->version,
            'lines' => JournalDraftLine::query()->where('draft_id', $draft->id)->orderBy('line_no')
                ->get(['account_id', 'amount_minor', 'contact_id', 'memo'])
                ->map(static fn (JournalDraftLine $line): array => $line->only(['account_id', 'amount_minor', 'contact_id', 'memo']))
                ->all(),
        ];
    }
}
