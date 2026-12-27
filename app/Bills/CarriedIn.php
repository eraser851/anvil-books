<?php

namespace App\Bills;

use Anvil\Core\Clock;
use App\Contacts\Contacts;
use App\Expenses\ExpenseForms;
use App\Expenses\Receipts;
use App\History\Action;
use App\History\History;
use App\Invoicing\DocumentIds;
use App\Invoicing\RequestKeys;
use App\Invoicing\SettlementForms;
use App\Ledger\Numbering;
use App\Ledger\Refusal;
use App\Ledger\Refused;
use App\Models\Contact;
use App\Models\VendorBill;
use App\Models\VendorCredit;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Moving in (the bills plan's section E): the open bills and the vendors'
 * credits from before the payables start date, entered by a form so they can
 * be paid, used and aged like any other. They post nothing: the opening entry
 * or earlier journal entries already hold them on payables, and CarriedInCheck
 * says, vendor by vendor, whether they match.
 *
 * A carried-in bill is a row of vendor_bills of kind "carried_in", with no
 * lines and no entry: the vendor, the vendor's number, the bill's date and due
 * date (from the vendor's terms when left out), a memo, and the amount still
 * owed on it. It may have files. A carried-in vendor credit is such a row of
 * vendor_credits, with what is left of the credit and no bill it is for.
 *
 * Both are dated before the payables start date, which must be set first
 * (no_payables_start_date, carried_in_not_before_start), and entering one
 * fixes it (PayablesSettings). That date is the only rule of the day: closed
 * books do not matter, since nothing posts. A retired vendor's may be entered,
 * since what is owed to it is still to be paid. A bill's number that the
 * vendor has on another bill is refused unless ticked, as Bills refuses it.
 *
 * Neither is ever changed, deleted or voided (carried_in_item): one entered by
 * mistake is cancelled by its opposite, as invoicing's are.
 *
 * Each is one transaction, all or nothing, with the locks in the order every
 * writer keeps: the vendor's contact row, then the ledger's writer lock (so a
 * change of the start date never crosses it, and no two rows choose one id),
 * and only then the request key: the same form sent twice gives one row. One
 * history line each, and one more when the contact becomes a vendor.
 */
final class CarriedIn
{
    public function __construct(
        private readonly Numbering $numbering,
        private readonly Contacts $contacts,
        private readonly BillForms $forms,
        private readonly ExpenseForms $amounts,
        private readonly Receipts $receipts,
    ) {}

    /**
     * Enter a carried-in bill, or return the one this form already entered.
     * $fields: ['contact_id' => int, 'number' => ?string, 'another_bill' =>
     * ?bool, 'bill_date' => 'YYYY-MM-DD', 'due_date' => ?'YYYY-MM-DD',
     * 'total_minor' => int (what is still owed), 'memo' => ?string,
     * 'receipts' => as App\Expenses\Expenses::record() takes them].
     *
     * @param  array<string, mixed>  $fields
     *
     * @throws Refused nothing was written
     */
    public function bill(array $fields, string $requestKey): VendorBill
    {
        [$files, $refusedFiles] = $this->receipts->given($fields['receipts'] ?? null);

        return $this->once($fields, $requestKey, static fn (): ?VendorBill => BillForms::byRequestKey($requestKey, VendorBill::KIND_CARRIED_IN), function (?int $contactId, ?Contact $contact) use ($fields, $requestKey, $files, $refusedFiles): VendorBill {
            [$number, $memo, $total] = self::values($fields);
            [$date, $refusedDate] = BillForms::date($fields['bill_date'] ?? null, null, 'Give the bill\'s date.');
            [$due, $refusedDue] = $this->forms->due($fields['due_date'] ?? null, $contact, $date);
            $same = BillForms::sameNumber($contact, $number);

            self::refuse([
                ...BillForms::vendor($contactId, $contact, false),
                ...$refusedDate,
                ...$this->forms->beforeStart($date, 'bill'),
                ...$refusedDue,
                ...BillForms::numberAndMemo($number, $memo),
                ...BillForms::duplicate($same, $contact, BillForms::isAnother($fields['another_bill'] ?? null)),
                ...$this->amounts->amount($total),
                ...$refusedFiles,
            ]);

            $batch = $this->markedAVendor($contact);
            $bill = new VendorBill([
                'kind' => VendorBill::KIND_CARRIED_IN,
                'contact_id' => $contact?->id,
                'number' => $number,
                'bill_date' => $date,
                'due_date' => $due,
                'total_minor' => $total,
                'memo' => $memo,
                'copied_from_vendor_bill_id' => null,
                'entry_id' => null,
                'request_key' => $requestKey,
                'recorded_at' => Clock::utc(),
                'recorded_by' => auth()->id(),
            ]);
            $bill->id = DocumentIds::next(VendorBill::class);
            $bill->save();

            History::record(Action::CARRIED_IN_BILL_ADDED, Action::SUBJECT_VENDOR_BILL, $bill->id, null, [
                'contact_id' => $contact?->id, 'number' => $number, 'bill_date' => $date, 'due_date' => $due, 'total_minor' => $total,
                ...($same === null ? [] : ['same_number_as' => $same->id]),
            ], $batch);

            $this->receipts->keepWith($bill, $files, $requestKey, $batch);

            return $bill;
        });
    }

    /**
     * Enter a carried-in vendor credit, or return the one this form already
     * entered. $fields: ['contact_id' => int, 'number' => ?string,
     * 'credit_date' => 'YYYY-MM-DD', 'total_minor' => int (what is left of
     * it), 'memo' => ?string].
     *
     * @param  array<string, mixed>  $fields
     *
     * @throws Refused nothing was written
     */
    public function credit(array $fields, string $requestKey): VendorCredit
    {
        return $this->once($fields, $requestKey, static fn (): ?VendorCredit => self::creditByRequestKey($requestKey), function (?int $contactId, ?Contact $contact) use ($fields, $requestKey): VendorCredit {
            [$number, $memo, $total] = self::values($fields);
            [$date, $refusedDate] = BillForms::date($fields['credit_date'] ?? null, null, 'Give the credit\'s date.');

            self::refuse([
                ...BillForms::vendor($contactId, $contact, false),
                ...$refusedDate,
                ...$this->forms->beforeStart($date, 'credit'),
                ...BillForms::numberAndMemo($number, $memo),
                ...$this->amounts->amount($total),
            ]);

            $batch = $this->markedAVendor($contact);
            $credit = new VendorCredit([
                'kind' => VendorCredit::KIND_CARRIED_IN,
                'contact_id' => $contact?->id,
                'number' => $number,
                'credit_date' => $date,
                'vendor_bill_id' => null,
                'total_minor' => $total,
                'memo' => $memo,
                'copied_from_vendor_credit_id' => null,
                'entry_id' => null,
                'request_key' => $requestKey,
                'recorded_at' => Clock::utc(),
                'recorded_by' => auth()->id(),
            ]);
            $credit->id = DocumentIds::next(VendorCredit::class);
            $credit->save();

            History::record(Action::CARRIED_IN_VENDOR_CREDIT_ADDED, Action::SUBJECT_VENDOR_CREDIT, $credit->id, null, [
                'contact_id' => $contact?->id, 'number' => $number, 'credit_date' => $date, 'total_minor' => $total,
            ], $batch);

            return $credit;
        });
    }

    /**
     * The transaction each is: the vendor's lock, the ledger's, the row that answers this request if there is one, then
     * the rules and the row.
     *
     * @template T of VendorBill|VendorCredit
     *
     * @param  array<string, mixed>  $fields
     * @param  Closure(): (T|null)  $existing
     * @param  Closure(int|null, Contact|null): T  $write
     * @return T
     */
    private function once(array $fields, string $requestKey, Closure $existing, Closure $write): VendorBill|VendorCredit
    {
        RequestKeys::require($requestKey);
        $contactId = ExpenseForms::id($fields['contact_id'] ?? null);

        try {
            return DB::transaction(function () use ($contactId, $existing, $write): VendorBill|VendorCredit {
                $contact = $contactId === null ? null : Contact::query()->whereKey($contactId)->lockForUpdate()->first();
                $this->numbering->holdLedger();

                return $existing() ?? $write($contactId, $contact);
            });
        } catch (UniqueConstraintViolationException $collision) {
            return $existing() ?? throw $collision;
        }
    }

    /** The carried-in credit a form entered, if any: a plain read, as BillForms::byRequestKey() is. */
    private static function creditByRequestKey(string $requestKey): ?VendorCredit
    {
        $found = VendorCredit::query()->where('request_key', $requestKey)->first();

        if ($found !== null && ! $found->isCarriedIn()) {
            throw new LogicException("The request key was used by another kind of credit ({$found->kind}).");
        }

        return $found;
    }

    /**
     * @param  array<string, mixed>  $fields
     * @return array{0: string|null, 1: string|null, 2: int|null} the vendor's number, the memo and the amount
     */
    private static function values(array $fields): array
    {
        return [SettlementForms::text($fields['number'] ?? null), SettlementForms::text($fields['memo'] ?? null), SettlementForms::integer($fields['total_minor'] ?? null)];
    }

    /**
     * @param  list<Refusal>  $refusals
     *
     * @throws Refused when there is one
     */
    private static function refuse(array $refusals): void
    {
        if ($refusals !== []) {
            throw new Refused($refusals);
        }
    }

    /** A contact that is not a vendor yet becomes one. The batch its history line and the item's share. */
    private function markedAVendor(?Contact $contact): string
    {
        $batch = History::batch();

        if ($contact !== null && ! $contact->is_vendor) {
            $this->contacts->change($contact, ['is_vendor' => true], $batch);
        }

        return $batch;
    }
}
