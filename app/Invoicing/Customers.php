<?php

namespace App\Invoicing;

use Anvil\Core\Money;
use App\History\Action;
use App\History\History;
use App\Ledger\Dates;
use App\Ledger\Reasons;
use App\Ledger\Refusal;
use App\Ledger\Refused;
use App\Models\Contact;
use App\Models\CreditNote;
use App\Models\CustomerPayment;
use App\Models\CustomerRefund;
use App\Models\DocumentVoid;
use App\Models\Invoice;
use App\Models\InvoiceApplication;
use App\Models\WriteOff;
use Illuminate\Support\Facades\DB;

/**
 * A contact's invoicing fields (the invoicing plan's section B and V3):
 * customers are contacts marked as customers, with payment terms in days
 * (NULL: the install's default; 0: due on receipt); and any contact may be
 * tax-exempt, with a note printed on its estimates and invoices. Name,
 * address and email stay App\Contacts\Contacts' (the "manage-contacts"
 * gate); these three are invoicing's ("manage-sales").
 *
 * The exemption is any contact's (R236), so that an estimate for a town hall
 * that has bought nothing yet shows no sales tax. It stays as it is when the
 * contact stops being a customer or becomes one. Payment terms are changed
 * for a customer only.
 *
 * Refused, with nothing written: other payment terms for a contact that is
 * not a customer (not_a_customer), terms that are not 0 to 365 days
 * (terms_invalid), a note longer than 200 characters (too_long), and a note
 * on a contact that is not exempt (note_without_exemption: clear the note
 * when the exemption ends). A retired contact's fields can still change: it
 * stays on every report.
 *
 * Retiring a customer is App\Contacts\Contacts'; it asks retireRefusals()
 * first, and a customer that owes something or holds credit is not retired
 * (customer_has_balance).
 *
 * Each change is one transaction and one history line (customer.changed,
 * only what changed); nothing changed, nothing written.
 */
final class Customers
{
    public const NOTE_LIMIT = 200;

    public function __construct(private readonly InvoicingSettings $settings) {}

    /**
     * @param  array{terms_days?: int|null, tax_exempt?: bool, tax_exempt_note?: string|null}  $fields
     *
     * @throws Refused nothing was written
     */
    public function change(Contact|int $contact, array $fields): Contact
    {
        return DB::transaction(function () use ($contact, $fields): Contact {
            $contact = Contact::query()->whereKey($contact instanceof Contact ? $contact->id : $contact)->lockForUpdate()->firstOrFail();
            $before = self::describe($contact);
            $after = $before;

            if (array_key_exists('terms_days', $fields)) {
                $after['terms_days'] = $fields['terms_days'];
            }

            if (array_key_exists('tax_exempt', $fields)) {
                $after['tax_exempt'] = (bool) $fields['tax_exempt'];
            }

            if (array_key_exists('tax_exempt_note', $fields)) {
                $note = $fields['tax_exempt_note'] === null ? '' : trim((string) $fields['tax_exempt_note']);
                $after['tax_exempt_note'] = $note === '' ? null : $note;
            }

            $changed = array_filter($after, static fn (mixed $value, string $key): bool => $before[$key] !== $value, ARRAY_FILTER_USE_BOTH);

            if ($changed === []) {
                return $contact;
            }

            $this->refuse($contact, $after, array_key_exists('terms_days', $changed));

            $contact->forceFill($changed)->save();
            History::record(Action::CUSTOMER_CHANGED, Action::SUBJECT_CONTACT, $contact->id, array_intersect_key($before, $changed), $changed);

            return $contact;
        });
    }

    /**
     * Why a customer may not be retired on a date (section M, "Retire with a
     * balance refused"): it owes something on its invoices, or holds credit.
     * Read on the date and, when one of its documents or applications is
     * dated later, on the latest such date too, so a balance waiting in a
     * later document still holds it back. One refusal (customer_has_balance)
     * that names what is owed, on which invoices, and the credit. A contact
     * that never had an invoice or credit has nothing to settle; what the
     * ledger alone holds for it (a journal line before invoicing started) is
     * the ledger's, and does not hold it back here.
     *
     * @return list<Refusal>
     */
    public function retireRefusals(Contact $contact, string $date): array
    {
        Dates::require($date);
        $receivables = app(Receivables::class);
        $settlements = app(Settlements::class);

        foreach (array_unique([$date, max($date, $this->latestDate($contact->id))]) as $on) {
            $open = array_values(array_filter($receivables->invoicesOn($on, $contact->id), static fn (array $invoice): bool => $invoice['open_minor'] !== 0));
            $owed = array_sum(array_column($open, 'open_minor'));
            $credit = (int) ($settlements->creditsOn($on, [$contact->id])[$contact->id] ?? 0);

            if ($owed === 0 && $credit === 0) {
                continue;
            }

            $said = [];

            if ($owed !== 0) {
                $said[] = sprintf('It owes %s on %s, on %s.', Money::ofMinor($owed)->formatUnsigned(), Dates::words($on), self::invoiceList($open));
            }

            if ($credit !== 0) {
                $said[] = sprintf($owed === 0 ? 'It holds %s of credit on %s.' : 'It holds %s of credit too.', Money::ofMinor($credit)->formatUnsigned(), Dates::words($on));
            }

            $then = match (true) {
                $owed !== 0 && $credit !== 0 => 'Apply its credit or refund it, record its payments, or write off what can\'t be collected, then retire it.',
                $owed !== 0 => 'Record its payments, or write off what can\'t be collected, then retire it.',
                default => 'Apply the credit to an invoice or refund it, then retire it.',
            };

            return [Refusal::of(Reasons::CUSTOMER_HAS_BALANCE, "{$contact->name} wasn't retired. ".implode(' ', $said).' '.$then)];
        }

        return [];
    }

