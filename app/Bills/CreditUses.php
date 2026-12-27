<?php

namespace App\Bills;

use Anvil\Core\Clock;
use App\Expenses\ExpenseForms;
use App\History\Action;
use App\History\History;
use App\Invoicing\RequestKeys;
use App\Invoicing\SettlementForms;
use App\Ledger\Dates;
use App\Ledger\Numbering;
use App\Ledger\Reasons;
use App\Ledger\Refusal;
use App\Ledger\Refused;
use App\Models\BillApplication;
use App\Models\BillPayment;
use App\Models\Contact;
use App\Models\VendorBill;
use App\Models\VendorCredit;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;

/**
 * Using what a vendor holds (the bills plan's sections B, C and I): what is
 * left of a credit, or of a payment that was more than its bills, put on a
 * bill of the same vendor; and taking off again what was put on a bill, by
 * whatever form. Neither posts anything: payables hold both sides already, so
 * only which bill is owed changes.
 *
 * Each row of the form names its credit or payment, its bill and an amount,
 * and is one row of bill_applications with the form's key and its place on the
 * form. Taking one off is another row, below zero, with a reason, naming the
 * one it takes off. The bill is owed that again, and the credit or payment has
 * it left, from its date. A payment taken off a bill is not undone: it is then
 * a credit with the vendor.
 *
 * Each is one database transaction, all or nothing (the caller's when one is
 * open, which must have read nothing before; takeOff() reads the bill's vendor
 * before its locks, so it is called with none open):
 *  1. The locks, in the order every writer keeps: the vendor's contact row,
 *     the bills in id order, the payments and then the credits in id order,
 *     then the ledger's writer lock, so a close of the books can't pass
 *     between the check of the date and the commit. Nothing is read before
 *     them. Then the request key: what it already wrote is returned, so the
 *     same form sent twice is one use.
 *  2. Every refusal at once, nothing written. Of a use: the vendor (none, or
 *     one that does not exist); the date (not a date, before the payables
 *     start date or none set, closed books, before the books' start); nothing
 *     to use; and the rules of BillSettlementForms for each bill and for each
 *     credit or payment. Of taking one off: the reason; the date, the same,
 *     and not before the day it was applied; and that it was not taken off
 *     already, unless it was with the same date and reason, which is then the
 *     answer.
 *  3. The rows and one history line.
 */
final class CreditUses
{
    public function __construct(
        private readonly Numbering $numbering,
        private readonly BillSettlements $settlements,
        private readonly BillSettlementForms $forms,
    ) {}

    /**
     * Use what a vendor holds, or return what this form already used.
     * $fields: ['contact_id' => int (the vendor), 'applied_date' =>
     * ?'YYYY-MM-DD' (today when left out), 'uses' => [['from_type' =>
     * BillApplication::FROM_PAYMENT or FROM_CREDIT, 'from_id' => int,
     * 'vendor_bill_id' => int, 'amount_minor' => int], ...]].
     *
     * @param  array<string, mixed>  $fields
     * @return non-empty-list<BillApplication> one for each row, in the form's order
     *
     * @throws Refused nothing was written
     */
    public function record(array $fields, string $requestKey): array
    {
        RequestKeys::require($requestKey);
        $contactId = ExpenseForms::id($fields['contact_id'] ?? null);
        $rows = BillSettlementForms::rows($fields['uses'] ?? null);

        try {
            return DB::transaction(function () use ($contactId, $rows, $fields, $requestKey): array {
                $contact = $contactId === null ? null : Contact::query()->whereKey($contactId)->lockForUpdate()->first();
                $bills = BillSettlementForms::bills(array_column($rows, 'vendor_bill_id'), true);
                $sources = BillSettlementForms::sources($rows, true);
                $this->numbering->holdLedger();
                $existing = self::byRequestKey($requestKey);

                if ($existing !== null) {
                    return $existing;
                }

                [$date, $refusals] = $this->read($fields, $contactId, $contact, $rows, $bills, $sources);

                if ($refusals !== []) {
                    throw new Refused($refusals);
                }

                return $this->write((int) $contactId, (string) $date, $rows, $requestKey);
            });
        } catch (UniqueConstraintViolationException $collision) {
            return self::byRequestKey($requestKey) ?? throw $collision;
        }
    }

