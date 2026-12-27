<?php

namespace App\Bills;

use Anvil\Core\Clock;
use App\History\Action;
use App\History\History;
use App\Ledger\Dates;
use App\Ledger\Lock;
use App\Ledger\Numbering;
use App\Ledger\Reasons;
use App\Ledger\Refusal;
use App\Ledger\Refused;
use App\Models\LedgerAccount;
use App\Models\PayablesSetting;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * The payables start date (the bills plan's section E), the twin of the
 * invoicing start date (App\Invoicing\InvoicingSettings). Kept in one row of
 * payables_settings (id 1), made the first time it is set; until then it
 * reads as not set, and everything on payables works as it did before bills.
 *
 * Its rules are the invoicing start date's: a real date, not before the books'
 * start, not on or before the lock date, after every payables line that is not
 * the opening entry's (from that date payables move only through the documents
 * of bills, see PayablesOnlyThroughBills), and fixed once any bill or vendor
 * credit (carried-in ones included), bill payment or refund of a vendor's
 * credit exists. Until then it may be changed or taken away, each change
 * checked again.
 *
 * Each change is one transaction and one history line; nothing changed,
 * nothing written. A change holds the ledger's writer lock first, then this
 * row: a posting reads the start date under the ledger's lock (locking it
 * shared), and every writer of a document holds the ledger's lock before it
 * commits, so a change of the start date and a posting to payables, or the
 * check that no document exists yet and a first document, happen one at a
 * time.
 */
final class PayablesSettings
{
    public const ROW_ID = 1;

    /** The tables whose rows fix the start date. */
    private const DOCUMENT_TABLES = ['vendor_bills', 'vendor_credits', 'bill_payments', 'vendor_credit_refunds'];

    public function __construct(
        private readonly Lock $lock,
        private readonly Numbering $numbering,
    ) {}

    /**
     * The payables start date, or null while it is not set. $locking reads it
     * with a shared lock, so a reader inside an older transaction on MySQL and
     * MariaDB sees the newest committed value (the posting check does).
     */
    public function startDate(bool $locking = false): ?string
    {
        $row = PayablesSetting::query()->whereKey(self::ROW_ID);
        $date = ($locking ? $row->sharedLock() : $row)->first()?->start_date;

        return $date === null ? null : Dates::plain((string) $date);
    }

    /**
     * Whether only documents of bills may post to the account from now on: it is payables, and bills have a start date
     * (PayablesOnlyThroughBills refuses the rest). A form of anything else no longer offers it.
     */
    public function keeps(LedgerAccount $account): bool
    {
        return $account->role === 'payables' && $this->startDate() !== null;
    }

    /** The date a form offers while none is set: the books' start date (null without an opening entry). */
    public function suggestedStartDate(): ?string
    {
        return $this->startDate() ?? $this->lock->booksStart();
    }

    /** Whether the start date is fixed: a bill, a vendor credit (carried-in ones included), a bill payment or a refund of a credit exists. */
    public function isFixed(): bool
    {
        foreach (self::DOCUMENT_TABLES as $table) {
            if (DB::table($table)->exists()) {
                return true;
            }
        }

        return false;
    }

    /**
     * Set the start date, or take it away (null or an empty string) while no document exists.
     *
     * @throws Refused nothing was written
     */
    public function setStartDate(?string $date): PayablesSetting
    {
        $date = $date === null || trim($date) === '' ? null : trim($date);

        return DB::transaction(function () use ($date): PayablesSetting {
            $this->numbering->holdLedger();
            $row = $this->lockedRow();
            $before = $row->start_date === null ? null : Dates::plain((string) $row->start_date);

            if ($before === $date) {
                return $row;
            }

            $refusals = $this->refusals($date, $before);

            if ($refusals !== []) {
                throw new Refused($refusals);
            }

            $row->forceFill(['start_date' => $date, 'updated_at' => Clock::utc()])->save();
            History::record(Action::PAYABLES_SETTINGS_CHANGED, Action::SUBJECT_PAYABLES, $row->id, ['start_date' => $before], ['start_date' => $date]);

            return $row;
        });
    }

    /** @return list<Refusal> */
    private function refusals(?string $date, ?string $was): array
    {
        if ($this->isFixed()) {
            return [Refusal::of(Reasons::START_DATE_FIXED, sprintf(
                'The payables start date is fixed once a bill, a bill payment, a vendor credit or a carried-in item exists.%s',
                $was === null ? '' : ' It is '.Dates::words($was).'.',
            ))];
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
            $refusals[] = Refusal::of(Reasons::BEFORE_BOOKS_START, sprintf('The books start on %s. Start payables on or after it.', Dates::words($booksStart)));
        }

        if ($through !== null && $date <= $through) {
            $refusals[] = Refusal::of(Reasons::DATE_IN_CLOSED_BOOKS, sprintf('The books are closed through %s. Start payables after it.', Dates::words($through)));
        }

        $payables = LedgerAccount::query()->where('role', 'payables')->value('id');

        if ($payables !== null) {
            $latest = DB::table('ledger_lines')
                ->join('ledger_entries', 'ledger_entries.id', '=', 'ledger_lines.entry_id')
                ->where('ledger_lines.account_id', $payables)
                ->where('ledger_entries.kind', '!=', 'opening')
                ->where('ledger_lines.entry_date', '>=', $date)
                ->max('ledger_lines.entry_date');

            if ($latest !== null) {
                $refusals[] = Refusal::of(Reasons::START_DATE_BEFORE_PAYABLES, sprintf(
                    'An entry on payables is dated %s. From the payables start date payables move only through bills, bill payments, vendor credits and their refunds, so start after %s.',
                    Dates::words(Dates::plain((string) $latest)),
                    Dates::words(Dates::plain((string) $latest)),
                ));
            }
        }

        return $refusals;
    }

    /** The row, locked; made with no date the first time it is set. */
    private function lockedRow(): PayablesSetting
    {
        $row = PayablesSetting::query()->whereKey(self::ROW_ID)->lockForUpdate()->first();

        if ($row !== null) {
            return $row;
        }

        try {
            // A savepoint, so a row made at the same moment by another writer leaves this transaction usable.
            DB::transaction(static function (): void {
                $now = Clock::utc();
                PayablesSetting::query()->create(['id' => self::ROW_ID, 'start_date' => null, 'created_at' => $now, 'updated_at' => $now]);
            });
        } catch (UniqueConstraintViolationException) {
            // Another writer made it first: use theirs.
        }

        return PayablesSetting::query()->whereKey(self::ROW_ID)->lockForUpdate()->firstOrFail();
    }
}
