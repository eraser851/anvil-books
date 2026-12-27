<?php

namespace App\Contacts;

use Anvil\Core\Clock;
use App\Bills\BillSettlements;
use App\History\Action;
use App\History\History;
use App\Invoicing\Customers;
use App\Ledger\Reasons;
use App\Ledger\Refusal;
use App\Ledger\Refused;
use App\Models\Contact;
use Illuminate\Support\Facades\DB;

/**
 * Customers and vendors (the framework plan's F17, minimal): a name, whether
 * the contact is a customer, a vendor or both, and an email, a phone, one
 * address and a note, each optional. Adding, changing, retiring and bringing
 * back; never deleting (a contact named on a line is kept by the lines'
 * foreign key).
 *
 * Refused, with nothing written: no name (name_required), neither customer
 * nor vendor (customer_or_vendor, in the mockups' words: "Mark Brightwater
 * Mutual a customer, a vendor or both."), a field longer than its column
 * (too_long). A retired contact stays on every line and report, and posting
 * may still name it (order step 7); retiring only takes it out of the lists
 * a person picks from. It is refused for two things only: a customer that
 * owes something on its invoices or holds credit (customer_has_balance; the
 * invoicing plan's section M), and a vendor that is owed something on its
 * bills or holds credit (vendor_has_balance; the bills plan's section J).
 *
 * Each write is one history line. Each method joins the caller's transaction
 * when one is open.
 *
 * Fields: ['name' => ..., 'is_customer' => bool, 'is_vendor' => bool,
 * 'email' => ?string, 'phone' => ?string, 'address' => ?string, 'note' =>
 * ?string]; for a change, only the fields that change.
 */
final class Contacts
{
    public function __construct(private readonly Customers $customers, private readonly BillSettlements $bills) {}

    /** Each text field and the most characters it holds. */
    public const LIMITS = ['name' => 200, 'email' => 255, 'phone' => 40, 'address' => 2000, 'note' => 2000];

    /** How each field is named in a sentence. */
    private const FIELD_NAMES = ['name' => 'A name', 'email' => 'An email address', 'phone' => 'A phone number', 'address' => 'An address', 'note' => 'A note'];

    /**
     * @param  array{name: string, is_customer: bool, is_vendor: bool, email?: string|null, phone?: string|null, address?: string|null, note?: string|null}  $fields
     *
     * @throws Refused nothing was written
     */
    public function create(array $fields): Contact
    {
        return DB::transaction(function () use ($fields): Contact {
            $values = $this->normalised($fields, null);
            $this->refuse($values);

            $contact = Contact::query()->create($values + ['retired_at' => null]);
            History::record(Action::CONTACT_CREATED, Action::SUBJECT_CONTACT, $contact->id, null, self::describe($contact));

            return $contact;
        });
    }

    /**
     * Change a contact. Nothing changed, nothing written.
     *
     * @param  array{name?: string, is_customer?: bool, is_vendor?: bool, email?: string|null, phone?: string|null, address?: string|null, note?: string|null}  $fields
     * @param  string|null  $batch  a history batch id, when this change is one of several made together
     *
     * @throws Refused nothing was written
     */
    public function change(Contact|int $contact, array $fields, ?string $batch = null): Contact
    {
        return DB::transaction(function () use ($contact, $fields, $batch): Contact {
            $contact = $this->find($contact);
            $values = $this->normalised($fields, $contact);
            $changed = array_filter($values, static fn (mixed $value, string $key): bool => $contact->getAttribute($key) !== $value, ARRAY_FILTER_USE_BOTH);

            if ($changed === []) {
                return $contact;
            }

            $this->refuse($values);

            $before = array_intersect_key(self::describe($contact), $changed);
            $contact->fill($changed)->save();
            History::record(Action::CONTACT_CHANGED, Action::SUBJECT_CONTACT, $contact->id, $before, array_intersect_key(self::describe($contact), $changed), $batch);

            return $contact;
        });
    }

