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
use App\Models\BillPayment;
use App\Models\Contact;
use App\Models\DocumentVoid;
use App\Models\LedgerEntry;
use App\Models\VendorBill;
use App\Models\VendorBillLine;
use App\Models\VendorCredit;
use App\Models\VendorCreditLine;
use App\Models\VendorCreditRefund;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Voiding a bill, a payment of bills, a vendor's credit and a refund of one,
 * and "Void and copy" of the first three (the bills plan's section D), as an
 * expense's void is made (App\Expenses\ExpenseVoids). Nothing recorded is ever
 * edited: a mistake is voided, and recorded again.
 *
 * A void is dated by the person (today unless they say) and has a reason. It
 * posts the framework's Reversal of the document's entry, unchanged (memo
 * "Void of Bill 6: the reason"), and writes one row of invoicing's voids table
 * and one history line. A document dated in closed books is voided by a
 * reversal dated in open books: the closed month's report stays as it was, and
 * the month the void is dated carries the change.
 *
 * What a payment or a credit had on bills is taken off them by its void, on
 * the void's date and with its reason, so those bills are owed again. A
 * refund's void gives back what it drew, from its date; it writes no row for
 * that.
 *
 * Refused, with every reason at once and nothing written: a carried-in bill or
 * credit, which has no entry to turn around (as invoicing refuses a carried-in
 * invoice); no reason, or one too long; a date in closed books, or before the
 * document's; and whatever App\Ledger\VoidChecks adds, such as a payment the
 * bank has. Then
 *  - of a bill: anything still applied to it, a payment or a credit, each
 *    named, to be taken off or voided first; with nothing applied any more, a
 *    date before the last day something was, since until then the bill was
 *    there to be paid. A vendor credit that names the bill and is not applied
 *    to it does not stand in the way;
 *  - of a payment or a credit: a date before the last day something of it was
 *    applied or taken off; and a refund the vendor paid out of it, named, to
 *    be voided first, or, once voided, a date before that void's.
 *
 * The locks, in the order every writer keeps: the vendor's contact row (its id
 * is read before the transaction, since the column never changes), then the
 * document's own row, then the ledger's writer lock; only then are the request
 * key and the document's void read. Whatever applies to a bill, or takes from
 * a payment or a credit, holds the same vendor's row, so a void and a payment
 * of one bill happen one after the other. The bills a payment paid are not
 * locked: which they are could only be read before the ledger is held, and
 * whoever changes what is applied to them holds the vendor's row, held here.
 *
 * Once only, as every void: the same form sent again returns the first void,
 * and so does a second void of the document with the same date and reason; a
 * different one is refused (already_void), carrying the first void's reversal.
 * Each method joins the caller's transaction when one is open; a caller that
 * opens one reads nothing before calling, and passes the document itself, not
 * its id.
 */
final class BillVoids
{
    /** What an application's source is called, by from_type. */
    private const SOURCES = [BillApplication::FROM_PAYMENT => 'Bill payment', BillApplication::FROM_CREDIT => 'Vendor credit'];

    /** The history's subject and action for each document's void. */
    private const HISTORY = [
        VendorBill::DOCUMENT_TYPE => [Action::SUBJECT_VENDOR_BILL, Action::VENDOR_BILL_VOIDED],
        BillPayment::DOCUMENT_TYPE => [Action::SUBJECT_BILL_PAYMENT, Action::BILL_PAYMENT_VOIDED],
        VendorCredit::DOCUMENT_TYPE => [Action::SUBJECT_VENDOR_CREDIT, Action::VENDOR_CREDIT_VOIDED],
        VendorCreditRefund::DOCUMENT_TYPE => [Action::SUBJECT_VENDOR_CREDIT_REFUND, Action::VENDOR_CREDIT_REFUND_VOIDED],
    ];

    /**
     * The entries this service is reversing at this moment, each only while its document's void is being written
     * (write(), after every rule held and under the locks): the ledger lets such an entry be reversed only then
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
        private readonly BillSettlements $settlements,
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
        return $this->void(VendorBill::class, $bill, $date, $reason, $requestKey);
    }

    /**
     * Void a payment of bills, as voidBill() voids a bill. What it paid is
     * owed again from the void's date.
     *
     * @param  string|null  $date  today when left out
     *
     * @throws Refused nothing was written
     */
    public function voidPayment(BillPayment|int $payment, ?string $date, string $reason, string $requestKey): DocumentVoid
    {
        return $this->void(BillPayment::class, $payment, $date, $reason, $requestKey);
    }

