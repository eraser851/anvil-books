<?php

namespace App\Invoicing;

use Anvil\Core\Clock;
use Anvil\Core\Money;
use App\History\Action;
use App\History\History;
use App\Ledger\Dates;
use App\Ledger\EntryInput;
use App\Ledger\LineInput;
use App\Ledger\Numbering;
use App\Ledger\Posting;
use App\Ledger\Reasons;
use App\Ledger\Refusal;
use App\Ledger\Refused;
use App\Ledger\Source;
use App\Models\Contact;
use App\Models\Invoice;
use App\Models\InvoiceApplication;
use App\Models\LedgerAccount;
use App\Models\LedgerEntry;
use App\Models\WriteOff;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;

/**
 * Writing off a bad debt (the invoicing plan's sections D, F, G and I, V13):
 * the whole open balance of one invoice, issued or carried in, moved from
 * receivables to an expense account, with a reason. The amount is not typed:
 * it is the invoice's open balance on the write-off's date (and so on every
 * later date: nothing can be dated after the write-off on the invoice, see
 * below). The sales tax inside it stays as charged (section F): nothing is
 * posted back to sales tax payable.
 *
 * One database transaction, all or nothing (the caller's when one is open):
 *  1. The locks, in the order every invoicing writer keeps: the customer's
 *     contact row, the invoice's row, the ledger's writer lock. Only then is
 *     the request key read: a write-off already recorded with it is returned,
 *     so the same form sent twice writes off once. (Every writer of
 *     write_offs holds the ledger's lock before it reads a key.)
 *  2. Every refusal at once, nothing written: the date (closed books, before
 *     the books' start or the invoicing start date, or none set); the invoice
 *     void (invoice_void) or with a write-off standing (write_off_stands);
 *     the date before the invoice's date or its last application, releases
 *     included (write_off_date_too_early); the account not an expense account
 *     in the chart and not retired (account_not_expense; the account with the
 *     bad_debts role when none is given); no reason, or one too long; and an
 *     open balance of $0.00 or less on the date or any later date
 *     (nothing_to_write_off).
 *  3. The write-off's id is chosen, the next after the largest, read locked,
 *     under the ledger's lock, so its entry can name it and the insert-only
 *     row is written once, whole.
 *  4. The entry posts (section G): source ("write_off", its id,
 *     "written_off"), kind "write_off", dated the write-off's date: the
 *     expense account up by the amount, receivables down by it for the
 *     customer. Its memo is "Write-off of INV-1053, the customer".
 *  5. The row, the application that closes the invoice (from_type
 *     "write_off", dated the write-off's date, carrying the request key), and
 *     one history line.
 *
 * While a write-off stands (until a void of it, DocumentVoids::voidWriteOff())
 * the invoice takes no payment, applied credit, credit note or void: each of
 * those asks Settlements::standingWriteOff(). Undoing it releases its
 * application on the undo's date, and the invoice is open again.
 */
final class WriteOffs
{
    public const SOURCE_TYPE = 'write_off';

    public const EVENT = 'written_off';

    public const KIND = 'write_off';

    public const REASON_LIMIT = 500;

    public function __construct(
        private readonly Posting $posting,
        private readonly Numbering $numbering,
        private readonly Settlements $settlements,
        private readonly SettlementForms $forms,
    ) {}

    /** The account a write-off goes to when none is chosen: the one with the bad_debts role, if any. */
    public function defaultAccount(): ?LedgerAccount
    {
        return LedgerAccount::query()->where('role', 'bad_debts')->first();
    }

    /** What a write-off of the invoice on a date would be: its open balance then and on every later date. */
    public function amountOn(Invoice $invoice, string $date): int
    {
        return $this->settlements->lowestOpenBalanceFrom($invoice, $date);
    }

