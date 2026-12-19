<?php

namespace App\Invoicing;

use Anvil\Core\Clock;
use App\History\Action;
use App\History\History;
use App\Ledger\Dates;
use App\Ledger\Lock;
use App\Ledger\Numbering;
use App\Ledger\Reasons;
use App\Ledger\Refusal;
use App\Ledger\Refused;
use App\Models\InvoicingSetting;
use App\Models\LedgerAccount;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * The install's invoicing defaults (the invoicing plan's sections B and J,
 * Settings › Invoicing): the payment terms for a customer with none of its
 * own (net 30 until changed), the note printed on new invoices, and the
 * invoicing start date. Kept in one row of invoicing_settings (id 1), made
 * the first time it is changed; until then every value reads as its default.
 *
 * The start date is not set until the owner sets it: the form offers the
 * books' start date. Until it is set no document can be written (invoices,
 * payments, write-offs and carried-in items refuse with
 * no_invoicing_start_date), so the rule that journal entries keep off
 * receivables from that date (ReceivablesOnlyThroughDocuments) is never
 * skipped. Its rules: a real date, not before the books' start, not on or
 * before the lock date, after every receivables line that is not the opening
 * entry's (from that date receivables move only through documents), and
 * fixed once any invoice (carried-in ones included), credit note (carried-in
 * credits included), payment, refund or write-off exists. Until then it may
 * be changed, each change checked again.
 *
 * Each change is one transaction and one history line with only what
 * changed; nothing changed, nothing written. A change holds the ledger's
 * writer lock first, then this row: a posting reads the start date under the
 * ledger's lock (locking it shared), and every writer of a document holds the
 * ledger's lock before it commits, so a change of the start date and a
 * posting to receivables, or the check that no document exists yet and a
 * first document, happen one at a time.
 */
final class InvoicingSettings
{
    public const ROW_ID = 1;

    public const DEFAULT_TERMS_DAYS = 30;

    public const MAX_TERMS_DAYS = 365;

    public const NOTE_LIMIT = 2000;

    /** The tables whose rows fix the start date. */
    private const DOCUMENT_TABLES = ['invoices', 'credit_notes', 'customer_payments', 'customer_refunds', 'write_offs'];

    public function __construct(
        private readonly Lock $lock,
        private readonly Numbering $numbering,
    ) {}

    public function termsDays(): int
    {
        return $this->row()?->terms_days ?? self::DEFAULT_TERMS_DAYS;
    }

    public function note(): ?string
    {
        return $this->row()?->note;
    }

    /**
     * The invoicing start date, or null while it is not set. $locking reads
     * it with a shared lock, so a reader inside an older transaction on MySQL
     * and MariaDB sees the newest committed value (the posting check does).
     */
    public function startDate(bool $locking = false): ?string
    {
        $date = $locking
            ? InvoicingSetting::query()->whereKey(self::ROW_ID)->sharedLock()->first()?->start_date
            : $this->row()?->start_date;

        return $date === null ? null : Dates::plain((string) $date);
    }

    /** The date the form offers while none is set: the books' start date (null without an opening entry). */
    public function suggestedStartDate(): ?string
    {
        return $this->startDate() ?? $this->lock->booksStart();
    }

    /**
     * Change any of the three: ['terms_days' => int, 'note' => ?string,
     * 'start_date' => ?string]; only the keys given change.
     *
     * @param  array{terms_days?: int, note?: string|null, start_date?: string|null}  $fields
     *
     * @throws Refused nothing was written
     */
    public function change(array $fields): InvoicingSetting
    {
        return DB::transaction(function () use ($fields): InvoicingSetting {
            $this->numbering->holdLedger();
            $row = $this->lockedRow();
            $before = self::describe($row);
            $after = $before;

            if (array_key_exists('terms_days', $fields)) {
                $after['terms_days'] = $fields['terms_days'];
            }

            if (array_key_exists('note', $fields)) {
                $note = $fields['note'] === null ? '' : trim((string) $fields['note']);
                $after['note'] = $note === '' ? null : $note;
            }

            if (array_key_exists('start_date', $fields)) {
                $after['start_date'] = $fields['start_date'] === null || trim((string) $fields['start_date']) === '' ? null : trim((string) $fields['start_date']);
            }

            $changed = array_filter($after, static fn (mixed $value, string $key): bool => $before[$key] !== $value, ARRAY_FILTER_USE_BOTH);

            if ($changed === []) {
                return $row;
            }

            $this->refuse($after, $before, array_key_exists('start_date', $changed));

            $row->forceFill($changed + ['updated_at' => Clock::utc()])->save();
            History::record(Action::INVOICING_SETTINGS_CHANGED, Action::SUBJECT_INVOICING, $row->id, array_intersect_key($before, $changed), $changed);

            return $row;
        });
    }

