<?php

namespace App\Ledger;

use Anvil\Core\Clock;
use Anvil\Core\Money;
use App\History\Action;
use App\History\History;
use App\Models\Contact;
use App\Models\LedgerAccount;
use App\Models\LedgerEntry;
use App\Models\LedgerLine;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * The posting interface (the framework plan's section E, F11): the one way
 * anything is written into the ledger. Every document calls post(); the
 * journal entry is the first, the opening entry and reversals go through it
 * too.
 *
 * post() takes an EntryInput (the source event, the date, a memo, the kind
 * and the lines) and either returns the posted entry or throws Refused with
 * every reason that applied, having written nothing. The rules are the
 * registered PostingChecks: at least two lines, none of $0.00, adding up to
 * zero, accounts in the chart and not retired, contacts that exist, a contact
 * on every receivables and payables line, not dated in closed books, and not
 * before the books' start date unless it is the opening entry.
 *
 * In one database transaction (the caller's when one is open: then it is a
 * savepoint and nothing is committed here; otherwise its own) it holds the
 * ledger's writer lock, takes the next number of the kind's sequence, writes
 * the entry and its lines (each line carrying the entry's date), the entry's
 * fingerprint (F15) and one history line.
 *
 * It is idempotent by source: the same source event posted again returns the
 * entry already posted and writes nothing, takes no number. That holds under
 * the lock, and also when the unique key on the source refuses a second row
 * that got past the lock (then the first entry is read back and returned).
 */
class Posting
{
    public function __construct(
        private readonly Numbering $numbering,
        private readonly Sequences $sequences,
        private readonly PostingChecks $checks,
        private readonly Lock $lock,
    ) {}

    /**
     * Hold what a posting needs, in the lock order: the contacts its lines
     * name, in id order, then the ledger. Must be called inside a transaction.
     *
     * A line's foreign key has MySQL and MariaDB ask for its contact's row when
     * the line is written, with the ledger held. A payment, an expense or a
     * void of that contact's holds the row and waits for the ledger, so each
     * would wait for the other were the row not asked for first. The lock is a
     * shared one, all the foreign key asks for: two entries, or an entry and a
     * draft being saved, that name the same contacts in another order never
     * wait for each other. A document's own writer holds its contact already.
     *
     * post() calls this. A writer that posts more than one entry, or reads the
     * lock date before it posts, calls it first with every contact it will name.
     *
     * @param  list<int|null>  $contactIds
     */
    public function hold(array $contactIds): void
    {
        $ids = array_values(array_unique(array_filter($contactIds, static fn (?int $id): bool => $id !== null)));
        sort($ids);

        // One at a time: on a small table a server may read (and lock) every row to find several.
        foreach ($ids as $id) {
            Contact::query()->whereKey($id)->sharedLock()->first(['id']);
        }

        $this->numbering->holdLedger();
    }

    /**
     * Post an entry, or return the one this source event already posted.
     *
     * @param  list<PostingCheck>  $extraChecks  rules for this posting only (Reversal's own)
     * @param  string|null  $batch  a history batch id, when this posting is one of several changes made together
     *
     * @throws Refused nothing was written
     */
    public function post(EntryInput $entry, array $extraChecks = [], ?string $batch = null): LedgerEntry
    {
        try {
            return DB::transaction(function () use ($entry, $extraChecks, $batch): LedgerEntry {
                $this->hold(array_map(static fn (LineInput $line): ?int => $line->contactId, $entry->lines));

                $existing = $this->existing($entry->source);

                if ($existing !== null) {
                    return $existing;
                }

                $context = $this->context($entry);
                $refusals = $this->checks->run($context, $extraChecks);

                if ($refusals !== []) {
                    throw new Refused($refusals);
                }

                return $this->write($entry, $context, $batch);
            });
        } catch (UniqueConstraintViolationException $collision) {
            // The savepoint (or the transaction) is rolled back: no number was taken. If the collision was on the
            // source, the same source event was posted by someone else first, and that entry is the answer.
            return $this->existing($entry->source) ?? throw $collision;
        }
    }

    /**
     * Why post() would refuse an entry now, writing nothing and holding
     * nothing: the same rules, for a question asked before several things are
     * written together. post() asks them again.
     *
     * @return list<Refusal>
     */
    public function refusals(EntryInput $entry): array
    {
        return $this->checks->run($this->context($entry));
    }

    /**
     * The entry this source event posted, if any. A locking read, so it sees
     * the newest committed row even inside an older transaction on MySQL and
     * MariaDB.
     */
    protected function existing(Source $source): ?LedgerEntry
    {
        return LedgerEntry::query()
            ->where('source_type', $source->type)
            ->where('source_id', $source->id)
            ->where('source_event', $source->event)
            ->sharedLock()
            ->first();
    }

    private function context(EntryInput $entry): PostingContext
    {
        $accounts = [];
        $byId = [];
        $byCode = [];

        foreach ($entry->lines as $index => $line) {
            if (is_int($line->account)) {
                $accounts[$index] = $byId[$line->account] ??= LedgerAccount::query()->find($line->account);
            } else {
                $accounts[$index] = $byCode[$line->account] ??= LedgerAccount::query()->where('code', $line->account)->first();
            }
        }

        $contactIds = array_values(array_unique(array_filter(array_map(static fn (LineInput $line): ?int => $line->contactId, $entry->lines), static fn (?int $id): bool => $id !== null)));
        $contacts = $contactIds === [] ? [] : Contact::query()->whereIn('id', $contactIds)->get()->keyBy('id')->all();

        return new PostingContext(
            entry: $entry,
            accounts: $accounts,
            contacts: $contacts,
            today: Clock::date(),
            closedThrough: $this->lock->closedThrough(),
            booksStart: $this->lock->booksStart(),
        );
    }

    private function write(EntryInput $entry, PostingContext $context, ?string $batch): LedgerEntry
    {
        $number = $this->numbering->next($this->sequences->forKind($entry->kind), $entry->date);

        $row = [
            'number' => $number,
            'entry_date' => $entry->date,
            'kind' => $entry->kind,
            'source_type' => $entry->source->type,
            'source_id' => $entry->source->id,
            'source_event' => $entry->source->event,
            'memo' => $entry->memo,
            'reverses_entry_id' => $entry->reversesEntryId,
            'posted_at' => Clock::utc()->format('Y-m-d H:i:s'),
            'posted_by' => auth()->id(),
        ];

        $lines = [];

        foreach ($entry->lines as $index => $line) {
            /** @var LedgerAccount $account the checks refused any line without one */
            $account = $context->accounts[$index];

            $lines[] = [
                'line_no' => PostingContext::lineNo($index),
                'account_id' => $account->id,
                'amount_minor' => $line->amountMinor,
                'contact_id' => $line->contactId,
                'memo' => $line->memo,
                'entry_date' => $entry->date,
            ];
        }

        $previous = LedgerEntry::query()->orderByDesc('id')->sharedLock()->value('fingerprint');
        $row['fingerprint'] = Fingerprint::of($row, $lines, $previous === null ? Fingerprint::GENESIS : (string) $previous);

        $posted = LedgerEntry::query()->create($row);

        foreach ($lines as $line) {
            LedgerLine::query()->create(['entry_id' => $posted->id] + $line);
        }

        $debits = Money::sum(array_map(static fn (array $line): Money => Money::ofMinor(max(0, $line['amount_minor'])), $lines));

        History::record(
            $entry->reversesEntryId === null ? Action::ENTRY_POSTED : Action::ENTRY_REVERSED,
            Action::SUBJECT_ENTRY,
            $posted->id,
            null,
            array_filter([
                'number' => $number,
                'entry_date' => $entry->date,
                'kind' => $entry->kind,
                'source' => (string) $entry->source,
                'memo' => $entry->memo,
                'reverses' => $entry->reversesEntryId === null ? null : LedgerEntry::query()->whereKey($entry->reversesEntryId)->value('number'),
                'lines' => count($lines),
                'debits_minor' => $debits->minor(),
            ], static fn (mixed $value): bool => $value !== null),
            $batch,
        );

        return $posted;
    }
}