    /**
     * Write off an invoice's open balance, or return the write-off this form
     * already recorded. $fields: ['write_off_date' => ?'YYYY-MM-DD' (today
     * when left out), 'account_id' => ?int (the bad_debts role's account when
     * left out), 'reason' => string].
     *
     * @param  array<string, mixed>  $fields
     *
     * @throws Refused nothing was written
     */
    public function record(Invoice|int $invoice, array $fields, string $requestKey): WriteOff
    {
        RequestKeys::require($requestKey);
        $date = SettlementForms::date($fields['write_off_date'] ?? null, Clock::date());
        $invoiceId = $invoice instanceof Invoice ? $invoice->id : $invoice;
        // The customer's id is read before the transaction (it never changes), so every read after the locks is the newest.
        $contactId = Invoice::query()->whereKey($invoiceId)->value('contact_id');

        try {
            return DB::transaction(function () use ($invoiceId, $contactId, $fields, $date, $requestKey): WriteOff {
                if ($contactId !== null) {
                    Contact::query()->whereKey((int) $contactId)->lockForUpdate()->first();
                }

                $invoice = Invoice::query()->whereKey($invoiceId)->lockForUpdate()->firstOrFail();
                $this->numbering->holdLedger();
                $existing = $this->byRequestKey($requestKey);

                if ($existing !== null) {
                    if ($existing->invoice_id !== $invoice->id) {
                        throw new InvalidArgumentException('That request key was used for the write-off of another invoice.');
                    }

                    return $existing;
                }

                $account = array_key_exists('account_id', $fields) && $fields['account_id'] !== null
                    ? (($id = SettlementForms::integer($fields['account_id'])) === null ? null : LedgerAccount::query()->find($id))
                    : $this->defaultAccount();
                $reason = trim((string) ($fields['reason'] ?? ''));
                [$refusals, $amount] = $this->refusals($invoice, $date, $account, $reason);

                if ($refusals !== []) {
                    throw new Refused($refusals);
                }

                /** @var LedgerAccount $account */
                return $this->write($invoice, $date, $amount, $account, $reason, $requestKey);
            });
        } catch (UniqueConstraintViolationException $collision) {
            // The same form at the same moment: the other request's write-off is the answer. Nothing of this one was written.
            return $this->byRequestKey($requestKey) ?? throw $collision;
        }
    }

    /** The write-off a form recorded, if any (a locking read, so it sees the newest committed row). */
    public function byRequestKey(string $requestKey): ?WriteOff
    {
        return WriteOff::query()->where('request_key', $requestKey)->sharedLock()->first();
    }

    /**
     * Why a write-off of the invoice dated $date would be refused whatever
     * account and reason the form gives, as the write-off would say it,
     * without writing or locking anything. Empty when it could be written off.
     *
     * @return list<Refusal>
     */
    public function refusalsOn(Invoice $invoice, string $date): array
    {
        return $this->refusals($invoice, $date, null, null, false)[0];
    }