    /**
     * What record() would refuse of this form now, writing nothing and locking nothing, for the question a form asks
     * before it records; record() checks again. There are no lines to show: nothing posts.
     *
     * @param  array<string, mixed>  $fields  as record() takes them
     * @return array{refusals: list<Refusal>}
     */
    public function preview(array $fields): array
    {
        $contactId = ExpenseForms::id($fields['contact_id'] ?? null);
        $rows = BillSettlementForms::rows($fields['uses'] ?? null);
        $contact = $contactId === null ? null : Contact::query()->find($contactId);

        return ['refusals' => $this->read($fields, $contactId, $contact, $rows, BillSettlementForms::bills(array_column($rows, 'vendor_bill_id')), BillSettlementForms::sources($rows))[1]];
    }

    /**
     * The uses an amount for each bill comes to, as record() takes them: from what the vendor holds on the date, the
     * oldest first (BillSettlements::held()), the bills in the order given. What the vendor does not hold enough for is
     * in "not_covered", and is in the uses too, on the last credit, so that record() refuses them.
     *
     * @param  array<int, int>  $amounts  bill id => the amount to use on it
     * @return array{uses: list<array{from_type: string|null, from_id: int|null, vendor_bill_id: int, amount_minor: int}>, not_covered: int}
     */
    public function proposeUses(int $contactId, string $date, array $amounts): array
    {
        $held = array_map(static fn (array $of): array => ['type' => BillSettlements::typeOf($of['source']), 'id' => $of['source']->id, 'left' => $of['left']], $this->settlements->held($contactId, $date));
        [$uses, $last, $notCovered] = [[], $held[0] ?? null, 0];

        foreach ($amounts as $billId => $amount) {
            while ($amount > 0 && $held !== []) {
                $last = $held[0];
                $take = min($amount, $last['left']);
                $uses[] = ['from_type' => $last['type'], 'from_id' => $last['id'], 'vendor_bill_id' => $billId, 'amount_minor' => $take];
                $amount -= $take;
                $held[0]['left'] -= $take;

                if ($held[0]['left'] === 0) {
                    array_shift($held);
                }
            }

            // More than is held; or an amount below zero, which goes on whole to be refused.
            if ($amount !== 0) {
                $uses[] = ['from_type' => $last['type'] ?? null, 'from_id' => $last['id'] ?? null, 'vendor_bill_id' => $billId, 'amount_minor' => $amount];
                $notCovered += max(0, $amount);
            }
        }

        return ['uses' => $uses, 'not_covered' => $notCovered];
    }

