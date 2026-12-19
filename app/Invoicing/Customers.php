<?php

namespace App\Invoicing;

use App\History\Action;
use App\History\History;
use App\Ledger\Dates;
use App\Ledger\Reasons;
use App\Ledger\Refusal;
use App\Ledger\Refused;
use App\Models\Contact;
use Illuminate\Support\Facades\DB;

/**
 * A customer's invoicing fields (the invoicing plan's section B and V3):
 * customers are contacts marked as customers, with payment terms in days
 * (NULL: the install's default; 0: due on receipt), whether they are
 * tax-exempt, and the exemption's note printed on their invoices. Name,
 * address and email stay App\Contacts\Contacts' (the "manage-contacts"
 * gate); these three are invoicing's ("manage-sales").
 *
 * Refused, with nothing written: a contact that is not a customer
 * (not_a_customer), terms that are not 0 to 365 days (terms_invalid), a note
 * longer than 200 characters (too_long), and a note on a customer that is not
 * exempt (note_without_exemption: clear the note when the exemption ends).
 * A retired customer's fields can still change: it stays on every report.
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

            $this->refuse($contact, $after);

            $contact->forceFill($changed)->save();
            History::record(Action::CUSTOMER_CHANGED, Action::SUBJECT_CONTACT, $contact->id, array_intersect_key($before, $changed), $changed);

            return $contact;
        });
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
     *
     * @throws Refused
     */
    private function refuse(Contact $contact, array $after): void
    {
        $refusals = [];

        if (! $contact->is_customer) {
            $refusals[] = Refusal::of(Reasons::NOT_A_CUSTOMER, "{$contact->name} is not marked a customer. Mark it a customer first.");
        }

        $terms = $after['terms_days'];

        if ($terms !== null && (! is_int($terms) || $terms < 0 || $terms > InvoicingSettings::MAX_TERMS_DAYS)) {
            $refusals[] = Refusal::of(Reasons::TERMS_INVALID);
        }

        if ($after['tax_exempt_note'] !== null && mb_strlen($after['tax_exempt_note']) > self::NOTE_LIMIT) {
            $refusals[] = Refusal::of(Reasons::TOO_LONG, 'An exemption note is at most '.self::NOTE_LIMIT.' characters.');
        }

        if ($after['tax_exempt_note'] !== null && ! $after['tax_exempt']) {
            $refusals[] = Refusal::of(Reasons::NOTE_WITHOUT_EXEMPTION);
        }

        if ($refusals !== []) {
            throw new Refused($refusals);
        }
    }
}
