<?php

namespace App\Bills;

use Anvil\Core\Clock;
use Anvil\Core\Money;
use App\Expenses\ExpenseVoids;
use App\History\Action;
use App\History\History;
use App\Invoicing\RequestKeys;
use App\Invoicing\SettlementForms;
use App\Ledger\Dates;
use App\Ledger\Lock;
use App\Ledger\Numbering;
use App\Ledger\Reasons;
use App\Ledger\Refusal;
use App\Ledger\Refused;
use App\Ledger\Reversal;
use App\Ledger\VoidChecks;
use App\Models\BillApplication;
use App\Models\Contact;
use App\Models\DocumentVoid;
use App\Models\LedgerEntry;
use App\Models\VendorBill;
use App\Models\VendorBillLine;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Voiding a bill, and "Void and copy" (the bills plan's section D), as an
 * expense's void is made (App\Expenses\ExpenseVoids). Nothing recorded is ever
 * edited: a mistake is voided, and recorded again.
 *
 * A void is dated by the person (today unless they say) and has a reason. It
 * posts the framework's Reversal of the bill's entry, unchanged (memo "Void of
 * Bill 6: the reason"), and writes one row of invoicing's voids table and one
 * history line. A bill dated in closed books is voided by a reversal dated in
 * open books: the closed month's report stays as it was, and the month the
 * void is dated is lower.
 *
 * Refused, with every reason at once and nothing written: a carried-in bill,
 * which has no entry to turn around (as invoicing refuses a carried-in
 * invoice); no reason, or one too long; a date in closed books, or before the
 * bill's; anything still applied to it, a payment or a credit, each named, to
 * be taken off or voided first; with nothing applied any more, a date before
 * the last day something was, since until then the bill was there to be paid;
 * and whatever App\Ledger\VoidChecks adds. A vendor credit that names the bill
 * and is not applied to it does not stand in the way.
 *
 * The locks, in the order every writer keeps: the vendor's contact row (its id
 * is read before the transaction, since the column never changes), then the
 * bill's own row, then the ledger's writer lock; only then are the request key
 * and the bill's void read. Whatever applies to the bill holds the same
 * vendor's row, so a void and a payment of one bill happen one after the
 * other.
 *
 * Once only, as every void: the same form sent again returns the first void,
 * and so does a second void of the bill with the same date and reason; a
 * different one is refused (already_void), carrying the first void's reversal.
 * Each method joins the caller's transaction when one is open; a caller that
 * opens one reads nothing before calling.
 */
final class BillVoids
{
    /** What an application's source is called, by from_type. */
    private const SOURCES = [BillApplication::FROM_PAYMENT => 'Bill payment', BillApplication::FROM_CREDIT => 'Vendor credit'];

    /**
     * The entries this service is reversing at this moment, each only while its bill's void is being written (write(),
     * after every rule held and under the locks): the ledger lets a bill's entry be reversed only then
     * (App\Ledger\Checks\EntriesCorrectedFromTheirDocument, through BillSources). Nothing outside this class can add to it.
     *
     * @var array<int, true>
     */
    private static array $voiding = [];

    public function __construct(
        private readonly Reversal $reversal,
        private readonly Lock $lock,
        private readonly Numbering $numbering,
        private readonly VoidChecks $checks,
    ) {}

    /** Whether this service is writing the void that reverses the entry right now (see $voiding). */
    public static function isVoiding(int $entryId): bool
    {
        return isset(self::$voiding[$entryId]);
    }

    /**
     * Void a bill, or return the void this request (or the same void asked for
     * again) already made.
     *
     * @param  string|null  $date  today when left out
     *
     * @throws Refused nothing was written
     */
    public function voidBill(VendorBill|int $bill, ?string $date, string $reason, string $requestKey): DocumentVoid
    {
        RequestKeys::require($requestKey);
        $date = SettlementForms::date($date, Clock::date());
        $reason = trim($reason);
        $id = $bill instanceof VendorBill ? $bill->id : $bill;
        $contactId = $bill instanceof VendorBill ? $bill->contact_id : VendorBill::query()->whereKey($id)->value('contact_id');

        try {
            return DB::transaction(function () use ($id, $contactId, $date, $reason, $requestKey): DocumentVoid {
                Contact::query()->whereKey((int) $contactId)->lockForUpdate()->first();
                $bill = VendorBill::query()->whereKey($id)->lockForUpdate()->firstOrFail();
                $this->numbering->holdLedger();
                $first = $this->repeatOf($id, $date, $reason, $requestKey);

                if ($first !== null) {
                    return $first;
                }

                $refusals = [...$this->refusals($bill, $date, $reason), ...$this->checks->run(VendorBill::DOCUMENT_TYPE, $id, $date, true)];

                if ($refusals !== []) {
                    throw new Refused($refusals);
                }

                return $this->write($bill, $date, $reason, $requestKey);
            });
        } catch (UniqueConstraintViolationException $collision) {
            // The same void at the same moment: the other request's is the answer. Nothing of this one was written.
            return $this->repeatOf($id, $date, $reason, $requestKey) ?? throw $collision;
        }
    }

    /**
     * "Void and copy": the void, and the bill's form filled from the voided
     * bill (copyForm()). The person changes what was wrong and records it,
     * which makes a new bill naming this one. Asked for again, it returns the
     * same void and the form again.
     *
     * @param  string|null  $date  today when left out
     *
     * @throws Refused nothing was written
     */
    public function voidAndCopy(VendorBill|int $bill, ?string $date, string $reason, string $requestKey): VoidedAndCopied
    {
        $bill = $bill instanceof VendorBill ? $bill : VendorBill::query()->findOrFail($bill);

        return new VoidedAndCopied($this->voidBill($bill, $date, $reason, $requestKey), $this->copyForm($bill));
    }

    /**
     * Why a bill can't be voided on a date: every reason voidBill() would give for it now, writing nothing and locking
     * nothing, for its page and the void's form. The void checks again. With no reason given (null) the reason is not
     * asked about.
     *
     * @return list<Refusal>
     */
    public function refusalsOn(VendorBill $bill, string $date, ?string $reason = null): array
    {
        $first = DocumentVoid::query()->where('document_type', VendorBill::DOCUMENT_TYPE)->where('document_id', $bill->id)->first();

        return $first !== null
            ? self::alreadyVoid($first)->refusals()
            : [...$this->refusals($bill, $date, $reason === null ? null : trim($reason)), ...$this->checks->run(VendorBill::DOCUMENT_TYPE, $bill->id, $date, false)];
    }

    /**
     * The bill's form filled from a bill, as Bills::record() takes it:
     * everything as it was, naming the bill it corrects. Its date is kept when
     * that is in open books and is today when it is closed; the due date is
     * kept, unless it would then be before the bill's date.
     *
     * @return array<string, mixed>
     */
    public function copyForm(VendorBill $bill): array
    {
        if ($bill->isCarriedIn()) {
            throw new InvalidArgumentException("{$bill->label()} was carried in: only a bill recorded here is copied.");
        }

        $date = Dates::plain((string) $bill->bill_date);
        $date = $this->lock->isOpen($date) ? $date : Clock::date();

        return [
            'copied_from_vendor_bill_id' => $bill->id,
            'contact_id' => $bill->contact_id,
            'number' => $bill->number,
            'bill_date' => $date,
            'due_date' => max($date, Dates::plain((string) $bill->due_date)),
            'total_minor' => $bill->total_minor,
            'memo' => $bill->memo,
            'lines' => $bill->lines()->get()->map(static fn (VendorBillLine $line): array => ['account_id' => $line->account_id, 'amount_minor' => $line->amount_minor, 'memo' => $line->memo])->all(),
        ];
    }

    /**
     * The void that answers this request when one exists: the one the same
     * form made, or the bill's void when it has the same date and reason. A
     * different void of a bill already void is refused.
     *
     * @throws Refused already_void
     */
    private function repeatOf(int $billId, string $date, string $reason, string $requestKey): ?DocumentVoid
    {
        $byKey = DocumentVoid::query()->where('request_key', $requestKey)->sharedLock()->first();

        if ($byKey !== null) {
            if ($byKey->document_type !== VendorBill::DOCUMENT_TYPE || $byKey->document_id !== $billId) {
                throw new InvalidArgumentException('That request key was used for the void of another document.');
            }

            return $byKey;
        }

        $first = DocumentVoid::query()->where('document_type', VendorBill::DOCUMENT_TYPE)->where('document_id', $billId)->sharedLock()->first();

        if ($first === null || (Dates::plain((string) $first->void_date) === $date && $first->reason === $reason)) {
            return $first;
        }

        throw self::alreadyVoid($first);
    }

    private static function alreadyVoid(DocumentVoid $first): Refused
    {
        $reversal = LedgerEntry::query()->find($first->reversal_entry_id);

        return Refused::because(Reasons::ALREADY_VOID, sprintf('It was voided already, on %s by %s; a document is voided once.', Dates::words(Dates::plain((string) $first->void_date)), $reversal?->number), $reversal);
    }

    /**
     * Every refusal but VoidChecks'.
     *
     * @param  string|null  $reason  null when it is not asked about
     * @return list<Refusal>
     */
    private function refusals(VendorBill $bill, string $date, ?string $reason): array
    {
        $refusals = [];

        if ($bill->isCarriedIn()) {
            $refusals[] = Refusal::of(Reasons::CARRIED_IN_ITEM, "{$bill->label()} was carried in: it has no entry in Anvil Books, so there is nothing to void.");
        }

        if ($reason === '') {
            $refusals[] = Refusal::of(Reasons::REASON_REQUIRED, 'Give the reason for the void.');
        } elseif ($reason !== null && mb_strlen($reason) > ExpenseVoids::REASON_LIMIT) {
            $refusals[] = Refusal::of(Reasons::TOO_LONG, 'The reason is at most '.ExpenseVoids::REASON_LIMIT.' characters.');
        }

        $through = $this->lock->closedThrough();

        if ($through !== null && $date <= $through) {
            $refusals[] = Refusal::of(Reasons::DATE_IN_CLOSED_BOOKS, sprintf('The books are closed through %s, so a void can\'t be dated %s. Date it after %s.', Dates::words($through), Dates::words($date), Dates::words($through)));
        }

        $billDate = Dates::plain((string) $bill->bill_date);

        if ($date < $billDate) {
            $refusals[] = Refusal::of(Reasons::VOID_BEFORE_DOCUMENT_DATE, sprintf('%s is dated %s. Date the void on or after it.', $bill->label(), Dates::words($billDate)));
        }

        return [...$refusals, ...self::applied($bill, $date)];
    }

    /** @return list<Refusal> what is applied to the bill, all in one refusal; or, with nothing left on it, a date too early */
    private static function applied(VendorBill $bill, string $date): array
    {
        [$standing, $last] = [[], null];

        foreach ($bill->applications()->get() as $row) {
            $source = self::SOURCES[$row->from_type]." {$row->from_id}";
            $standing[$source] = ($standing[$source] ?? 0) + $row->amount_minor;
            $last = max($last, Dates::plain((string) $row->applied_date));
        }

        $standing = array_filter($standing, static fn (int $amount): bool => $amount !== 0);

        if ($standing !== []) {
            $names = array_map(static fn (string $source, int $amount): string => sprintf('%s (%s)', $source, Money::ofMinor($amount)->format()), array_keys($standing), $standing);
            $one = count($names) === 1;

            return [Refusal::of(Reasons::BILL_HAS_APPLICATIONS, sprintf(
                '%s %s applied to %s. Take %s off or void %s first, then void the bill.',
                $one ? $names[0] : implode(', ', array_slice($names, 0, -1)).' and '.end($names),
                $one ? 'is' : 'are',
                $bill->label(),
                $one ? 'it' : 'them',
                $one ? 'it' : 'them',
            ))];
        }

        return $last !== null && $date < $last
            ? [Refusal::of(Reasons::VOID_BEFORE_APPLICATION, sprintf('Something was applied to %s until %s. Date the void on or after that.', $bill->label(), Dates::words($last)))]
            : [];
    }

    /** The reversal, the void's row and one history line. */
    private function write(VendorBill $bill, string $date, string $reason, string $requestKey): DocumentVoid
    {
        $batch = History::batch();
        $entryId = (int) $bill->entry_id;
        self::$voiding[$entryId] = true;

        try {
            $reversal = $this->reversal->reverse($entryId, $date, mb_substr("Void of {$bill->label()}: {$reason}", 0, 500), $batch);
        } finally {
            unset(self::$voiding[$entryId]);
        }

        $void = DocumentVoid::query()->create([
            'document_type' => VendorBill::DOCUMENT_TYPE,
            'document_id' => $bill->id,
            'void_date' => $date,
            'reason' => $reason,
            'reversal_entry_id' => $reversal->id,
            'request_key' => $requestKey,
            'voided_at' => Clock::utc(),
            'voided_by' => auth()->id(),
        ]);

        History::record(Action::VENDOR_BILL_VOIDED, Action::SUBJECT_VENDOR_BILL, $bill->id, null, [
            'void_id' => $void->id,
            'void_date' => $date,
            'reason' => $reason,
            'reversal' => $reversal->number,
        ], $batch);

        return $void;
    }
}
