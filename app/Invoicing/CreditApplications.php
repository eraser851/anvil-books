<?php

namespace App\Invoicing;

use Anvil\Core\Clock;
use Anvil\Core\Money;
use App\History\Action;
use App\History\History;
use App\Ledger\Numbering;
use App\Ledger\Reasons;
use App\Ledger\Refusal;
use App\Ledger\Refused;
use App\Models\Contact;
use App\Models\CreditApplication;
use App\Models\Invoice;
use App\Models\InvoiceApplication;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * "Apply credit" (the invoicing plan's sections D, G and I): a customer's
 * credit applied to chosen open invoices on a date. Nothing posts: the credit
 * is already a balance below zero on the customer's receivables (V9).
 *
 * The credit is drawn oldest first (Settlements::planDraws(): by the credit's
 * date, then the one recorded first), across the customer's payments, credit
 * notes and carried-in credits, and each draw is its own application row,
 * naming the payment or credit note it came from (from_type, from_id), so the
 * cash basis can be worked later. The rows go to the invoices in the order
 * the form gives them.
 *
 * One database transaction, all or nothing (the caller's when one is open):
 *  1. The locks, in the order every invoicing writer keeps: the customer's
 *     contact row, the invoices in id order, the ledger's writer lock (so a
 *     close of the books can't pass between the check of the date and the
 *     commit). Then the request key: a form already applied returns its row
 *     of credit_applications, so the same form sent twice applies the credit
 *     once.
 *  2. Every refusal at once, nothing written: the customer; the date (closed
 *     books, before the books' start or the invoicing start); nothing to
 *     apply (nothing_applied); each application's rules
 *     (SettlementForms::applications(), so not before the invoice's date and
 *     not more than its open balance on the date or any later date); and more
 *     than the customer's credit on the date or any later date, in total or
 *     in what the credits, oldest first, can give (application_over_credit).
 *  3. One row of credit_applications (the customer, the date, the key), the
 *     applications, and one history line.
 */
final class CreditApplications
{
    public function __construct(
        private readonly Numbering $numbering,
        private readonly Settlements $settlements,
        private readonly SettlementForms $forms,
    ) {}

    /**
     * Apply a customer's credit, or return the form already applied.
     * $fields: ['applied_date' => ?'YYYY-MM-DD' (today when left out),
     * 'applications' => list of ['invoice_id' => int, 'amount_minor' => int]].
     *
     * @param  array<string, mixed>  $fields
     *
     * @throws Refused nothing was written
     */
    public function apply(Contact|int $contact, array $fields, string $requestKey): CreditApplication
    {
        RequestKeys::require($requestKey);
        $date = SettlementForms::date($fields['applied_date'] ?? null, Clock::date());
        $rows = SettlementForms::rows($fields['applications'] ?? []);
        $contactId = $contact instanceof Contact ? $contact->id : $contact;

        try {
            return DB::transaction(function () use ($contactId, $requestKey, $date, $rows): CreditApplication {
                $contact = Contact::query()->whereKey($contactId)->lockForUpdate()->first();
                $invoices = SettlementForms::lockInvoices($rows);
                $this->numbering->holdLedger();
                $existing = $this->byRequestKey($requestKey);

                if ($existing !== null) {
                    return $existing;
                }

                $refusals = [...$this->forms->customer($contact), ...$this->forms->dates($date, 'credit')];
                $draws = [];

                if ($contact !== null) {
                    if ($rows === []) {
                        $refusals[] = Refusal::of(Reasons::NOTHING_APPLIED);
                    }

                    array_push($refusals, ...$this->forms->applications($contact->id, $date, $rows, $invoices));
                    [$over, $draws] = $this->overCredit($contact, $date, $rows);

                    if ($over !== null) {
                        $refusals[] = $over;
                    }
                }

                if ($refusals !== []) {
                    throw new Refused($refusals);
                }

                /** @var Contact $contact */
                return $this->write($contact, $date, $draws, $invoices->all(), $requestKey);
            });
        } catch (UniqueConstraintViolationException $collision) {
            return $this->byRequestKey($requestKey) ?? throw $collision;
        }
    }

    /**
     * The refusal of applying more than the customer's credit on the date or
     * any later date (null when it fits), and the credit each row would be
     * drawn from. Reads only; a page asks it to say why Apply credit is not
     * offered, with $asked false: the rows are then the page's own trial, not
     * amounts anyone typed, and the sentence does not name them.
     *
     * @param  list<array{0: int|null, 1: int|null}>  $rows  [invoice id, amount]
     * @return array{0: Refusal|null, 1: list<array{for: int|string, type: string, id: int, amount: int}>}
     */
    public function overCredit(Contact $contact, string $date, array $rows, bool $asked = true): array
    {
        $wanted = array_sum(array_map(static fn (array $row): int => max(0, (int) $row[1]), $rows));
        $credit = $this->settlements->lowestCreditFrom($contact->id, $date);
        [$draws, $uncovered] = $this->settlements->planDraws($contact->id, $date, array_map(static fn (array $row): array => [(int) $row[0], max(0, (int) $row[1])], $rows));

        if ($wanted > $credit || $uncovered > 0) {
            // What can be drawn on the date and every later date; the rest of what was asked is over it.
            $usable = max(0, min($credit, $wanted - $uncovered));
            $sentence = Settlements::creditWords($contact->name, $date, $this->settlements->creditOn($contact->id, $date), $usable, 'applied');

            if ($asked && $usable > 0) {
                $sentence .= sprintf(' The amounts applied add up to %s, %s more than that.', Money::ofMinor($wanted)->format(), Money::ofMinor($wanted - $usable)->format());
            }

            return [Refusal::of(Reasons::APPLICATION_OVER_CREDIT, $sentence), $draws];
        }

        return [null, $draws];
    }

    /** The form a request key applied, if any (a locking read). */
    public function byRequestKey(string $requestKey): ?CreditApplication
    {
        return CreditApplication::query()->where('request_key', $requestKey)->sharedLock()->first();
    }

    /** What a form applied, in the order written. @return list<InvoiceApplication> */
    public function applicationsOf(CreditApplication $form): array
    {
        return array_values(InvoiceApplication::query()->where('request_key', $form->request_key)->orderBy('id')->get()->all());
    }

    /**
     * @param  list<array{for: int|string, type: string, id: int, amount: int}>  $draws
     * @param  array<int, Invoice>  $invoices
     */
    private function write(Contact $contact, string $date, array $draws, array $invoices, string $requestKey): CreditApplication
    {
        $form = CreditApplication::query()->create([
            'contact_id' => $contact->id,
            'applied_date' => $date,
            'request_key' => $requestKey,
            'recorded_at' => Clock::utc(),
            'recorded_by' => auth()->id(),
        ]);

        $applications = [];

        foreach ($draws as $draw) {
            $applications[] = $this->settlements->apply((int) $draw['for'], $draw['type'], $draw['id'], $draw['amount'], $date, $requestKey);
        }

        History::record(Action::CREDIT_APPLIED, Action::SUBJECT_CREDIT_APPLICATION, $form->id, null, [
            'contact_id' => $contact->id,
            'applied_date' => $date,
            'applications' => array_map(static fn (InvoiceApplication $application): array => [
                'application_id' => $application->id,
                'invoice_id' => $application->invoice_id,
                'number' => $invoices[$application->invoice_id]->number,
                'from_type' => $application->from_type,
                'from_id' => $application->from_id,
                'amount_minor' => $application->amount_minor,
            ], $applications),
        ]);

        return $form;
    }
}
