<?php

namespace App\Bills;

use Anvil\Core\Clock;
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
use App\Models\Contact;
use App\Models\DocumentVoid;
use App\Models\LedgerAccount;
use App\Models\VendorBill;
use App\Models\VendorBillLine;
use App\Recurring\CopyAnswers;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Bills (the bills plan's sections A and H): what a vendor charges, to be paid
 * later. Recording one says what is owed; no money moves. What was owed before
 * the payables start date is CarriedIn's.
 *
 * One database transaction, all or nothing (the caller's when one is open,
 * which must have read nothing before):
 *  1. The locks, in the order every writer keeps: the vendor's contact row,
 *     then the voided bill a copy names, then the ledger's writer lock.
 *     Nothing is read before them. Then the request key: a bill already
 *     recorded with it is returned, so the same form sent twice is one bill,
 *     before its number is looked at and found to be used.
 *  2. Every refusal at once, nothing written: the vendor (none, one that does
 *     not exist, or is retired); the bill a copy names; the date (not a date,
 *     no payables start date yet or before it, closed books, before the
 *     books' start); the due date (not a date, or before the bill's); the
 *     vendor's number and the memo not too long; the same number on another
 *     bill of the vendor that is not void, unless "This is another bill" is
 *     ticked; the total above zero; an account with the payables role; and
 *     the lines (ExpenseForms::lines(), on the accounts BillAccounts allows).
 *  3. The entry, the row, its lines and one history line, and the files given
 *     with the form. A contact that was not a vendor becomes one, with a
 *     history line of its own.
 *
 * The entry: payables is always line 1, down by the total; then one ledger
 * line for each line of the form, in its order, never added together by
 * account, each with its memo. The vendor is named on every line.
 *
 * The vendor's number is kept as it was written and may be left out. A copy
 * ("Void and copy", BillVoids) is a bill like any other that names the voided
 * bill it corrects; only a void bill can be named, or both would count. When
 * the voided bill answers a schedule's date, the copy answers it from then on
 * (App\Recurring\CopyAnswers), and the schedule's row is locked before the rest.
 */
final class Bills
{
    public const SOURCE_TYPE = VendorBill::DOCUMENT_TYPE;

    public function __construct(
        private readonly Numbering $numbering,
        private readonly Posting $posting,
        private readonly Contacts $contacts,
        private readonly BillForms $forms,
        private readonly ExpenseForms $amounts,
        private readonly Receipts $receipts,
        private readonly CopyAnswers $copies,
    ) {}

    /**
     * Record a bill, or return the one this form already recorded.
     * $fields: ['contact_id' => int (the vendor), 'number' => ?string (the
     * vendor's own), 'another_bill' => ?bool (the tick), 'bill_date' =>
     * ?'YYYY-MM-DD' (today when left out), 'due_date' => ?'YYYY-MM-DD' (from
     * the vendor's terms when left out), 'total_minor' => int, 'memo' =>
     * ?string, 'lines' => [['account_id' => int, 'amount_minor' => int,
     * 'memo' => ?string], ...], 'copied_from_vendor_bill_id' => ?int (the
     * voided bill this one corrects), 'receipts' and 'keep_receipts' as
     * App\Expenses\Expenses::record() takes them].
     *
     * @param  array<string, mixed>  $fields
     *
     * @throws Refused nothing was written
     */
    public function record(array $fields, string $requestKey): VendorBill
    {
        RequestKeys::require($requestKey);
        $contactId = ExpenseForms::id($fields['contact_id'] ?? null);
        $copiedId = ExpenseForms::id($fields['copied_from_vendor_bill_id'] ?? null);
        [$files, $refusedFiles] = $this->receipts->given($fields['receipts'] ?? null);
        $answered = $this->copies->named(VendorBill::DOCUMENT_TYPE, $copiedId);

        try {
            return DB::transaction(function () use ($contactId, $copiedId, $fields, $requestKey, $files, $refusedFiles, $answered): VendorBill {
                $schedule = $this->copies->hold($answered);
                $contact = $contactId === null ? null : Contact::query()->whereKey($contactId)->lockForUpdate()->first();
                $copied = $copiedId === null ? null : VendorBill::query()->whereKey($copiedId)->lockForUpdate()->first();
                $this->numbering->holdLedger();
                $existing = BillForms::byRequestKey($requestKey, VendorBill::KIND_BILL);

                if ($existing !== null) {
                    return $existing;
                }

                $read = $this->read($fields, $contactId, $contact, $copiedId, $copied);
                [$files, $refusedKept] = $this->receipts->withKept($fields['keep_receipts'] ?? null, $copied, $files);
                $refusals = [...$read['refusals'], ...$refusedFiles, ...$refusedKept];

                if ($refusals !== []) {
                    throw new Refused($refusals);
                }

                /** @var Contact $contact */
                $bill = $this->write($contact, $read, $copied, $files, $requestKey);
                $this->copies->answer($answered, $schedule, $bill->id);

                return $bill;
            });
        } catch (UniqueConstraintViolationException $collision) {
            return BillForms::byRequestKey($requestKey, VendorBill::KIND_BILL) ?? throw $collision;
        }
    }

    /**
     * What record() would do with this form now, writing nothing and locking nothing, for the question a form asks
     * before it records; record() checks again. The files given with the form are not looked at; those a copy keeps are.
     *
     *  - refusals: every one record() would give;
     *  - lines: what its entry would post, payables first; none when it is refused;
     *  - due_date: as typed or from the vendor's terms, also when the form is refused, or null when it can't be told;
     *  - same_number: the vendor's bill that already has the number, ticked or not;
     *  - notices: what the person should know before saying yes, in sentences.
     *
     * @param  array<string, mixed>  $fields  as record() takes them
     * @return array{refusals: list<Refusal>, lines: list<LineInput>, due_date: string|null, same_number: VendorBill|null, notices: list<string>}
     */
    public function preview(array $fields): array
    {
        $contactId = ExpenseForms::id($fields['contact_id'] ?? null);
        $copiedId = ExpenseForms::id($fields['copied_from_vendor_bill_id'] ?? null);
        $contact = $contactId === null ? null : Contact::query()->find($contactId);
        $copied = $copiedId === null ? null : VendorBill::query()->find($copiedId);
        $read = $this->read($fields, $contactId, $contact, $copiedId, $copied);
        $refusals = [...$read['refusals'], ...$this->receipts->withKept($fields['keep_receipts'] ?? null, $copied, [])[1]];

        return [
            'refusals' => $refusals,
            'lines' => $refusals === [] ? self::lines((int) $read['payables'], (int) $contactId, (int) $read['values']['total_minor'], $read['rows']) : [],
            'due_date' => $read['values']['due_date'],
            'same_number' => $read['same_number'],
            'notices' => $refusals === [] ? self::notices($contact, $read['same_number'], $copied) : [],
        ];
    }

    /**
     * The form read whole, with every refusal but its files', in the order of the class's step 2.
     *
     * @param  array<string, mixed>  $fields
     * @return array{values: array{number: string|null, bill_date: string|null, due_date: string|null, total_minor: int|null, memo: string|null}, rows: list<array{account_id: int|null, amount_minor: int|null, memo: string|null}>, payables: int|null, same_number: VendorBill|null, refusals: list<Refusal>}
     */
    private function read(array $fields, ?int $contactId, ?Contact $contact, ?int $copiedId, ?VendorBill $copied): array
    {
        $number = SettlementForms::text($fields['number'] ?? null);
        $memo = SettlementForms::text($fields['memo'] ?? null);
        $total = SettlementForms::integer($fields['total_minor'] ?? null);
        $rows = ExpenseForms::rows($fields['lines'] ?? null);
        [$date, $refusedDate] = BillForms::date($fields['bill_date'] ?? null, Clock::date());
        [$due, $refusedDue] = $this->forms->due($fields['due_date'] ?? null, $contact, $date);
        $same = BillForms::sameNumber($contact, $number);
        $payables = LedgerAccount::query()->where('role', 'payables')->value('id');

        return [
            'values' => ['number' => $number, 'bill_date' => $date, 'due_date' => $due, 'total_minor' => $total, 'memo' => $memo],
            'rows' => $rows,
            'payables' => $payables === null ? null : (int) $payables,
            'same_number' => $same,
            'refusals' => [
                ...BillForms::vendor($contactId, $contact, true),
                ...($copiedId === null ? [] : self::copied($copied)),
                ...$refusedDate,
                ...$this->forms->fromStart($date, 'the bill'),
                ...($date === null ? [] : $this->amounts->dates($date, 'a bill')),
                ...$refusedDue,
                ...BillForms::numberAndMemo($number, $memo),
                ...BillForms::duplicate($same, $contact, BillForms::isAnother($fields['another_bill'] ?? null)),
                ...$this->amounts->amount($total),
                ...($payables === null ? [Refusal::of(Reasons::NO_PAYABLES_ACCOUNT)] : []),
                ...$this->amounts->lines($rows, $total, false, 'bill', accountRefusals: BillAccounts::refusals(...)),
            ],
        ];
    }

    /** @return list<Refusal> the bill a copy names: a bill that was recorded here, and void */
    private static function copied(?VendorBill $bill): array
    {
        return match (true) {
            $bill === null => [Refusal::of(Reasons::COPY_LINK_NOT_ALLOWED, 'The bill this is a copy of does not exist.')],
            $bill->isCarriedIn() => [Refusal::of(Reasons::COPY_LINK_NOT_ALLOWED, "{$bill->label()} was carried in, so a bill can't be a copy of it.")],
            ! DocumentVoid::query()->where('document_type', VendorBill::DOCUMENT_TYPE)->where('document_id', $bill->id)->exists() => [Refusal::of(Reasons::COPY_LINK_NOT_ALLOWED, "{$bill->label()} is not void, so both would count. Void it first, then record the copy.")],
            default => [],
        };
    }

    /** @return list<string> */
    private static function notices(?Contact $contact, ?VendorBill $same, ?VendorBill $copied): array
    {
        return array_values(array_filter([
            $contact === null || $contact->is_vendor ? null : "{$contact->name} is marked a vendor when it is recorded.",
            $same === null ? null : "{$same->label()} from {$contact?->name} has the number {$same->number} too: this is recorded as another bill.",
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
            new LineInput($payables, -$total, $contactId),
            ...array_map(static fn (array $row): LineInput => new LineInput((int) $row['account_id'], (int) $row['amount_minor'], $contactId, $row['memo']), $rows),
        ];
    }

    /**
     * @param  array{values: array<string, mixed>, rows: list<array{account_id: int|null, amount_minor: int|null, memo: string|null}>, payables: int|null, same_number: VendorBill|null, refusals: list<Refusal>}  $read  with nothing refused
     * @param  list<ReceiptFile>  $files
     */
    private function write(Contact $contact, array $read, ?VendorBill $copied, array $files, string $requestKey): VendorBill
    {
        ['values' => $values, 'rows' => $rows] = $read;
        $batch = History::batch();

        if (! $contact->is_vendor) {
            $this->contacts->change($contact, ['is_vendor' => true], $batch);
        }

        $bill = new VendorBill($values + [
            'kind' => VendorBill::KIND_BILL,
            'contact_id' => $contact->id,
            'copied_from_vendor_bill_id' => $copied?->id,
            'request_key' => $requestKey,
            'recorded_at' => Clock::utc(),
            'recorded_by' => auth()->id(),
        ]);

        // Insert-only, so written once, whole; its entry names the id, so it is chosen first, under the ledger's lock.
        $bill->id = DocumentIds::next(VendorBill::class);

        $entry = $this->posting->post(new EntryInput(
            new Source(self::SOURCE_TYPE, $bill->id, 'recorded'),
            $values['bill_date'],
            mb_substr("{$bill->label()}, {$contact->name}", 0, 500),
            'vendor_bill',
            self::lines((int) $read['payables'], $contact->id, $values['total_minor'], $rows),
        ), [], $batch);

        if (! $entry->wasRecentlyCreated) {
            throw new LogicException("An entry for bill {$bill->id} was posted already.");
        }

        $bill->entry_id = $entry->id;
        $bill->save();

        foreach ($rows as $index => $row) {
            VendorBillLine::query()->create(['vendor_bill_id' => $bill->id, 'line_no' => $index + 1] + $row);
        }

        History::record(Action::VENDOR_BILL_RECORDED, Action::SUBJECT_VENDOR_BILL, $bill->id, null, [
            'contact_id' => $contact->id,
            ...array_diff_key($values, ['memo' => true]),
            ...($copied === null ? [] : ['copied_from_vendor_bill_id' => $copied->id]),
            ...($read['same_number'] === null ? [] : ['same_number_as' => $read['same_number']->id]),
            'entry' => $entry->number,
            'lines' => array_map(static fn (array $row): array => ['account_id' => $row['account_id'], 'amount_minor' => $row['amount_minor']], $rows),
        ], $batch);

        $this->receipts->keepWith($bill, $files, $requestKey, $batch);

        return $bill;
    }
}