    /** "invoice 1042 and INV-1046": up to three, then how many more; a carried-in invoice's old number is called an invoice. @param list<array<string, mixed>> $open */
    private static function invoiceList(array $open): string
    {
        usort($open, static fn (array $a, array $b): int => [$a['issue_date'], $a['invoice_id']] <=> [$b['issue_date'], $b['invoice_id']]);
        $names = array_map(static fn (array $invoice): string => $invoice['carried_in'] ? "invoice {$invoice['number']}" : (string) $invoice['number'], $open);
        $more = count($names) - 3;

        if ($more > 0) {
            return implode(', ', array_slice($names, 0, 3)).' and '.$more.' more';
        }

        return count($names) === 1 ? $names[0] : implode(', ', array_slice($names, 0, -1)).' and '.end($names);
    }

    /** The latest date among the customer's documents, applications, write-offs and voids, or the earliest possible date when it has none. */
    private function latestDate(int $contactId): string
    {
        $invoiceIds = Invoice::query()->where('contact_id', $contactId)->pluck('id')->all() ?: [0];
        $dates = [
            Invoice::query()->where('contact_id', $contactId)->max('issue_date'),
            CustomerPayment::query()->where('contact_id', $contactId)->max('payment_date'),
            CreditNote::query()->where('contact_id', $contactId)->max('credit_date'),
            CustomerRefund::query()->where('contact_id', $contactId)->max('refund_date'),
            InvoiceApplication::query()->whereIn('invoice_id', $invoiceIds)->max('applied_date'),
            WriteOff::query()->whereIn('invoice_id', $invoiceIds)->max('write_off_date'),
            DocumentVoid::query()->where(static function ($query) use ($contactId, $invoiceIds): void {
                $query->where(static fn ($q) => $q->where('document_type', DocumentVoids::INVOICE)->whereIn('document_id', $invoiceIds))
                    ->orWhere(static fn ($q) => $q->where('document_type', DocumentVoids::CUSTOMER_PAYMENT)->whereIn('document_id', CustomerPayment::query()->where('contact_id', $contactId)->select('id')))
                    ->orWhere(static fn ($q) => $q->where('document_type', DocumentVoids::CREDIT_NOTE)->whereIn('document_id', CreditNote::query()->where('contact_id', $contactId)->select('id')))
                    ->orWhere(static fn ($q) => $q->where('document_type', DocumentVoids::CUSTOMER_REFUND)->whereIn('document_id', CustomerRefund::query()->where('contact_id', $contactId)->select('id')));
            })->max('void_date'),
        ];
        $dates = array_map(static fn (mixed $date): string => Dates::plain((string) $date), array_filter($dates, static fn (mixed $date): bool => $date !== null && $date !== ''));

        return $dates === [] ? '0001-01-01' : max($dates);
    }

    /** The customer's payment terms in days: its own, or the install's default. */
    public function termsDays(Contact $contact): int
    {
        return $contact->terms_days ?? $this->settings->termsDays();
    }

    /** The due date of an invoice to this customer issued on a date: the issue date plus its terms, in calendar days. */
    public function dueDate(Contact $contact, string $issueDate): string
    {
        return Dates::addDays($issueDate, $this->termsDays($contact));
    }

    /** @return array{terms_days: int|null, tax_exempt: bool, tax_exempt_note: string|null} */
    public static function describe(Contact $contact): array
    {
        return [
            'terms_days' => $contact->terms_days === null ? null : (int) $contact->terms_days,
            'tax_exempt' => (bool) $contact->tax_exempt,
            'tax_exempt_note' => $contact->tax_exempt_note,
        ];
    }

    /**
     * @param  array{terms_days: mixed, tax_exempt: bool, tax_exempt_note: string|null}  $after
     * @param  bool  $otherTerms  the payment terms are among what changes
     *
     * @throws Refused
     */
    private function refuse(Contact $contact, array $after, bool $otherTerms): void
    {
        $refusals = [];

        if ($otherTerms && ! $contact->is_customer) {
            $refusals[] = Refusal::of(Reasons::NOT_A_CUSTOMER, "{$contact->name} is not marked a customer, so its payment terms can't change. Mark it a customer first.");
        }

        $terms = $after['terms_days'];

        if ($terms !== null && (! is_int($terms) || $terms < 0 || $terms > InvoicingSettings::MAX_TERMS_DAYS)) {
            $refusals[] = Refusal::of(Reasons::TERMS_INVALID);
        }

        if ($after['tax_exempt_note'] !== null && mb_strlen($after['tax_exempt_note']) > self::NOTE_LIMIT) {
            $refusals[] = Refusal::of(Reasons::TOO_LONG, 'An exemption note is at most '.self::NOTE_LIMIT.' characters.');
        }

        if ($after['tax_exempt_note'] !== null && ! $after['tax_exempt']) {
            $refusals[] = Refusal::of(Reasons::NOTE_WITHOUT_EXEMPTION, $contact->is_customer ? null : 'An exemption note is kept only for a contact marked tax-exempt.');
        }

        if ($refusals !== []) {
            throw new Refused($refusals);
        }
    }
}
