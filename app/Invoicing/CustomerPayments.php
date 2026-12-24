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
use App\Models\CustomerPayment;
use App\Models\Invoice;
use App\Models\InvoiceApplication;
use App\Models\LedgerAccount;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Recording a customer payment (the invoicing plan's sections D, G and I):
 * money received from a customer into a bank-type account, applied to chosen
 * open invoices, any rest kept as the customer's credit when the form says so.
 * It may go into undeposited funds instead, when it is named, to wait there
 * until it is paid into the bank with others (App\Banking\Deposits).
 *
 * One database transaction, all or nothing (the caller's when one is open):
 *  1. The locks, always in this order, the one every invoicing writer keeps:
 *     the customer's contact row, then the invoices the form applies to, in
 *     id order, then the ledger's writer lock (Numbering::holdLedger(), which
 *     the posting takes too). Only then is the request key read: a payment
 *     already recorded with it is returned, so the same form sent twice gives
 *     one payment. (Every writer of customer_payments holds the ledger lock
 *     before it reads a key, so a locking read of a key that is not there
 *     yet never holds a gap another writer's insert waits on while that
 *     writer waits on the ledger.)
 *  2. Every refusal is named at once and nothing is written: the customer
 *     (none, or not a customer); the date (closed books, before the
 *     books' start or the invoicing start date); the amount above zero; a
 *     bank-type account, or undeposited funds; the method; the reference and memo not too long;
 *     each application's rules (SettlementForms::applications(): the
 *     customer's invoice, not void, no write-off standing, not before its
 *     date, not more than its open balance on the payment's date or any later
 *     date); the amounts applied not more than the payment
 *     (applications_over_payment); and a rest left over only when the form
 *     ticks "Keep as credit" (leftover_not_kept_as_credit, with the amount).
 *  3. The payment's id is chosen, the next after the largest
 *     (DocumentIds::next()), under the ledger's lock, which every writer of
 *     customer_payments holds first, so the entry can name it and the
 *     insert-only row is written once, whole, with its entry.
 *  4. The entry posts (section G): source ("customer_payment", its id,
 *     "received"), kind "customer_payment", dated the payment's date: the
 *     account it went into up by the amount, receivables down by it for the
 *     customer. Its memo is "Payment from the customer, check 2231".
 *  5. The payment's row, its applications in the order the form gives them
 *     (from_type "payment", dated the payment's date, carrying the request
 *     key), and one history line.
 */
final class CustomerPayments
{
    public const SOURCE_TYPE = 'customer_payment';

    public const EVENT = 'received';

    public const KIND = 'customer_payment';

    public function __construct(
        private readonly Posting $posting,
        private readonly Numbering $numbering,
        private readonly Settlements $settlements,
        private readonly SettlementForms $forms,
    ) {}

    /**
     * The open invoices the payment form lists for a customer on a date,
     * oldest due first: by due date, then issue date, then number. Open means
     * not void, no write-off standing, dated on or before the date, and with
     * an open balance above zero on that date and every later date. Each with
     * that open balance.
     *
     * @return list<array{invoice: Invoice, open: int}>
     */
    public function openInvoices(int $contactId, string $date): array
    {
        $open = [];

        foreach (Invoice::query()->where('contact_id', $contactId)->orderBy('id')->get() as $invoice) {
            if (Dates::plain((string) $invoice->issue_date) > $date
                || $this->settlements->voidOf('invoice', $invoice->id) !== null
                || $this->settlements->standingWriteOff($invoice->id) !== null) {
                continue;
            }

            $balance = $this->settlements->lowestOpenBalanceFrom($invoice, $date);

            if ($balance > 0) {
                $open[] = ['invoice' => $invoice, 'open' => $balance];
            }
        }

        usort($open, static fn (array $a, array $b): int => [Dates::plain((string) $a['invoice']->due_date), Dates::plain((string) $a['invoice']->issue_date), $a['invoice']->number]
            <=> [Dates::plain((string) $b['invoice']->due_date), Dates::plain((string) $b['invoice']->issue_date), $b['invoice']->number]);

        return $open;
    }

    /**
     * The form's first proposal: the amount filled into the open invoices
     * oldest first, each up to its open balance, and what is left over.
     *
     * @return array{rows: list<array{invoice_id: int, number: string, open: int, amount_minor: int}>, left_over: int}
     */
    public function proposeFill(int $contactId, string $date, int $amount): array
    {
        $rows = [];
        $left = max(0, $amount);

        foreach ($this->openInvoices($contactId, $date) as ['invoice' => $invoice, 'open' => $open]) {
            $take = min($open, $left);
            $left -= $take;
            $rows[] = ['invoice_id' => $invoice->id, 'number' => $invoice->number, 'open' => $open, 'amount_minor' => $take];
        }

        return ['rows' => $rows, 'left_over' => $left];
    }

    /**
     * Record a payment, or return the one this form already recorded.
     * $fields: ['contact_id' => int, 'payment_date' => ?'YYYY-MM-DD' (today
     * when left out), 'amount_minor' => int, 'method' => one of
     * CustomerPayment::METHODS, 'reference' => ?string, 'account_id' => int,
     * 'memo' => ?string, 'applications' => list of ['invoice_id' => int,
     * 'amount_minor' => int], 'keep_credit' => bool].
     *
     * @param  array<string, mixed>  $fields
     *
     * @throws Refused nothing was written
     */
    public function record(array $fields, string $requestKey): CustomerPayment
    {
        RequestKeys::require($requestKey);
        $date = SettlementForms::date($fields['payment_date'] ?? null, Clock::date());
        $rows = SettlementForms::rows($fields['applications'] ?? []);
        $contactId = SettlementForms::integer($fields['contact_id'] ?? null);

        try {
            return DB::transaction(function () use ($fields, $requestKey, $date, $rows, $contactId): CustomerPayment {
                $contact = $contactId === null ? null : Contact::query()->whereKey($contactId)->lockForUpdate()->first();
                $invoices = SettlementForms::lockInvoices($rows);
                $this->numbering->holdLedger();
                $existing = $this->byRequestKey($requestKey);

                if ($existing !== null) {
                    return $existing;
                }

                $values = self::values($fields);
                $refusals = $this->refusals($contact, $date, $values, $rows, $invoices);

                if ($refusals !== []) {
                    throw new Refused($refusals);
                }

                /** @var Contact $contact */
                /** @var array{amount_minor: int, account_id: int, method: string, reference: string|null, memo: string|null, keep_credit: bool} $values */
                return $this->write($contact, $date, $values['amount_minor'], $values['method'], $values['reference'], $values['account_id'], $values['memo'], $rows, $invoices->all(), $requestKey);
            });
        } catch (UniqueConstraintViolationException $collision) {
            // The same form at the same moment: the other request's payment is the answer. Nothing of this one was written.
            return $this->byRequestKey($requestKey) ?? throw $collision;
        }
    }

    /**
     * What record() would do with this form now, writing nothing and locking nothing: every refusal, and, when there
     * is none, the lines its entry would post. record() checks again. A date that is not one is a refusal like the
     * others here (App\Expenses\Expenses::preview() is the same question of an expense).
     *
     * @param  array<string, mixed>  $fields  as record() takes them
     * @return array{refusals: list<Refusal>, lines: list<LineInput>}
     */
    public function preview(array $fields): array
    {
        try {
            $date = SettlementForms::date($fields['payment_date'] ?? null, Clock::date());
            $refusals = [];
        } catch (Refused $refused) {
            $date = null;
            $refusals = $refused->refusals();
        }

        $rows = SettlementForms::rows($fields['applications'] ?? []);
        $contactId = SettlementForms::integer($fields['contact_id'] ?? null);
        $contact = $contactId === null ? null : Contact::query()->find($contactId);
        $values = self::values($fields);
        array_push($refusals, ...$this->refusals($contact, $date, $values, $rows, SettlementForms::invoices($rows)));

        return ['refusals' => $refusals, 'lines' => $refusals === [] ? self::lines((int) $contactId, (int) $values['account_id'], (int) $values['amount_minor']) : []];
    }

    /**
     * The form's money fields, read.
     *
     * @param  array<string, mixed>  $fields
     * @return array{amount_minor: int|null, account_id: int|null, method: string, reference: string|null, memo: string|null, keep_credit: bool}
     */
    private static function values(array $fields): array
    {
        return [
            'amount_minor' => SettlementForms::integer($fields['amount_minor'] ?? null),
            'account_id' => SettlementForms::integer($fields['account_id'] ?? null),
            'method' => (string) ($fields['method'] ?? ''),
            'reference' => SettlementForms::text($fields['reference'] ?? null),
            'memo' => SettlementForms::text($fields['memo'] ?? null),
            'keep_credit' => ($fields['keep_credit'] ?? false) === true,
        ];
    }

    /**
     * Every refusal, in the order of the class's step 2.
     *
     * @param  string|null  $date  null when what was given is not a date (preview() has said so)
     * @param  array{amount_minor: int|null, account_id: int|null, method: string, reference: string|null, memo: string|null, keep_credit: bool}  $values
     * @param  list<array{0: int|null, 1: int|null}>  $rows
     * @param  Collection<int, Invoice>  $invoices  the rows' invoices, by id
     * @return list<Refusal>
     */
    private function refusals(?Contact $contact, ?string $date, array $values, array $rows, Collection $invoices): array
    {
        $amount = $values['amount_minor'];
        $refusals = [
            ...$this->forms->customer($contact),
            ...($date === null ? [] : $this->forms->dates($date, 'a payment')),
            ...$this->forms->money($amount, $values['account_id'], $values['method'], $values['reference'], $values['memo'], mayWait: true),
            ...($contact === null || $date === null ? [] : $this->forms->applications($contact->id, $date, $rows, $invoices)),
        ];
        $applied = array_sum(array_map(static fn (array $row): int => max(0, (int) $row[1]), $rows));

        if ($amount !== null && $amount > 0) {
            if ($applied > $amount) {
                $refusals[] = Refusal::of(Reasons::APPLICATIONS_OVER_PAYMENT, sprintf('The amounts applied add up to %s, %s more than the payment of %s.', Money::ofMinor($applied)->format(), Money::ofMinor($applied - $amount)->format(), Money::ofMinor($amount)->format()));
            } elseif ($applied < $amount && ! $values['keep_credit']) {
                $over = Money::ofMinor($amount - $applied)->format();
                $refusals[] = Refusal::of(Reasons::LEFTOVER_NOT_KEPT_AS_CREDIT, "The payment is {$over} more than the invoices it applies to. Tick \"Keep {$over} as credit\", or change the amounts.");
            }
        }

        return $refusals;
    }

    /** @return list<LineInput> the entry's lines (see the class, step 4): what write() posts, and what preview() shows */
    private static function lines(int $contactId, int $accountId, int $amount): array
    {
        $receivables = (int) LedgerAccount::query()->where('role', 'receivables')->value('id');

        return [new LineInput($accountId, $amount), new LineInput($receivables, -$amount, $contactId)];
    }

    /** The payment a form recorded, if any (a locking read, so it sees the newest committed row). */
    public function byRequestKey(string $requestKey): ?CustomerPayment
    {
        return CustomerPayment::query()->where('request_key', $requestKey)->sharedLock()->first();
    }

    /**
     * @param  list<array{0: int|null, 1: int|null}>  $rows
     * @param  array<int, Invoice>  $invoices
     */
    private function write(Contact $contact, string $date, int $amount, string $method, ?string $reference, int $accountId, ?string $memo, array $rows, array $invoices, string $requestKey): CustomerPayment
    {
        $payment = new CustomerPayment([
            'contact_id' => $contact->id,
            'payment_date' => $date,
            'amount_minor' => $amount,
            'method' => $method,
            'reference' => $reference,
            'account_id' => $accountId,
            'memo' => $memo,
            'request_key' => $requestKey,
            'recorded_at' => Clock::utc(),
            'recorded_by' => auth()->id(),
        ]);

        // Insert-only, so written once, whole. The id is chosen first, so the entry can name it; the ledger's
        // writer lock, held since before the request key was read, keeps every other writer of customer_payments waiting.
        $payment->id = DocumentIds::next(CustomerPayment::class);

        $batch = History::batch();
        $entry = $this->posting->post(new EntryInput(
            new Source(self::SOURCE_TYPE, $payment->id, self::EVENT),
            $date,
            mb_substr('Payment from '.$contact->name.SettlementForms::methodAndReference($method, $reference), 0, 500),
            self::KIND,
            self::lines($contact->id, $accountId, $amount),
        ), [], $batch);

        if (! $entry->wasRecentlyCreated) {
            throw new LogicException("An entry for payment {$payment->id} was posted already.");
        }

        $payment->entry_id = $entry->id;
        $payment->save();

        $applications = [];

        foreach ($rows as [$invoiceId, $applied]) {
            /** @var int $invoiceId */
            /** @var int $applied */
            $applications[] = $this->settlements->apply($invoiceId, InvoiceApplication::FROM_PAYMENT, $payment->id, $applied, $date, $requestKey);
        }

        $appliedTotal = array_sum(array_map(static fn (InvoiceApplication $application): int => $application->amount_minor, $applications));

        History::record(Action::PAYMENT_RECORDED, Action::SUBJECT_CUSTOMER_PAYMENT, $payment->id, null, [
            'contact_id' => $contact->id,
            'payment_date' => $date,
            'amount_minor' => $amount,
            'method' => $method,
            'reference' => $reference,
            'account_id' => $accountId,
            'entry' => $entry->number,
            'applications' => array_map(static fn (InvoiceApplication $application): array => [
                'application_id' => $application->id,
                'invoice_id' => $application->invoice_id,
                'number' => $invoices[$application->invoice_id]->number,
                'amount_minor' => $application->amount_minor,
            ], $applications),
            'kept_as_credit_minor' => $amount - $appliedTotal,
        ], $batch);

        return $payment;
    }
}