    /**
     * Take off a bill what was applied to it, or return the row that already
     * did (this form's, or one with the same date and reason).
     *
     * @param  string|null  $date  today when left out
     *
     * @throws Refused nothing was written
     */
    public function takeOff(BillApplication|int $application, ?string $date, string $reason, string $requestKey): BillApplication
    {
        RequestKeys::require($requestKey);
        $date = SettlementForms::date($date, Clock::date());
        $reason = trim($reason);
        // Read before the transaction, to know what to lock: none of it ever changes.
        $application = $application instanceof BillApplication ? $application : BillApplication::query()->findOrFail($application);
        self::requireAnApplication($application);
        $contactId = (int) VendorBill::query()->whereKey($application->vendor_bill_id)->value('contact_id');
        $row = ['line' => 1, 'vendor_bill_id' => $application->vendor_bill_id, 'from_type' => $application->from_type, 'from_id' => $application->from_id, 'amount_minor' => $application->amount_minor];

        try {
            return DB::transaction(function () use ($application, $contactId, $row, $date, $reason, $requestKey): BillApplication {
                Contact::query()->whereKey($contactId)->lockForUpdate()->first();
                BillSettlementForms::bills([$row['vendor_bill_id']], true);
                BillSettlementForms::sources([$row], true);
                $this->numbering->holdLedger();
                $first = self::repeatOf($application, $date, $reason, $requestKey);

                if ($first !== null) {
                    return $first;
                }

                $refusals = $this->takeOffRefusals($application, $date, $reason);

                if ($refusals !== []) {
                    throw new Refused($refusals);
                }

                $release = $this->settlements->takeOff($application, $date, $reason, $requestKey);
                History::record(Action::BILL_APPLICATION_TAKEN_OFF, Action::SUBJECT_BILL_APPLICATION, $release->id, null, [
                    'application_id' => $application->id,
                    'contact_id' => $contactId,
                    'vendor_bill_id' => $application->vendor_bill_id,
                    'from_type' => $application->from_type,
                    'from_id' => $application->from_id,
                    'amount_minor' => $application->amount_minor,
                    'applied_date' => $date,
                    'reason' => $reason,
                ]);

                return $release;
            });
        } catch (UniqueConstraintViolationException $collision) {
            return self::repeatOf($application, $date, $reason, $requestKey) ?? throw $collision;
        }
    }

    /**
     * Why something can't be taken off a bill on a date: every reason takeOff() would give now, writing nothing and
     * locking nothing. With no reason given (null) the reason is not asked about.
     *
     * @return list<Refusal>
     */
    public function refusalsOn(BillApplication $application, string $date, ?string $reason = null): array
    {
        self::requireAnApplication($application);
        $first = BillApplication::query()->where('releases_application_id', $application->id)->first();

        return $first !== null ? self::alreadyTakenOff($first)->refusals() : $this->takeOffRefusals($application, $date, $reason === null ? null : trim($reason));
    }

    /**
     * The form's date, and every refusal in the order of the class's step 2.
     *
     * @param  array<string, mixed>  $fields
     * @param  list<array{line: int, vendor_bill_id: int|null, from_type: string|null, from_id: int|null, amount_minor: int|null}>  $rows
     * @param  Collection<int, VendorBill>  $bills
     * @param  array<string, BillPayment|VendorCredit>  $sources
     * @return array{0: string|null, 1: list<Refusal>}
     */
    private function read(array $fields, ?int $contactId, ?Contact $contact, array $rows, Collection $bills, array $sources): array
    {
        [$date, $refusedDate] = BillForms::date($fields['applied_date'] ?? null, Clock::date());

        return [$date, [
            ...BillForms::vendor($contactId, $contact, false),
            ...$refusedDate,
            ...$this->forms->dates($date, 'a use of a credit', 'the use'),
            ...($rows === [] ? [Refusal::of(Reasons::NOTHING_APPLIED, 'Give an amount to use on at least one bill.')] : []),
            ...($contact === null || $date === null ? [] : [
                ...$this->forms->onBills($contact->id, $date, $rows, $bills),
                ...$this->forms->fromSources($contact->id, $date, $rows, $sources, Reasons::APPLICATION_OVER_CREDIT, true),
            ]),
        ]];
    }

    /** @return list<Refusal> */
    private function takeOffRefusals(BillApplication $application, string $date, ?string $reason): array
    {
        $refusals = [];

        if ($reason === '') {
            $refusals[] = Refusal::of(Reasons::REASON_REQUIRED, 'Give the reason for taking it off.');
        } elseif ($reason !== null && mb_strlen($reason) > BillSettlements::REASON_LIMIT) {
            $refusals[] = Refusal::of(Reasons::TOO_LONG, 'The reason is at most '.BillSettlements::REASON_LIMIT.' characters.');
        }

        array_push($refusals, ...$this->forms->dates($date, 'taking it off', 'this'));
        $applied = Dates::plain((string) $application->applied_date);

        if ($date < $applied) {
            $refusals[] = Refusal::of(Reasons::RELEASE_BEFORE_APPLICATION, sprintf('It was applied on %s. Take it off on or after that.', Dates::words($applied)));
        }

        return $refusals;
    }