    /**
     * Void a vendor's credit, as voidPayment() voids a payment.
     *
     * @param  string|null  $date  today when left out
     *
     * @throws Refused nothing was written
     */
    public function voidCredit(VendorCredit|int $credit, ?string $date, string $reason, string $requestKey): DocumentVoid
    {
        return $this->void(VendorCredit::class, $credit, $date, $reason, $requestKey);
    }

    /**
     * Void a refund of a vendor's credit, as voidBill() voids a bill. From the
     * void's date the vendor holds again what it had paid back.
     *
     * @param  string|null  $date  today when left out
     *
     * @throws Refused nothing was written
     */
    public function voidRefund(VendorCreditRefund|int $refund, ?string $date, string $reason, string $requestKey): DocumentVoid
    {
        return $this->void(VendorCreditRefund::class, $refund, $date, $reason, $requestKey);
    }

    /**
     * "Void and copy": the void, and the document's form filled from the
     * voided one (copyForm()). The person changes what was wrong and records
     * it, which makes a new document naming this one. Asked for again, it
     * returns the same void and the form again.
     *
     * @param  string|null  $date  today when left out
     *
     * @throws Refused nothing was written
     */
    public function voidAndCopy(VendorBill|BillPayment|VendorCredit $document, ?string $date, string $reason, string $requestKey): VoidedAndCopied
    {
        return new VoidedAndCopied($this->void($document::class, $document, $date, $reason, $requestKey), $this->copyForm($document));
    }

    /**
     * Why a document can't be voided on a date: every reason its void would give now, writing nothing and locking
     * nothing, for its page and the void's form. The void checks again. With no reason given (null) the reason is not
     * asked about.
     *
     * @return list<Refusal>
     */
    public function refusalsOn(VendorBill|BillPayment|VendorCredit|VendorCreditRefund $document, string $date, ?string $reason = null): array
    {
        $first = DocumentVoid::query()->where('document_type', $document::DOCUMENT_TYPE)->where('document_id', $document->id)->first();

        return $first !== null
            ? self::alreadyVoid($first)->refusals()
            : [...$this->refusals($document, $date, $reason === null ? null : trim($reason)), ...$this->checks->run($document::DOCUMENT_TYPE, $document->id, $date, false)];
    }

    /**
     * The document's form filled from it, as Bills::record(),
     * BillPayments::record() or VendorCredits::record() takes it: everything
     * as it was, naming the one it corrects. Its date is kept when that is in
     * open books and is today when it is closed; a bill's due date is kept,
     * unless it would then be before the bill's date.
     *
     * A payment or a credit voided on a later day than its own, whose void took
     * something of its form's off a bill, is dated the void's: until then the
     * voided one stands on the bill, which has no room for the copy, so on the
     * old date a payment would be refused and a credit left beside its bill.
     *
     * A payment's form pays the bills its own form paid, less those taken off
     * before it was voided, with the rest ticked to be kept. What it left and
     * was used later is not on it: that was another form's, and is used again
     * from the copy.
     *
     * @param  string|null  $voidedOn  the date a document still standing would be voided on, for the question that says how its copy starts
     * @return array<string, mixed>
     */
    public function copyForm(VendorBill|BillPayment|VendorCredit $document, ?string $voidedOn = null): array
    {
        if (! $document instanceof BillPayment && $document->isCarriedIn()) {
            throw new InvalidArgumentException("{$document->label()} was carried in: only what was recorded here is copied.");
        }

        $bills = $document instanceof VendorBill ? [] : $this->ownBills($document);
        $date = self::dateOf($document);
        $date = $bills === [] ? $date : max($date, (string) (BillSettlements::voidDate($document::DOCUMENT_TYPE, $document->id) ?? $voidedOn));
        $date = $this->lock->isOpen($date) ? $date : Clock::date();

        if ($document instanceof BillPayment) {
            return [
                'copied_from_bill_payment_id' => $document->id,
                'contact_id' => $document->contact_id,
                'payment_date' => $date,
                'account_id' => $document->account_id,
                'amount_minor' => $document->amount_minor,
                'method' => $document->method,
                'reference' => $document->reference,
                'memo' => $document->memo,
                'applications' => $bills,
                'keep_credit' => array_sum(array_column($bills, 'amount_minor')) < $document->amount_minor,
            ];
        }

        $lines = $document->lines()->get()->map(static fn (VendorBillLine|VendorCreditLine $line): array => ['account_id' => $line->account_id, 'amount_minor' => $line->amount_minor, 'memo' => $line->memo])->all();
        $same = ['contact_id' => $document->contact_id, 'number' => $document->number, 'total_minor' => $document->total_minor, 'memo' => $document->memo, 'lines' => $lines];

        return $document instanceof VendorBill
            ? ['copied_from_vendor_bill_id' => $document->id, 'bill_date' => $date, 'due_date' => max($date, Dates::plain((string) $document->due_date))] + $same
            : ['copied_from_vendor_credit_id' => $document->id, 'credit_date' => $date, 'vendor_bill_id' => $document->vendor_bill_id] + $same;
    }

