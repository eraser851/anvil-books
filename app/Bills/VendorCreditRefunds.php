<?php

namespace App\Bills;

use Anvil\Core\Clock;
use Anvil\Core\Money;
use App\Expenses\ExpenseForms;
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
use App\Models\BillPayment;
use App\Models\Contact;
use App\Models\LedgerAccount;
use App\Models\VendorCredit;
use App\Models\VendorCreditDraw;
use App\Models\VendorCreditRefund;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * A vendor pays back what it holds (the bills plan's sections C and H): money
 * into a bank or card account, drawn from named credits of the vendor, or from
 * what its payments left over. Money back on something paid as an expense is
 * an expense's refund (App\Expenses\VendorRefunds), not this.
 *
 * One database transaction, all or nothing (the caller's when one is open,
 * which must have read nothing before):
 *  1. The locks, in the order every writer keeps: the vendor's contact row,
 *     the payments and then the credits it draws from in id order, then the
 *     ledger's writer lock. Nothing is read before them. Then the request key:
 *     a refund already recorded with it is returned, so the same form sent
 *     twice is one refund.
 *  2. Every refusal at once, nothing written: the vendor (none, or one that
 *     does not exist; a retired one may still pay back); the date (not a date,
 *     before the payables start date or none set, closed books, before the
 *     books' start); the amount above zero, a bank or card account, the
 *     method, the reference and memo not too long; an account with the
 *     payables role; what each credit or payment has left
 *     (BillSettlementForms::fromSources(), refund_over_credit); and draws that
 *     do not add up to the refund.
 *  3. The entry, the row, one draw for each credit or payment, and one history
 *     line. Two rows of the form that name one credit are one draw.
 *
 * The entry: the account it came into is line 1, up by the amount, and
 * payables line 2, down by it. The vendor is named on both.
 *
 * A void of the refund (BillVoids) gives the draws back from the void's date.
 */
final class VendorCreditRefunds
{
    public const SOURCE_TYPE = VendorCreditRefund::DOCUMENT_TYPE;

    public function __construct(
        private readonly Numbering $numbering,
        private readonly Posting $posting,
        private readonly ExpenseForms $amounts,
        private readonly BillSettlements $settlements,
        private readonly BillSettlementForms $forms,
    ) {}

    /**
     * The refund form's first proposal: what the vendor holds on the date, oldest first (BillSettlements::held()), the
     * amount drawn from it in that order, and what is not covered.
     *
     * @return array{rows: list<array{source: BillPayment|VendorCredit, left: int, amount_minor: int}>, not_covered: int}
     */
    public function proposeDraws(int $contactId, string $date, int $amount): array
    {
        $rows = [];
        $rest = max(0, $amount);

        foreach ($this->settlements->held($contactId, $date) as ['source' => $source, 'left' => $left]) {
            $take = min($left, $rest);
            $rest -= $take;
            $rows[] = ['source' => $source, 'left' => $left, 'amount_minor' => $take];
        }

        return ['rows' => $rows, 'not_covered' => $rest];
    }

    /**
     * Record what a vendor paid back, or return the refund this form already
     * recorded. $fields: ['contact_id' => int (the vendor), 'refund_date' =>
     * ?'YYYY-MM-DD' (today when left out), 'account_id' => int (the bank or
     * card account), 'amount_minor' => int, 'method' => one of
     * Expense::METHODS, 'reference' => ?string, 'memo' => ?string, 'draws' =>
     * [['from_type' => BillApplication::FROM_PAYMENT or FROM_CREDIT, 'from_id'
     * => int, 'amount_minor' => int], ...]].
     *
     * @param  array<string, mixed>  $fields
     *
     * @throws Refused nothing was written
     */
    public function record(array $fields, string $requestKey): VendorCreditRefund
    {
        RequestKeys::require($requestKey);
        $contactId = ExpenseForms::id($fields['contact_id'] ?? null);
        $rows = BillSettlementForms::rows($fields['draws'] ?? null);

        try {
            return DB::transaction(function () use ($contactId, $rows, $fields, $requestKey): VendorCreditRefund {
                $contact = $contactId === null ? null : Contact::query()->whereKey($contactId)->lockForUpdate()->first();
                $sources = BillSettlementForms::sources($rows, true);
                $this->numbering->holdLedger();
                $existing = self::byRequestKey($requestKey);

                if ($existing !== null) {
                    return $existing;
                }

                $read = $this->read($fields, $contactId, $contact, $rows, $sources);

                if ($read['refusals'] !== []) {
                    throw new Refused($read['refusals']);
                }

                /** @var Contact $contact */
                return $this->write($contact, $read, $rows, $requestKey);
            });
        } catch (UniqueConstraintViolationException $collision) {
            return self::byRequestKey($requestKey) ?? throw $collision;
        }
    }

    /**
     * What record() would do with this form now, writing nothing and locking nothing, for the question a form asks
     * before it records; record() checks again.
     *
     * @param  array<string, mixed>  $fields  as record() takes them
     * @return array{refusals: list<Refusal>, lines: list<LineInput>} the entry's lines, the account it comes into first; none when it is refused
     */
    public function preview(array $fields): array
    {
        $contactId = ExpenseForms::id($fields['contact_id'] ?? null);
        $rows = BillSettlementForms::rows($fields['draws'] ?? null);
        $contact = $contactId === null ? null : Contact::query()->find($contactId);
        ['values' => $values, 'payables' => $payables, 'refusals' => $refusals] = $this->read($fields, $contactId, $contact, $rows, BillSettlementForms::sources($rows));

        return ['refusals' => $refusals, 'lines' => $refusals === [] ? self::lines((int) $payables, (int) $contactId, (int) $values['account_id'], (int) $values['amount_minor']) : []];
    }

    /**
     * The form read whole, with every refusal, in the order of the class's step 2.
     *
     * @param  array<string, mixed>  $fields
     * @param  list<array{line: int, vendor_bill_id: int|null, from_type: string|null, from_id: int|null, amount_minor: int|null}>  $rows
     * @param  array<string, BillPayment|VendorCredit>  $sources
     * @return array{values: array{refund_date: string|null, account_id: int|null, amount_minor: int|null, method: string|null, reference: string|null, memo: string|null}, payables: int|null, refusals: list<Refusal>}
     */
    private function read(array $fields, ?int $contactId, ?Contact $contact, array $rows, array $sources): array
    {
        [$date, $refusedDate] = BillForms::date($fields['refund_date'] ?? null, Clock::date());
        $values = [
            'refund_date' => $date,
            'account_id' => SettlementForms::integer($fields['account_id'] ?? null),
            'amount_minor' => SettlementForms::integer($fields['amount_minor'] ?? null),
            'method' => SettlementForms::text($fields['method'] ?? null),
            'reference' => SettlementForms::text($fields['reference'] ?? null),
            'memo' => SettlementForms::text($fields['memo'] ?? null),
        ];
        $payables = LedgerAccount::query()->where('role', 'payables')->value('id');

        return [
            'values' => $values,
            'payables' => $payables === null ? null : (int) $payables,
            'refusals' => [
                ...BillForms::vendor($contactId, $contact, false),
                ...$refusedDate,
                ...$this->forms->dates($date, 'a refund', 'the refund'),
                ...$this->amounts->money($values['amount_minor'], $values['account_id'], (string) $values['method'], $values['reference'], $values['memo']),
                ...($payables === null ? [Refusal::of(Reasons::NO_PAYABLES_ACCOUNT, 'No account holds the payables role, so the refund has nowhere to come off.')] : []),
                ...($contact === null || $date === null ? [] : $this->forms->fromSources($contact->id, $date, $rows, $sources, Reasons::REFUND_OVER_CREDIT, false)),
                ...self::drawn($values['amount_minor'], BillSettlementForms::sum($rows)),
            ],
        ];
    }

    /** @return list<Refusal> the draws add up to the refund */
    private static function drawn(?int $amount, int $drawn): array
    {
        if ($amount === null || $amount <= 0 || $drawn === $amount) {
            return [];
        }

        return [Refusal::of(Reasons::DRAWS_NOT_EQUAL_REFUND, $drawn === 0
            ? 'Say which of the vendor\'s credits the refund pays back.'
            : sprintf('The credits it pays back add up to %s, %s %s than the refund of %s.', Money::ofMinor($drawn)->format(), Money::ofMinor(abs($amount - $drawn))->format(), $drawn < $amount ? 'less' : 'more', Money::ofMinor($amount)->format()))];
    }

    /** The entry's lines (see the class): what write() posts, and what preview() shows. @return list<LineInput> */
    private static function lines(int $payables, int $contactId, int $accountId, int $amount): array
    {
        return [new LineInput($accountId, $amount, $contactId), new LineInput($payables, -$amount, $contactId)];
    }

    /** The refund a form already recorded, if any: a plain read, as BillForms::byRequestKey() is. */
    private static function byRequestKey(string $requestKey): ?VendorCreditRefund
    {
        return VendorCreditRefund::query()->where('request_key', $requestKey)->first();
    }

    /**
     * @param  array{values: array<string, mixed>, payables: int|null, refusals: list<Refusal>}  $read  with nothing refused
     * @param  list<array{line: int, vendor_bill_id: int|null, from_type: string|null, from_id: int|null, amount_minor: int|null}>  $rows
     */
    private function write(Contact $contact, array $read, array $rows, string $requestKey): VendorCreditRefund
    {
        $values = $read['values'];
        $batch = History::batch();
        $refund = new VendorCreditRefund($values + [
            'contact_id' => $contact->id,
            'request_key' => $requestKey,
            'recorded_at' => Clock::utc(),
            'recorded_by' => auth()->id(),
        ]);

        // Insert-only, so written once, whole; its entry names the id, so it is chosen first, under the ledger's lock.
        $refund->id = DocumentIds::next(VendorCreditRefund::class);

        $entry = $this->posting->post(new EntryInput(
            new Source(self::SOURCE_TYPE, $refund->id, 'refunded'),
            $values['refund_date'],
            mb_substr("{$refund->label()} from {$contact->name}".ExpenseForms::methodAndReference($values['method'], $values['reference']), 0, 500),
            'vendor_credit_refund',
            self::lines((int) $read['payables'], $contact->id, $values['account_id'], $values['amount_minor']),
        ), [], $batch);

        if (! $entry->wasRecentlyCreated) {
            throw new LogicException("An entry for credit refund {$refund->id} was posted already.");
        }

        $refund->entry_id = $entry->id;
        $refund->save();

        $draws = [];

        foreach ($rows as $row) {
            $name = "{$row['from_type']} {$row['from_id']}";
            $draws[$name] = ['from_type' => $row['from_type'], 'from_id' => $row['from_id'], 'amount_minor' => ($draws[$name]['amount_minor'] ?? 0) + (int) $row['amount_minor']];
        }

        foreach ($draws as $draw) {
            VendorCreditDraw::query()->create(['refund_id' => $refund->id] + $draw);
        }

        History::record(Action::VENDOR_CREDIT_REFUND_RECORDED, Action::SUBJECT_VENDOR_CREDIT_REFUND, $refund->id, null, [
            'contact_id' => $contact->id,
            ...array_diff_key($values, ['memo' => true]),
            'entry' => $entry->number,
            'drawn_from' => array_values($draws),
        ], $batch);

        return $refund;
    }
}