    /**
     * The row that answers this request when one exists: the one the same form wrote, or the one that took the
     * application off with the same date and reason.
     *
     * @throws Refused application_already_released
     */
    private static function repeatOf(BillApplication $application, string $date, string $reason, string $requestKey): ?BillApplication
    {
        $byKey = BillApplication::query()->where('request_key', $requestKey)->orderBy('line_no')->first();

        if ($byKey !== null) {
            if ($byKey->releases_application_id !== $application->id) {
                throw new InvalidArgumentException('That request key was used for something else that was applied or taken off.');
            }

            return $byKey;
        }

        $first = BillApplication::query()->where('releases_application_id', $application->id)->first();

        if ($first === null || (Dates::plain((string) $first->applied_date) === $date && $first->reason === $reason)) {
            return $first;
        }

        throw self::alreadyTakenOff($first);
    }

    private static function alreadyTakenOff(BillApplication $first): Refused
    {
        return Refused::because(Reasons::APPLICATION_ALREADY_RELEASED, sprintf('It was taken off already, on %s: %s', Dates::words(Dates::plain((string) $first->applied_date)), $first->reason));
    }

    /** Only an application is taken off; a row that takes one off is not (apply it again instead). */
    private static function requireAnApplication(BillApplication $application): void
    {
        if ($application->releases_application_id !== null) {
            throw new InvalidArgumentException("Row {$application->id} takes application {$application->releases_application_id} off a bill: it is not one itself.");
        }
    }

    /**
     * What a form already used, if anything: a plain read, as BillForms::byRequestKey() is. The rows a payment, a credit
     * or a void wrote have its key, so a key one of those used is a fault, never an answer.
     *
     * @return non-empty-list<BillApplication>|null
     */
    private static function byRequestKey(string $requestKey): ?array
    {
        $rows = array_values(BillApplication::query()->where('request_key', $requestKey)->orderBy('line_no')->get()->all());

        if ($rows === []) {
            return null;
        }

        if ($rows[0]->releases_application_id !== null || BillPayment::query()->where('request_key', $requestKey)->exists() || VendorCredit::query()->where('request_key', $requestKey)->exists()) {
            throw new LogicException('The request key was used by another form that applied something to a bill or took it off.');
        }

        return $rows;
    }

    /**
     * @param  list<array{line: int, vendor_bill_id: int|null, from_type: string|null, from_id: int|null, amount_minor: int|null}>  $rows
     * @return non-empty-list<BillApplication>
     */
    private function write(int $contactId, string $date, array $rows, string $requestKey): array
    {
        $uses = [];

        foreach ($rows as $index => $row) {
            $uses[] = $this->settlements->apply((int) $row['vendor_bill_id'], (string) $row['from_type'], (int) $row['from_id'], (int) $row['amount_minor'], $date, $requestKey, $index + 1);
        }

        if ($uses === []) {
            throw new LogicException('A use of a credit has at least one row.');
        }

        History::record(Action::VENDOR_CREDIT_USED, Action::SUBJECT_BILL_APPLICATION, $uses[0]->id, null, [
            'contact_id' => $contactId,
            'applied_date' => $date,
            'applications' => array_map(static fn (BillApplication $of): array => [
                'application_id' => $of->id, 'vendor_bill_id' => $of->vendor_bill_id, 'from_type' => $of->from_type, 'from_id' => $of->from_id, 'amount_minor' => $of->amount_minor,
            ], $uses),
        ]);

        return $uses;
    }
}
