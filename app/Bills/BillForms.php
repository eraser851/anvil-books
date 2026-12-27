<?php

namespace App\Bills;

use App\Expenses\ExpenseForms;
use App\Expenses\Vendors;
use App\Invoicing\SettlementForms;
use App\Ledger\Dates;
use App\Ledger\Reasons;
use App\Ledger\Refusal;
use App\Models\Contact;
use App\Models\DocumentVoid;
use App\Models\VendorBill;
use App\Models\VendorCredit;
use LogicException;

/**
 * What the forms of bills, carried in or not, and of vendor credits, payments
 * and refunds share: reading the dates, and the refusals of the vendor, the
 * dates, the vendor's number and the memo (the bills plan's sections A and E).
 * The amounts and the lines are refused as an expense's are
 * (App\Expenses\ExpenseForms), what is applied to a bill by
 * BillSettlementForms.
 *
 * Each method gives every refusal it finds, and most read rows, so a service
 * asks only once it holds the ledger. A date that is not one is a refusal
 * among the others, never thrown on its own: the form is told everything at
 * once, and a form sent again is recognised before anything of it is read.
 */
final class BillForms
{
    public const NUMBER_LIMIT = 100;

    public function __construct(private readonly PayablesSettings $settings, private readonly Vendors $vendors) {}

    /**
     * The bill a form already made, if any. A bill and a carried-in bill are
     * rows of one table with one unique key, so a key the other kind of form
     * used is a fault, never an answer.
     *
     * A plain read: every writer of the table holds the ledger by now and has
     * read nothing plainly before it, so it sees the newest. A void of the
     * bill may hold its row while it waits for the ledger, so its lock is not
     * asked for.
     */
    public static function byRequestKey(string $requestKey, string $kind): ?VendorBill
    {
        $found = VendorBill::query()->where('request_key', $requestKey)->first();

        if ($found !== null && $found->kind !== $kind) {
            throw new LogicException("The request key was used by another kind of bill ({$found->kind}).");
        }

        return $found;
    }

    /** The vendor credit a form already made, if any, as byRequestKey() says of a bill: a carried-in credit's key is another kind's. */
    public static function creditByRequestKey(string $requestKey, string $kind): ?VendorCredit
    {
        $found = VendorCredit::query()->where('request_key', $requestKey)->first();

        if ($found !== null && $found->kind !== $kind) {
            throw new LogicException("The request key was used by another kind of credit ({$found->kind}).");
        }

        return $found;
    }

    /**
     * The vendor: chosen, among the contacts and, for a new bill, not retired.
     * A contact that is not a vendor yet becomes one, as an expense makes it.
     *
     * @param  bool  $takesNew  whether it is a new bill; what was owed before, and what settles it, may be of a retired one
     * @return list<Refusal>
     */
    public static function vendor(?int $contactId, ?Contact $contact, bool $takesNew): array
    {
        return match (true) {
            $contactId === null => [Refusal::of(Reasons::VENDOR_REQUIRED)],
            $contact === null => [Refusal::of(Reasons::UNKNOWN_CONTACT, 'The vendor chosen is not among the contacts.')],
            $takesNew && $contact->retired_at !== null => [Refusal::of(Reasons::VENDOR_RETIRED, "{$contact->name} is retired, so it takes no new bill. Restore it first, or choose another vendor.")],
            default => [],
        };
    }

    /**
     * A date field: the default when it was left out.
     *
     * @param  string|null  $default  null when it must be given
     * @return array{0: string|null, 1: list<Refusal>} the date, null when there is none to go by
     */
    public static function date(mixed $given, ?string $default, string $missing = 'Give the date.'): array
    {
        $date = SettlementForms::text($given) ?? $default;

        return match (true) {
            $date === null => [null, [Refusal::of(Reasons::DATE_REQUIRED, $missing)]],
            ! Dates::isDate($date) => [null, [Refusal::of(Reasons::DATE_INVALID)]],
            default => [$date, []],
        };
    }