    /**
     * @return array{terms_days: int, note: string|null, start_date: string|null}
     */
    private static function describe(InvoicingSetting $row): array
    {
        return [
            'terms_days' => (int) $row->terms_days,
            'note' => $row->note,
            'start_date' => $row->start_date === null ? null : Dates::plain((string) $row->start_date),
        ];
    }

    /**
     * @param  array{terms_days: mixed, note: string|null, start_date: string|null}  $after
     * @param  array{terms_days: int, note: string|null, start_date: string|null}  $before
     *
     * @throws Refused
     */
    private function refuse(array $after, array $before, bool $startChanges): void
    {
        $refusals = [];

        if (! is_int($after['terms_days']) || $after['terms_days'] < 0 || $after['terms_days'] > self::MAX_TERMS_DAYS) {
            $refusals[] = Refusal::of(Reasons::TERMS_INVALID);
        }

        if ($after['note'] !== null && mb_strlen($after['note']) > self::NOTE_LIMIT) {
            $refusals[] = Refusal::of(Reasons::TOO_LONG, 'The note on new invoices is at most '.self::NOTE_LIMIT.' characters.');
        }

        if ($startChanges) {
            array_push($refusals, ...$this->startDateRefusals($after['start_date'], $before['start_date']));
        }

        if ($refusals !== []) {
            throw new Refused($refusals);
        }
    }

    /** @return list<Refusal> */
    private function startDateRefusals(?string $date, ?string $was): array
    {
        foreach (self::DOCUMENT_TABLES as $table) {
            if (DB::table($table)->exists()) {
                return [Refusal::of(Reasons::START_DATE_FIXED, $was === null
                    ? Reasons::sentence(Reasons::START_DATE_FIXED)
                    : sprintf('Invoicing started on %s and documents exist, so the start date is fixed.', Dates::words($was)))];
            }
        }

        if ($date === null) {
            return [];
        }

        if (! Dates::isDate($date)) {
            return [Refusal::of(Reasons::DATE_INVALID)];
        }

        $refusals = [];
        $booksStart = $this->lock->booksStart();
        $through = $this->lock->closedThrough();

        if ($booksStart !== null && $date < $booksStart) {
            $refusals[] = Refusal::of(Reasons::BEFORE_BOOKS_START, sprintf('The books start on %s. Start invoicing on or after it.', Dates::words($booksStart)));
        }

        if ($through !== null && $date <= $through) {
            $refusals[] = Refusal::of(Reasons::DATE_IN_CLOSED_BOOKS, sprintf('The books are closed through %s. Start invoicing after it.', Dates::words($through)));
        }

        $receivables = LedgerAccount::query()->where('role', 'receivables')->value('id');

        if ($receivables !== null) {
            $latest = DB::table('ledger_lines')
                ->join('ledger_entries', 'ledger_entries.id', '=', 'ledger_lines.entry_id')
                ->where('ledger_lines.account_id', $receivables)
                ->where('ledger_entries.kind', '!=', 'opening')
                ->where('ledger_lines.entry_date', '>=', $date)
                ->max('ledger_lines.entry_date');

            if ($latest !== null) {
                $refusals[] = Refusal::of(Reasons::START_DATE_BEFORE_RECEIVABLES, sprintf(
                    'A journal entry on receivables is dated %s. From the invoicing start date receivables move only through invoices, credit notes, payments, refunds and write-offs, so start invoicing after %s.',
                    Dates::words(Dates::plain((string) $latest)),
                    Dates::words(Dates::plain((string) $latest)),
                ));
            }
        }

        return $refusals;
    }

    private function row(): ?InvoicingSetting
    {
        return InvoicingSetting::query()->find(self::ROW_ID);
    }

    /** The row, locked; made with the defaults the first time it is changed. */
    private function lockedRow(): InvoicingSetting
    {
        $row = InvoicingSetting::query()->whereKey(self::ROW_ID)->lockForUpdate()->first();

        if ($row !== null) {
            return $row;
        }

        try {
            // A savepoint, so a row made at the same moment by another writer leaves this transaction usable.
            DB::transaction(static function (): void {
                $now = Clock::utc();
                InvoicingSetting::query()->create([
                    'id' => self::ROW_ID, 'terms_days' => self::DEFAULT_TERMS_DAYS, 'note' => null, 'start_date' => null,
                    'created_at' => $now, 'updated_at' => $now,
                ]);
            });
        } catch (UniqueConstraintViolationException) {
            // Another writer made it first: use theirs.
        }

        return InvoicingSetting::query()->whereKey(self::ROW_ID)->lockForUpdate()->firstOrFail();
    }
}