    /**
     * Retire a contact: it leaves the lists a person picks from. A retired
     * contact is left as it is. A customer that owes something on its
     * invoices or holds credit today is not retired (customer_has_balance;
     * App\Invoicing\Customers::retireRefusals() says what it owes and holds),
     * and neither is a vendor that is owed something or holds credit
     * (vendor_has_balance; App\Bills\BillSettlements::retireRefusals()).
     *
     * @throws Refused nothing was written
     */
    public function retire(Contact|int $contact): Contact
    {
        return DB::transaction(function () use ($contact): Contact {
            $contact = $this->find($contact);

            if ($contact->retired_at !== null) {
                return $contact;
            }

            $refusals = [...$this->customers->retireRefusals($contact, Clock::date()), ...$this->bills->retireRefusals($contact, Clock::date())];

            if ($refusals !== []) {
                throw new Refused($refusals);
            }

            $contact->forceFill(['retired_at' => Clock::utc()])->save();
            History::record(Action::CONTACT_RETIRED, Action::SUBJECT_CONTACT, $contact->id, ['retired_at' => null], ['retired_at' => $contact->retired_at?->format('Y-m-d H:i:s')]);

            return $contact;
        });
    }

    /** Bring a retired contact back. One that is not retired is left as it is. */
    public function restore(Contact|int $contact): Contact
    {
        return DB::transaction(function () use ($contact): Contact {
            $contact = $this->find($contact);

            if ($contact->retired_at === null) {
                return $contact;
            }

            $before = ['retired_at' => $contact->retired_at->format('Y-m-d H:i:s')];
            $contact->forceFill(['retired_at' => null])->save();
            History::record(Action::CONTACT_RESTORED, Action::SUBJECT_CONTACT, $contact->id, $before, ['retired_at' => null]);

            return $contact;
        });
    }

    /**
     * @return array<string, mixed>
     */
    public static function describe(Contact $contact): array
    {
        return [
            'name' => $contact->name,
            'is_customer' => $contact->is_customer,
            'is_vendor' => $contact->is_vendor,
            'email' => $contact->email,
            'phone' => $contact->phone,
            'address' => $contact->address,
            'note' => $contact->note,
        ];
    }

    /**
     * @param  array<string, mixed>  $fields
     * @return array{name: string, is_customer: bool, is_vendor: bool, email: string|null, phone: string|null, address: string|null, note: string|null}
     */
    private function normalised(array $fields, ?Contact $existing): array
    {
        $optional = static fn (mixed $value): ?string => $value === null || trim((string) $value) === '' ? null : trim((string) $value);
        $values = [
            'name' => array_key_exists('name', $fields) ? trim((string) $fields['name']) : (string) $existing?->name,
            'is_customer' => array_key_exists('is_customer', $fields) ? (bool) $fields['is_customer'] : (bool) $existing?->is_customer,
            'is_vendor' => array_key_exists('is_vendor', $fields) ? (bool) $fields['is_vendor'] : (bool) $existing?->is_vendor,
        ];

        foreach (['email', 'phone', 'address', 'note'] as $field) {
            $values[$field] = array_key_exists($field, $fields) ? $optional($fields[$field]) : $existing?->getAttribute($field);
        }

        return $values;
    }

    /**
     * @param  array{name: string, is_customer: bool, is_vendor: bool, email: string|null, phone: string|null, address: string|null, note: string|null}  $values
     *
     * @throws Refused
     */
    private function refuse(array $values): void
    {
        $refusals = [];

        if ($values['name'] === '') {
            $refusals[] = Refusal::of(Reasons::NAME_REQUIRED, 'Give the contact a name.');
        }

        if (! $values['is_customer'] && ! $values['is_vendor']) {
            $refusals[] = Refusal::of(Reasons::CUSTOMER_OR_VENDOR, $values['name'] === ''
                ? Reasons::sentence(Reasons::CUSTOMER_OR_VENDOR)
                : "Mark {$values['name']} a customer, a vendor or both.");
        }

        foreach (self::LIMITS as $field => $limit) {
            if ($values[$field] !== null && mb_strlen($values[$field]) > $limit) {
                $refusals[] = Refusal::of(Reasons::TOO_LONG, self::FIELD_NAMES[$field]." is at most {$limit} characters.");
            }
        }

        if ($refusals !== []) {
            throw new Refused($refusals);
        }
    }

    private function find(Contact|int $contact): Contact
    {
        return Contact::query()->whereKey($contact instanceof Contact ? $contact->id : $contact)->lockForUpdate()->firstOrFail();
    }
}
