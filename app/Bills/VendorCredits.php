<?php

namespace App\Bills;

use Anvil\Core\Clock;
use Anvil\Core\Money;
use App\Contacts\Contacts;
use App\Expenses\ExpenseForms;
use App\Expenses\ReceiptFile;
use App\Expenses\Receipts;
use App\History\Action;
use App\History\History;
use App\Invoicing\DocumentIds;
use App\Invoicing\RequestKeys;
use App\Invoicing\SettlementForms;
use App\Ledger\EntryInput;
use App\Ledger\LineInput;
use App\Ledger\Numbering;
use App\Ledger\Posting;
use App\Ledger\Reasons;
use App\Ledger\Refusal;
use App\Ledger\Refused;
use App\Ledger\Source;
use App\Models\BillApplication;
use App\Models\Contact;
use App\Models\LedgerAccount;
use App\Models\VendorBill;
use App\Models\VendorCredit;
use App\Models\VendorCreditLine;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Vendor credits (the bills plan's sections C and H): a bill turned around,
 * what a vendor takes off for goods sent back, a rebate or a mistake, for one
 * of its bills or for none. What it gave before the payables start date is
 * CarriedIn's.
 *
 * A credit for a bill is applied to it at once, on the credit's own date, up
 * to what the bill is still owed; the rest is left, to be used on another bill
 * (CreditUses) or paid back (VendorCreditRefunds), as all of a credit for no
 * bill is. The credits for one bill, void ones left out, never come to more
 * than the bill.
 *
 * One database transaction, all or nothing (the caller's when one is open,
 * which must have read nothing before):
 *  1. The locks, in the order every writer keeps: the vendor's contact row,
 *     the bill it is for, the voided credit a copy names, then the ledger's
 *     writer lock. Nothing is read before them. Then the request key: a credit
 *     already recorded with it is returned, so the same form sent twice is one
 *     credit.
 *  2. Every refusal at once, nothing written: the vendor (none, or one that
 *     does not exist; a retired one may still give a credit); the credit a
 *     copy names; the date (not a date, before the payables start date or none
 *     set, closed books, before the books' start); the bill (not the
 *     vendor's, void, or dated later); the vendor's number and the memo not
 *     too long; the total above zero; more than the bill, with its other
 *     credits; an account with the payables role; and the lines, as a bill's.
 *  3. The entry, the row, its lines, its application to its bill if any, and
 *     one history line, and the files given with the form. A contact that was
 *     not a vendor becomes one, with a history line of its own.
 *
 * The entry: payables is always line 1, up by the total; then one ledger line
 * for each line of the form, down by its amount, each with its memo. The
 * vendor is named on every line.
 *
 * The vendor's number is not looked for among its other credits. A copy ("Void
 * and copy", BillVoids) is a credit like any other that names the voided one
 * it corrects.
 */
final class VendorCredits
{
    public const SOURCE_TYPE = VendorCredit::DOCUMENT_TYPE;

    public function __construct(
        private readonly Numbering $numbering,
        private readonly Posting $posting,
        private readonly Contacts $contacts,
        private readonly ExpenseForms $amounts,
        private readonly Receipts $receipts,
        private readonly BillSettlements $settlements,
        private readonly BillSettlementForms $forms,
    ) {}

    /**
     * Record a vendor credit, or return the one this form already recorded.
     * $fields: ['contact_id' => int (the vendor), 'number' => ?string (the
     * vendor's own), 'credit_date' => ?'YYYY-MM-DD' (today when left out),
     * 'vendor_bill_id' => ?int (the bill it is for), 'total_minor' => int,
     * 'memo' => ?string, 'lines' => [['account_id' => int, 'amount_minor' =>
     * int, 'memo' => ?string], ...], 'copied_from_vendor_credit_id' => ?int
     * (the voided credit this one corrects), 'receipts' and 'keep_receipts' as
     * App\Expenses\Expenses::record() takes them].
     *
     * @param  array<string, mixed>  $fields
     *
     * @throws Refused nothing was written
     */
    public function record(array $fields, string $requestKey): VendorCredit
    {
        RequestKeys::require($requestKey);
        $contactId = ExpenseForms::id($fields['contact_id'] ?? null);
        $billId = ExpenseForms::id($fields['vendor_bill_id'] ?? null);
        $copiedId = ExpenseForms::id($fields['copied_from_vendor_credit_id'] ?? null);
        [$files, $refusedFiles] = $this->receipts->given($fields['receipts'] ?? null);

        try {
            return DB::transaction(function () use ($contactId, $billId, $copiedId, $fields, $requestKey, $files, $refusedFiles): VendorCredit {
                $contact = $contactId === null ? null : Contact::query()->whereKey($contactId)->lockForUpdate()->first();
                $bill = $billId === null ? null : VendorBill::query()->whereKey($billId)->lockForUpdate()->first();
                $copied = $copiedId === null ? null : VendorCredit::query()->whereKey($copiedId)->lockForUpdate()->first();
                $this->numbering->holdLedger();
                $existing = BillForms::creditByRequestKey($requestKey, VendorCredit::KIND_VENDOR_CREDIT);

                if ($existing !== null) {
                    return $existing;
                }

                $read = $this->read($fields, $contactId, $contact, $billId, $bill, $copiedId, $copied);
                [$files, $refusedKept] = $this->receipts->withKept($fields['keep_receipts'] ?? null, $copied, $files);
                $refusals = [...$read['refusals'], ...$refusedFiles, ...$refusedKept];

                if ($refusals !== []) {
                    throw new Refused($refusals);
                }

                /** @var Contact $contact */
                return $this->write($contact, $read, $bill, $copied, $files, $requestKey);
            });
        } catch (UniqueConstraintViolationException $collision) {
            return BillForms::creditByRequestKey($requestKey, VendorCredit::KIND_VENDOR_CREDIT) ?? throw $collision;
        }
    }

    /**
     * The bills of a vendor a credit may still be for, for its form to offer: not void, and not credited whole
     * already, the newest first; paid ones and carried-in ones too. Each with the credits it has and the most one more
     * can be of.
     *
     * @return list<array{bill: VendorBill, credits: list<VendorCredit>, credited_minor: int, room_minor: int}>
     */
    public function billsFor(int $contactId): array
    {
        $bills = VendorBill::query()->where('contact_id', $contactId)->orderByDesc('bill_date')->orderByDesc('id')->get();
        $voids = BillSettlements::voidDates(VendorBill::DOCUMENT_TYPE, $bills->modelKeys());
        $rows = [];

        foreach ($bills as $bill) {
            $credits = isset($voids[$bill->id]) ? [] : $this->settlements->creditsFor($bill->id);
            $credited = array_sum(array_map(static fn (VendorCredit $credit): int => $credit->total_minor, $credits));

            if (! isset($voids[$bill->id]) && $credited < $bill->total_minor) {
                $rows[] = ['bill' => $bill, 'credits' => $credits, 'credited_minor' => $credited, 'room_minor' => $bill->total_minor - $credited];
            }
        }

        return $rows;
    }

    /**
     * What record() would do with this form now, writing nothing and locking nothing, for the question a form asks
     * before it records; record() checks again. The files given with the form are not looked at; those a copy keeps are.
     *
     *  - refusals: every one record() would give;
     *  - lines: what its entry would post, payables first; none when it is refused;
     *  - applied_minor: what it would take off its bill at once; 0 when it is refused;
     *  - notices: what the person should know before saying yes, in sentences.
     *
     * @param  array<string, mixed>  $fields  as record() takes them
     * @return array{refusals: list<Refusal>, lines: list<LineInput>, applied_minor: int, notices: list<string>}
     */
    public function preview(array $fields): array
    {
        $contactId = ExpenseForms::id($fields['contact_id'] ?? null);
        $billId = ExpenseForms::id($fields['vendor_bill_id'] ?? null);
        $copiedId = ExpenseForms::id($fields['copied_from_vendor_credit_id'] ?? null);
        $contact = $contactId === null ? null : Contact::query()->find($contactId);
        $bill = $billId === null ? null : VendorBill::query()->find($billId);
        $copied = $copiedId === null ? null : VendorCredit::query()->find($copiedId);
        $read = $this->read($fields, $contactId, $contact, $billId, $bill, $copiedId, $copied);
        $refusals = [...$read['refusals'], ...$this->receipts->withKept($fields['keep_receipts'] ?? null, $copied, [])[1]];

        if ($refusals !== []) {
            return ['refusals' => $refusals, 'lines' => [], 'applied_minor' => 0, 'notices' => []];
        }

        $total = (int) $read['values']['total_minor'];
        $applied = $this->forItsBill($bill, (string) $read['values']['credit_date'], $total);

        return [
            'refusals' => [],
            'lines' => self::lines((int) $read['payables'], (int) $contactId, $total, $read['rows']),
            'applied_minor' => $applied,
            'notices' => self::notices($contact, $bill, $applied, $total - $applied, $copied),
        ];
    }

    /**
     * The form read whole, with every refusal but its files', in the order of the class's step 2.
     *
     * @param  array<string, mixed>  $fields
     * @return array{values: array{number: string|null, credit_date: string|null, total_minor: int|null, memo: string|null}, rows: list<array{account_id: int|null, amount_minor: int|null, memo: string|null}>, payables: int|null, refusals: list<Refusal>}
     */
    private function read(array $fields, ?int $contactId, ?Contact $contact, ?int $billId, ?VendorBill $bill, ?int $copiedId, ?VendorCredit $copied): array
    {
        $number = SettlementForms::text($fields['number'] ?? null);
        $memo = SettlementForms::text($fields['memo'] ?? null);
        $total = SettlementForms::integer($fields['total_minor'] ?? null);
        $rows = ExpenseForms::rows($fields['lines'] ?? null);
        [$date, $refusedDate] = BillForms::date($fields['credit_date'] ?? null, Clock::date());
        $payables = LedgerAccount::query()->where('role', 'payables')->value('id');

        return [
            'values' => ['number' => $number, 'credit_date' => $date, 'total_minor' => $total, 'memo' => $memo],
            'rows' => $rows,
            'payables' => $payables === null ? null : (int) $payables,
            'refusals' => [
                ...BillForms::vendor($contactId, $contact, false),
                ...($copiedId === null ? [] : self::copied($copied)),
                ...$refusedDate,
                ...$this->forms->dates($date, 'a credit', 'the credit'),
                ...($billId === null || $contact === null ? [] : self::bill($contact, $bill, $date)),
                ...BillForms::numberAndMemo($number, $memo),
                ...$this->amounts->amount($total),
                ...($bill === null || $bill->contact_id !== $contact?->id ? [] : $this->overItsBill($bill, $total)),
                ...($payables === null ? [Refusal::of(Reasons::NO_PAYABLES_ACCOUNT, 'No account holds the payables role, so the credit has nowhere to take off what is owed.')] : []),
                ...$this->amounts->lines($rows, $total, false, 'credit', accountRefusals: BillAccounts::creditRefusals(...)),
            ],
        ];
    }

    /** @return list<Refusal> the bill it is for: the vendor's, not void, and not dated after it */
    private static function bill(Contact $contact, ?VendorBill $bill, ?string $date): array
    {
        return $bill === null || $bill->contact_id !== $contact->id
            ? [Refusal::of(Reasons::BILL_OTHER_VENDOR, $bill === null ? 'The bill this credit is for does not exist.' : "{$bill->label()} is not one of {$contact->name}'s.")]
            : [...BillSettlementForms::billVoid($bill), ...($date === null ? [] : BillSettlementForms::beforeBill($bill, $date))];
    }

    /** @return list<Refusal> the credits for one bill, this one with them, are at most the bill */
    private function overItsBill(VendorBill $bill, ?int $total): array
    {
        $before = $this->settlements->creditsFor($bill->id);
        $sum = array_sum(array_map(static fn (VendorCredit $credit): int => $credit->total_minor, $before)) + (int) $total;

        if ($total === null || $total <= 0 || $sum <= $bill->total_minor) {
            return [];
        }

        $over = Money::ofMinor($sum - $bill->total_minor)->format();

        return [Refusal::of(Reasons::CREDIT_OVER_BILL, $before === []
            ? sprintf('The credit is %s more than %s, which is of %s.', $over, $bill->label(), $bill->total()->format())
            : sprintf('With %s, the credits for %s would come to %s, %s more than the bill of %s.', BillSettlements::list(array_map(static fn (VendorCredit $credit): string => $credit->label(), $before)), $bill->label(), Money::ofMinor($sum)->format(), $over, $bill->total()->format()))];
    }

    /** @return list<Refusal> the credit a copy names: one that was recorded here, and is void */
    private static function copied(?VendorCredit $credit): array
    {
        return match (true) {
            $credit === null => [Refusal::of(Reasons::COPY_LINK_NOT_ALLOWED, 'The credit this is a copy of does not exist.')],
            $credit->isCarriedIn() => [Refusal::of(Reasons::COPY_LINK_NOT_ALLOWED, "{$credit->label()} was carried in, so a credit can't be a copy of it.")],
            BillSettlements::voidDate(VendorCredit::DOCUMENT_TYPE, $credit->id) === null => [Refusal::of(Reasons::COPY_LINK_NOT_ALLOWED, "{$credit->label()} is not void, so both would count. Void it first, then record the copy.")],
            default => [],
        };
    }

    /** What of the credit goes on its bill at once: all of it, up to what the bill is owed that day and every later one. */
    private function forItsBill(?VendorBill $bill, string $date, int $total): int
    {
        return $bill === null ? 0 : max(0, min($total, $this->settlements->lowestOwedFrom($bill, $date)));
    }

    /** @return list<string> */
    private static function notices(?Contact $contact, ?VendorBill $bill, int $applied, int $left, ?VendorCredit $copied): array
    {
        return array_values(array_filter([
            $contact === null || $contact->is_vendor ? null : "{$contact->name} is marked a vendor when it is recorded.",
            $applied === 0 ? null : Money::ofMinor($applied)->format()." is applied to {$bill?->label()}.",
            $left === 0 ? null : Money::ofMinor($left)->format()." is kept as a credit with {$contact?->name}.",
            $copied === null ? null : "It is kept as the copy of {$copied->label()}, which is void.",
        ]));
    }

    /**
     * The entry's lines (see the class): what write() posts, and what preview() shows.
     *
     * @param  list<array{account_id: int|null, amount_minor: int|null, memo: string|null}>  $rows
     * @return list<LineInput>
     */
    private static function lines(int $payables, int $contactId, int $total, array $rows): array
    {
        return [
            new LineInput($payables, $total, $contactId),
            ...array_map(static fn (array $row): LineInput => new LineInput((int) $row['account_id'], -(int) $row['amount_minor'], $contactId, $row['memo']), $rows),
        ];
    }

    /**
     * @param  array{values: array<string, mixed>, rows: list<array{account_id: int|null, amount_minor: int|null, memo: string|null}>, payables: int|null, refusals: list<Refusal>}  $read  with nothing refused
     * @param  list<ReceiptFile>  $files
     */
    private function write(Contact $contact, array $read, ?VendorBill $bill, ?VendorCredit $copied, array $files, string $requestKey): VendorCredit
    {
        ['values' => $values, 'rows' => $rows] = $read;
        $applied = $this->forItsBill($bill, $values['credit_date'], $values['total_minor']);
        $batch = History::batch();

        if (! $contact->is_vendor) {
            $this->contacts->change($contact, ['is_vendor' => true], $batch);
        }

        $credit = new VendorCredit($values + [
            'kind' => VendorCredit::KIND_VENDOR_CREDIT,
            'contact_id' => $contact->id,
            'vendor_bill_id' => $bill?->id,
            'copied_from_vendor_credit_id' => $copied?->id,
            'request_key' => $requestKey,
            'recorded_at' => Clock::utc(),
            'recorded_by' => auth()->id(),
        ]);

        // Insert-only, so written once, whole; its entry names the id, so it is chosen first, under the ledger's lock.
        $credit->id = DocumentIds::next(VendorCredit::class);

        $entry = $this->posting->post(new EntryInput(
            new Source(self::SOURCE_TYPE, $credit->id, 'recorded'),
            $values['credit_date'],
            mb_substr("{$credit->label()}, {$contact->name}", 0, 500),
            'vendor_credit',
            self::lines((int) $read['payables'], $contact->id, $values['total_minor'], $rows),
        ), [], $batch);

        if (! $entry->wasRecentlyCreated) {
            throw new LogicException("An entry for vendor credit {$credit->id} was posted already.");
        }

        $credit->entry_id = $entry->id;
        $credit->save();

        foreach ($rows as $index => $row) {
            VendorCreditLine::query()->create(['vendor_credit_id' => $credit->id, 'line_no' => $index + 1] + $row);
        }

        $application = $bill === null || $applied === 0 ? null : $this->settlements->apply($bill->id, BillApplication::FROM_CREDIT, $credit->id, $applied, $values['credit_date'], $requestKey, 1);

        History::record(Action::VENDOR_CREDIT_RECORDED, Action::SUBJECT_VENDOR_CREDIT, $credit->id, null, [
            'contact_id' => $contact->id,
            ...array_diff_key($values, ['memo' => true]),
            ...($bill === null ? [] : ['vendor_bill_id' => $bill->id]),
            ...($copied === null ? [] : ['copied_from_vendor_credit_id' => $copied->id]),
            'entry' => $entry->number,
            'lines' => array_map(static fn (array $row): array => ['account_id' => $row['account_id'], 'amount_minor' => $row['amount_minor']], $rows),
            'applications' => $application === null ? [] : [['application_id' => $application->id, 'vendor_bill_id' => $application->vendor_bill_id, 'amount_minor' => $application->amount_minor]],
            'kept_as_credit_minor' => $values['total_minor'] - $applied,
        ], $batch);

        $this->receipts->keepWith($credit, $files, $requestKey, $batch);

        return $credit;
    }
}