    /**
     * What a payment's or a credit's own form put on bills, less what was taken off before its void.
     *
     * @return list<array{vendor_bill_id: int, amount_minor: int}>
     */
    private function ownBills(BillPayment|VendorCredit $source): array
    {
        $rows = $this->settlements->applicationsFrom($source);
        $void = DocumentVoid::query()->where('document_type', $source::DOCUMENT_TYPE)->where('document_id', $source->id)->value('request_key');
        // The rows the void itself wrote are left out, so what it took off counts as standing.
        $before = array_values(array_filter($rows, static fn (BillApplication $row): bool => $row->request_key !== $void));
        $own = array_filter($this->settlements->standing($before), static fn (BillApplication $row): bool => $row->request_key === $source->request_key);

        return array_values(array_map(static fn (BillApplication $row): array => ['vendor_bill_id' => $row->vendor_bill_id, 'amount_minor' => $row->amount_minor], $own));
    }

    /**
     * @param  class-string<VendorBill|BillPayment|VendorCredit|VendorCreditRefund>  $model
     *
     * @throws Refused nothing was written
     */
    private function void(string $model, VendorBill|BillPayment|VendorCredit|VendorCreditRefund|int $document, ?string $date, string $reason, string $requestKey): DocumentVoid
    {
        RequestKeys::require($requestKey);
        $date = SettlementForms::date($date, Clock::date());
        $reason = trim($reason);
        $id = is_int($document) ? $document : $document->id;
        $contactId = is_int($document) ? $model::query()->whereKey($id)->value('contact_id') : $document->contact_id;

        try {
            return DB::transaction(function () use ($model, $id, $contactId, $date, $reason, $requestKey): DocumentVoid {
                Contact::query()->whereKey((int) $contactId)->lockForUpdate()->first();
                $document = $model::query()->whereKey($id)->lockForUpdate()->firstOrFail();
                $this->numbering->holdLedger();
                $first = $this->repeatOf($model::DOCUMENT_TYPE, $id, $date, $reason, $requestKey);

                if ($first !== null) {
                    return $first;
                }

                $refusals = [...$this->refusals($document, $date, $reason), ...$this->checks->run($model::DOCUMENT_TYPE, $id, $date, true)];

                if ($refusals !== []) {
                    throw new Refused($refusals);
                }

                return $this->write($document, $date, $reason, $requestKey);
            });
        } catch (UniqueConstraintViolationException $collision) {
            // The same void at the same moment: the other request's is the answer. Nothing of this one was written.
            return $this->repeatOf($model::DOCUMENT_TYPE, $id, $date, $reason, $requestKey) ?? throw $collision;
        }
    }