    /**
     * The due date: as typed, or from the vendor's terms when it was left out;
     * never before the bill's own date.
     *
     * @return array{0: string|null, 1: list<Refusal>}
     */
    public function due(mixed $given, ?Contact $contact, ?string $billDate): array
    {
        if (SettlementForms::text($given) === null) {
            return [$contact === null || $billDate === null ? null : $this->vendors->dueDate($contact, $billDate), []];
        }

        [$due, $refusals] = self::date($given, null);

        if ($refusals !== []) {
            return [null, [Refusal::of(Reasons::DATE_INVALID, 'The due date is not a date.')]];
        }

        return $billDate !== null && $due < $billDate
            ? [$due, [Refusal::of(Reasons::DUE_BEFORE_ISSUE, sprintf('The due date, %s, is before the bill\'s date, %s.', Dates::words($due), Dates::words($billDate)))]]
            : [$due, []];
    }

    /**
     * A new document is dated on or after the payables start date, which must be set.
     *
     * @param  string  $instead  what else to do about something from before it, if anything
     * @return list<Refusal>
     */
    public function fromStart(?string $date, string $what, string $instead = ', or enter what was owed before as a carried-in bill'): array
    {
        $start = $this->settings->startDate();

        return match (true) {
            $start === null => [Refusal::of(Reasons::NO_PAYABLES_START_DATE)],
            $date !== null && $date < $start => [Refusal::of(Reasons::BEFORE_PAYABLES_START, sprintf('Bills start on %s. Date %s on or after it%s.', Dates::words($start), $what, $instead))],
            default => [],
        };
    }

    /** @return list<Refusal> a carried-in item is dated before the payables start date, which must be set */
    public function beforeStart(?string $date, string $what): array
    {
        $start = $this->settings->startDate();

        return match (true) {
            $start === null => [Refusal::of(Reasons::NO_PAYABLES_START_DATE)],
            $date !== null && $date >= $start => [Refusal::of(Reasons::CARRIED_IN_NOT_BEFORE_START, sprintf('Bills start on %s: a carried-in %s is from before it, so date it %s or earlier.', Dates::words($start), $what, Dates::words(Dates::addDays($start, -1))))],
            default => [],
        };
    }

    /** @return list<Refusal> the vendor's number and the memo: not too long */
    public static function numberAndMemo(?string $number, ?string $memo): array
    {
        $refusals = [];

        if ($number !== null && mb_strlen($number) > self::NUMBER_LIMIT) {
            $refusals[] = Refusal::of(Reasons::TOO_LONG, 'The vendor\'s number is at most '.self::NUMBER_LIMIT.' characters.');
        }

        if ($memo !== null && mb_strlen($memo) > ExpenseForms::MEMO_LIMIT) {
            $refusals[] = Refusal::of(Reasons::TOO_LONG, 'The memo is at most '.ExpenseForms::MEMO_LIMIT.' characters.');
        }

        return $refusals;
    }

    /**
     * The first of the vendor's bills, carried-in ones among them, that has
     * the number already; a void one does not count. Capitals and small
     * letters are the same, on every engine: the numbers are compared here
     * and not by the database, whose rules for text differ.
     */
    public static function sameNumber(?Contact $contact, ?string $number): ?VendorBill
    {
        if ($contact === null || $number === null) {
            return null;
        }

        $same = VendorBill::query()->where('contact_id', $contact->id)->whereNotNull('number')->orderBy('id')->get()
            ->filter(static fn (VendorBill $bill): bool => mb_strtolower((string) $bill->number) === mb_strtolower($number));
        $void = DocumentVoid::query()->where('document_type', VendorBill::DOCUMENT_TYPE)->whereIn('document_id', $same->modelKeys())->pluck('document_id')->all();

        return $same->whereNotIn('id', $void)->first();
    }

    /** @return list<Refusal> the same number twice from one vendor is most often the same bill twice */
    public static function duplicate(?VendorBill $same, ?Contact $contact, bool $isAnother): array
    {
        return $same === null || $isAnother ? [] : [Refusal::of(Reasons::DUPLICATE_BILL_NUMBER, sprintf(
            '%s from %s, dated %s, for %s, already has the number %s. Check the number, or tick that this is another bill.',
            $same->label(),
            $contact?->name,
            Dates::words(Dates::plain((string) $same->bill_date)),
            $same->total()->format(),
            $same->number,
        ))];
    }

    /** Whether the form's "This is another bill" is ticked. */
    public static function isAnother(mixed $ticked): bool
    {
        return filter_var($ticked, FILTER_VALIDATE_BOOLEAN);
    }
}
