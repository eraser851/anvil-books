<?php

namespace App\Invoicing;

use Anvil\Core\Clock;
use Anvil\Core\Money;
use App\History\Action;
use App\History\History;
use App\Ledger\EntryInput;
use App\Ledger\LineInput;
use App\Ledger\Numbering;
use App\Ledger\Posting;
use App\Ledger\Reasons;
use App\Ledger\Refusal;
use App\Ledger\Refused;
use App\Ledger\Source;
use App\Models\Contact;
use App\Models\CustomerRefund;
use App\Models\LedgerAccount;
use App\Models\RefundDraw;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Refunds (the invoicing plan's sections D and G): money paid back to a
 * customer out of its credit, from a bank-type account.
 *
 * A refund is tied to the credit it pays back as applying credit is: drawn
 * oldest first (Settlements::planDraws(): by the credit's date, then the one
 * recorded first) from the customer's payments, credit notes and carried-in
 * credits, one row of refund_draws per credit drawn from, so the cash basis
 * can tell a deposit paid back from one applied. A void of the refund gives
 * its draws back from the void's date.
 *
 * One database transaction, all or nothing (the caller's when one is open):
 *  1. The locks, in the order every invoicing writer keeps: the customer's
 *     contact row, then the ledger's writer lock. Then the request key: a
 *     refund already paid with it is returned, so the same form sent twice
 *     pays once.
 *  2. Every refusal at once, nothing written: the customer (none, not a
 *     customer); the date (closed books, before the books' start or the
 *     invoicing start); the amount above zero; a bank-type account; the
 *     method; the reference and memo not too long; and more than the
 *     customer's credit on the refund's date or any later date, in total or
 *     in what its credits, oldest first, can give (refund_over_credit).
 *  3. The refund's id is chosen, the next after the largest, read locked,
 *     under the ledger's lock, which every writer of customer_refunds holds
 *     first, so the entry can name it and the row is written once, whole.
 *  4. The entry posts (section G): source ("customer_refund", its id,
 *     "paid"), kind "customer_refund", dated the refund's date: receivables
 *     up by the amount for the customer, the bank-type account down. Its memo
 *     is "Refund to the customer, check 1302".
 *  5. The refund's row, its draws, and one history line.
 */
final class CustomerRefunds
{
    public const SOURCE_TYPE = 'customer_refund';

    public const EVENT = 'paid';

    public const KIND = 'customer_refund';

    public function __construct(
        private readonly Posting $posting,
        private readonly Numbering $numbering,
        private readonly Settlements $settlements,
        private readonly SettlementForms $forms,
    ) {}

    /**
     * Pay a refund out of a customer's credit, or return the one this form
     * already paid. $fields: ['refund_date' => ?'YYYY-MM-DD' (today when left
     * out), 'amount_minor' => int, 'account_id' => int, 'method' => one of
     * CustomerPayment::METHODS, 'reference' => ?string, 'memo' => ?string].
     *
     * @param  array<string, mixed>  $fields
     *
     * @throws Refused nothing was written
     */
    public function pay(Contact|int $contact, array $fields, string $requestKey): CustomerRefund
    {
        RequestKeys::require($requestKey);
        $date = SettlementForms::date($fields['refund_date'] ?? null, Clock::date());
        $contactId = $contact instanceof Contact ? $contact->id : $contact;

        try {
            return DB::transaction(function () use ($contactId, $fields, $requestKey, $date): CustomerRefund {
                $contact = Contact::query()->whereKey($contactId)->lockForUpdate()->first();
                $this->numbering->holdLedger();
                $existing = $this->byRequestKey($requestKey);

                if ($existing !== null) {
                    return $existing;
                }

                $amount = SettlementForms::integer($fields['amount_minor'] ?? null);
                $accountId = SettlementForms::integer($fields['account_id'] ?? null);
                $method = (string) ($fields['method'] ?? '');
                $reference = SettlementForms::text($fields['reference'] ?? null);
                $memo = SettlementForms::text($fields['memo'] ?? null);

                $refusals = [...$this->forms->customer($contact), ...$this->forms->dates($date, 'a refund'), ...$this->forms->money($amount, $accountId, $method, $reference, $memo)];
                $draws = [];

                if ($contact !== null && $amount !== null && $amount > 0) {
                    [$over, $draws] = $this->overCredit($contact, $date, $amount);

                    if ($over !== null) {
                        $refusals[] = $over;
                    }
                }

                if ($refusals !== []) {
                    throw new Refused($refusals);
                }

                /** @var Contact $contact */
                /** @var int $amount */
                /** @var int $accountId */
                return $this->write($contact, $date, $amount, $accountId, $method, $reference, $memo, $draws, $requestKey);
            });
        } catch (UniqueConstraintViolationException $collision) {
            return $this->byRequestKey($requestKey) ?? throw $collision;
        }
    }

    /**
     * The refusal of a refund of more than the customer's credit on the date
     * or any later date (null when it fits), and the credits it would draw
     * from. Reads only; a page asks it to say why Refund is not offered.
     *
     * @return array{0: Refusal|null, 1: list<array{for: int|string, type: string, id: int, amount: int}>}
     */
    public function overCredit(Contact $contact, string $date, int $amount): array
    {
        $credit = $this->settlements->lowestCreditFrom($contact->id, $date);
        [$draws, $uncovered] = $this->settlements->planDraws($contact->id, $date, [['refund', $amount]]);

        if ($amount > $credit || $uncovered > 0) {
            // What can be drawn on the date and every later date.
            $usable = max(0, min($credit, $amount - $uncovered));
            $onDate = $this->settlements->creditOn($contact->id, $date);
            $sentence = Settlements::creditWords($contact->name, $date, $onDate, $usable, 'refunded');

            $sentence .= match (true) {
                $usable === 0 => '',
                $usable < $onDate => ' A refund can be at most '.Money::ofMinor($usable)->format().'.',
                default => ' A refund can be at most the credit.',
            };

            return [Refusal::of(Reasons::REFUND_OVER_CREDIT, $sentence), $draws];
        }

        return [null, $draws];
    }

    /** The refund a form paid, if any (a locking read). */
    public function byRequestKey(string $requestKey): ?CustomerRefund
    {
        return CustomerRefund::query()->where('request_key', $requestKey)->sharedLock()->first();
    }

    /** @param list<array{for: int|string, type: string, id: int, amount: int}> $draws */
    private function write(Contact $contact, string $date, int $amount, int $accountId, string $method, ?string $reference, ?string $memo, array $draws, string $requestKey): CustomerRefund
    {
        $refund = new CustomerRefund([
            'contact_id' => $contact->id,
            'refund_date' => $date,
            'amount_minor' => $amount,
            'account_id' => $accountId,
            'method' => $method,
            'reference' => $reference,
            'memo' => $memo,
            'request_key' => $requestKey,
            'recorded_at' => Clock::utc(),
            'recorded_by' => auth()->id(),
        ]);

        // Insert-only, so written once, whole; the id is chosen first under the ledger's lock (see the class).
        $refund->id = (int) CustomerRefund::query()->lockForUpdate()->max('id') + 1;

        $batch = History::batch();
        $receivables = (int) LedgerAccount::query()->where('role', 'receivables')->value('id');
        $entry = $this->posting->post(new EntryInput(
            new Source(self::SOURCE_TYPE, $refund->id, self::EVENT),
            $date,
            mb_substr('Refund to '.$contact->name.SettlementForms::methodAndReference($method, $reference), 0, 500),
            self::KIND,
            [new LineInput($receivables, $amount, $contact->id), new LineInput($accountId, -$amount)],
        ), [], $batch);

        if (! $entry->wasRecentlyCreated) {
            throw new LogicException("An entry for refund {$refund->id} was posted already.");
        }

        $refund->entry_id = $entry->id;
        $refund->save();

        $rows = [];

        foreach ($draws as $draw) {
            $rows[] = RefundDraw::query()->create(['refund_id' => $refund->id, 'from_type' => $draw['type'], 'from_id' => $draw['id'], 'amount_minor' => $draw['amount']]);
        }

        History::record(Action::REFUND_PAID, Action::SUBJECT_CUSTOMER_REFUND, $refund->id, null, [
            'contact_id' => $contact->id,
            'refund_date' => $date,
            'amount_minor' => $amount,
            'method' => $method,
            'reference' => $reference,
            'account_id' => $accountId,
            'entry' => $entry->number,
            'drawn_from' => array_map(static fn (RefundDraw $draw): array => ['from_type' => $draw->from_type, 'from_id' => $draw->from_id, 'amount_minor' => $draw->amount_minor], $rows),
        ], $batch);

        return $refund;
    }
}