    /**
     * Every refusal, and the amount that would be written off. Without
     * $fields, the account and the reason are not checked.
     *
     * @return array{0: list<Refusal>, 1: int}
     */
    private function refusals(Invoice $invoice, string $date, ?LedgerAccount $account, ?string $reason, bool $fields = true): array
    {
        $refusals = $this->forms->dates($date, 'a write-off');
        $void = $this->settlements->voidOf('invoice', $invoice->id);
        $standing = $this->settlements->standingWriteOff($invoice->id);

        if ($void !== null) {
            $refusals[] = Refusal::of(Reasons::INVOICE_VOID, sprintf('%s was voided on %s, so nothing is owed on it to write off.', $invoice->number, Dates::words(Dates::plain((string) $void->void_date))));
        }

        if ($standing !== null) {
            $refusals[] = Refusal::of(Reasons::WRITE_OFF_STANDS, sprintf(
                'A write-off of %s stands (%s, %s). It is written off once; undo that write-off first to write it off again.',
                $invoice->number,
                Dates::words(Dates::plain((string) $standing->write_off_date)),
                LedgerEntry::query()->whereKey($standing->entry_id)->value('number'),
            ));
        }

        $invoiceDate = Dates::plain((string) $invoice->issue_date);
        $last = $this->settlements->lastApplicationTo($invoice->id);

        if ($date < $invoiceDate) {
            $refusals[] = Refusal::of(Reasons::WRITE_OFF_DATE_TOO_EARLY, sprintf('%s is dated %s. Date the write-off on or after it.', $invoice->number, Dates::words($invoiceDate)));
        } elseif ($last !== null && $date < $last) {
            $refusals[] = Refusal::of(Reasons::WRITE_OFF_DATE_TOO_EARLY, sprintf('Something was applied to %s on %s. Date the write-off on or after it.', $invoice->number, Dates::words($last)));
        }

        if ($fields && ($account === null || $account->type !== 'expense' || $account->retired_at !== null)) {
            $refusals[] = Refusal::of(Reasons::ACCOUNT_NOT_EXPENSE, $account === null && $this->defaultAccount() === null
                ? 'Choose an expense account: no account holds the bad debts role.'
                : null);
        }

        if ($fields && $reason === '') {
            $refusals[] = Refusal::of(Reasons::REASON_REQUIRED, 'Give the reason for the write-off.');
        } elseif ($fields && mb_strlen((string) $reason) > self::REASON_LIMIT) {
            $refusals[] = Refusal::of(Reasons::TOO_LONG, 'The reason is at most '.self::REASON_LIMIT.' characters.');
        }

        $amount = 0;

        if ($void === null && $standing === null) {
            $amount = $this->amountOn($invoice, $date);

            if ($amount <= 0) {
                $refusals[] = Refusal::of(Reasons::NOTHING_TO_WRITE_OFF, sprintf('%s\'s open balance is %s on %s or later: there is nothing to write off.', $invoice->number, Money::ofMinor(max(0, $amount))->format(), Dates::words($date)));
            }
        }

        if (LedgerAccount::query()->where('role', 'receivables')->doesntExist()) {
            $refusals[] = Refusal::of(Reasons::NO_RECEIVABLES_ACCOUNT);
        }

        return [$refusals, $amount];
    }

    private function write(Invoice $invoice, string $date, int $amount, LedgerAccount $account, string $reason, string $requestKey): WriteOff
    {
        $customer = (string) Contact::query()->whereKey($invoice->contact_id)->value('name');
        $writeOff = new WriteOff([
            'invoice_id' => $invoice->id,
            'write_off_date' => $date,
            'amount_minor' => $amount,
            'account_id' => $account->id,
            'reason' => $reason,
            'request_key' => $requestKey,
            'recorded_at' => Clock::utc(),
            'recorded_by' => auth()->id(),
        ]);

        // Insert-only, so written once, whole. The id is chosen first, so the entry can name it; the ledger's
        // writer lock, held since before the request key was read, keeps every other writer of write_offs waiting.
        $writeOff->id = (int) WriteOff::query()->lockForUpdate()->max('id') + 1;

        $batch = History::batch();
        $receivables = (int) LedgerAccount::query()->where('role', 'receivables')->value('id');
        $entry = $this->posting->post(new EntryInput(
            new Source(self::SOURCE_TYPE, $writeOff->id, self::EVENT),
            $date,
            mb_substr("Write-off of {$invoice->number}, {$customer}", 0, 500),
            self::KIND,
            [new LineInput($account->id, $amount), new LineInput($receivables, -$amount, $invoice->contact_id)],
        ), [], $batch);

        if (! $entry->wasRecentlyCreated) {
            throw new LogicException("An entry for write-off {$writeOff->id} was posted already.");
        }

        $writeOff->entry_id = $entry->id;
        $writeOff->save();

        $application = $this->settlements->apply($invoice->id, InvoiceApplication::FROM_WRITE_OFF, $writeOff->id, $amount, $date, $requestKey);

        History::record(Action::WRITE_OFF_RECORDED, Action::SUBJECT_WRITE_OFF, $writeOff->id, null, [
            'invoice_id' => $invoice->id,
            'number' => $invoice->number,
            'contact_id' => $invoice->contact_id,
            'write_off_date' => $date,
            'amount_minor' => $amount,
            'account_id' => $account->id,
            'reason' => $reason,
            'entry' => $entry->number,
            'application_id' => $application->id,
        ], $batch);

        return $writeOff;
    }
}