    /**
     * The void that answers this request when one exists: the one the same
     * form made, or the document's void when it has the same date and reason.
     * A different void of a document already void is refused.
     *
     * @throws Refused already_void
     */
    private function repeatOf(string $documentType, int $documentId, string $date, string $reason, string $requestKey): ?DocumentVoid
    {
        $byKey = DocumentVoid::query()->where('request_key', $requestKey)->sharedLock()->first();

        if ($byKey !== null) {
            if ($byKey->document_type !== $documentType || $byKey->document_id !== $documentId) {
                throw new InvalidArgumentException('That request key was used for the void of another document.');
            }

            return $byKey;
        }

        $first = DocumentVoid::query()->where('document_type', $documentType)->where('document_id', $documentId)->sharedLock()->first();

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

    private static function dateOf(VendorBill|BillPayment|VendorCredit|VendorCreditRefund $document): string
    {
        return match (true) {
            $document instanceof VendorBill => Dates::plain((string) $document->bill_date),
            $document instanceof VendorCreditRefund => Dates::plain((string) $document->refund_date),
            default => BillSettlements::dateOf($document),
        };
    }

    /**
     * Every refusal but VoidChecks'.
     *
     * @param  string|null  $reason  null when it is not asked about
     * @return list<Refusal>
     */
    private function refusals(VendorBill|BillPayment|VendorCredit|VendorCreditRefund $document, string $date, ?string $reason): array
    {
        $refusals = [];

        if (($document instanceof VendorBill || $document instanceof VendorCredit) && $document->isCarriedIn()) {
            $refusals[] = Refusal::of(Reasons::CARRIED_IN_ITEM, "{$document->label()} was carried in: it has no entry in Anvil Books, so there is nothing to void.");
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

        $documentDate = self::dateOf($document);

        if ($date < $documentDate) {
            $refusals[] = Refusal::of(Reasons::VOID_BEFORE_DOCUMENT_DATE, sprintf('%s is dated %s. Date the void on or after it.', $document->label(), Dates::words($documentDate)));
        }

        return [...$refusals, ...match (true) {
            $document instanceof VendorBill => self::applied($document, $date),
            $document instanceof VendorCreditRefund => [],
            default => $this->taken($document, $documentDate, $date),
        }];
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

    /** @return list<Refusal> what was applied from a payment or a credit after the void's date, and what the vendor paid back of it */
    private function taken(BillPayment|VendorCredit $source, string $sourceDate, string $date): array
    {
        $refusals = [];
        $last = $this->settlements->lastApplicationFrom($source);

        // A date before the document's own is refused already, and says enough.
        if ($last !== null && $date >= $sourceDate && $date < $last) {
            $refusals[] = Refusal::of(Reasons::VOID_BEFORE_APPLICATION, sprintf('Something of %s was applied to a bill, or taken off one, on %s. Date the void on or after that.', $source->label(), Dates::words($last)));
        }

        $draws = $this->settlements->drawsOn($source);
        $standing = array_values(array_filter($draws, static fn (array $draw): bool => $draw['void'] === null));

        if ($standing !== []) {
            $names = array_map(static fn (array $draw): string => sprintf('%s (%s, %s)', $draw['refund']->label(), Money::ofMinor($draw['amount'])->format(), Dates::words($draw['date'])), $standing);
            $refusals[] = Refusal::of(Reasons::CREDIT_WAS_REFUNDED, sprintf('The vendor paid back some of %s: %s. Void %s first, then void %s.', $source->label(), implode('; ', $names), count($names) === 1 ? 'that refund' : 'those refunds', $source->label()));

            return $refusals;
        }

        $voided = array_filter(array_column($draws, 'void'), static fn (?string $void): bool => $void !== null && $void > $date);

        return $voided === [] ? $refusals : [...$refusals, Refusal::of(Reasons::VOID_BEFORE_REFUND_VOID, sprintf('A refund of %s was voided on %s. Date the void on or after that.', $source->label(), Dates::words(max($voided))))];
    }

    /** The reversal, the void's row, what it takes off bills, and one history line. */
    private function write(VendorBill|BillPayment|VendorCredit|VendorCreditRefund $document, string $date, string $reason, string $requestKey): DocumentVoid
    {
        $batch = History::batch();
        $entryId = (int) $document->entry_id;
        self::$voiding[$entryId] = true;

        try {
            $reversal = $this->reversal->reverse($entryId, $date, mb_substr("Void of {$document->label()}: {$reason}", 0, 500), $batch);
        } finally {
            unset(self::$voiding[$entryId]);
        }

        $void = DocumentVoid::query()->create([
            'document_type' => $document::DOCUMENT_TYPE,
            'document_id' => $document->id,
            'void_date' => $date,
            'reason' => $reason,
            'reversal_entry_id' => $reversal->id,
            'request_key' => $requestKey,
            'voided_at' => Clock::utc(),
            'voided_by' => auth()->id(),
        ]);

        $off = $document instanceof BillPayment || $document instanceof VendorCredit
            ? ['taken_off' => array_map(static fn (BillApplication $row): array => ['application_id' => $row->releases_application_id, 'vendor_bill_id' => $row->vendor_bill_id, 'amount_minor' => -$row->amount_minor], $this->settlements->takeOffAllFrom($document, $date, $reason, $requestKey))]
            : [];
        [$subject, $action] = self::HISTORY[$document::DOCUMENT_TYPE];

        History::record($action, $subject, $document->id, null, [
            'void_id' => $void->id,
            'void_date' => $date,
            'reason' => $reason,
            'reversal' => $reversal->number,
            ...$off,
        ], $batch);

        return $void;
    }
}
