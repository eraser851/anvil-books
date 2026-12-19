<?php

namespace App\Http\Controllers\Sales;

use Anvil\Core\Clock;
use App\Contacts\Contacts;
use App\Http\Books\Problems;
use App\Http\Controllers\Controller;
use App\Invoicing\Customers;
use App\Invoicing\InvoicingSettings;
use App\Invoicing\Receivables;
use App\Invoicing\Settlements;
use App\Ledger\Reasons;
use App\Ledger\Refusal;
use App\Ledger\Refused;
use App\Models\Contact;
use App\Models\LedgerAccount;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

/**
 * Sales › Customers (mockups/books-0.7: customers, customers-empty,
 * customer-form): the customers with what each owes, is overdue and holds as
 * credit today (Receivables, Settlements), and a customer's form: the
 * contact's details (App\Contacts\Contacts) and its invoicing terms and tax
 * exemption (App\Invoicing\Customers), saved together or not at all. A
 * customer is a contact marked as one; its own page is the contact's.
 */
class CustomersController extends Controller
{
    /** The fields of the form, by the id each has on the page. */
    private const FIELDS = ['name' => 'ct-name', 'email' => 'ct-email', 'phone' => 'ct-phone', 'address' => 'ct-address'];

    public function __construct(
        private readonly Contacts $contacts,
        private readonly Customers $customers,
        private readonly Receivables $receivables,
        private readonly Settlements $settlements,
        private readonly InvoicingSettings $settings,
    ) {}

    public function index(): Response
    {
        $customers = Contact::query()->where('is_customer', true)->orderBy('name')->orderBy('id')->get();
        $startDate = $this->settings->startDate();

        if ($customers->isEmpty()) {
            return response()->view('invoicing.customers.empty', ['startDate' => $startDate]);
        }

        $today = Clock::date();
        $figures = [];

        foreach ($customers as $customer) {
            $figures[$customer->id] = ['owed' => 0, 'overdue' => 0, 'credit' => 0, 'oldest' => null];
        }

        foreach ($this->receivables->invoicesOn($today) as $invoice) {
            if ($invoice['open_minor'] === 0 || ! isset($figures[$invoice['contact_id']])) {
                continue;
            }

            $row = &$figures[$invoice['contact_id']];
            $row['owed'] += $invoice['open_minor'];
            $row['overdue'] += $invoice['days_past_due'] > 0 ? $invoice['open_minor'] : 0;
            $row['oldest'] = $row['oldest'] === null || $invoice['due_date'] < $row['oldest'] ? $invoice['due_date'] : $row['oldest'];
            unset($row);
        }

        foreach ($this->settlements->creditsOn($today, $customers->pluck('id')->all()) as $contactId => $credit) {
            if (isset($figures[$contactId])) {
                $figures[$contactId]['credit'] = (int) $credit;
            }
        }

        return response()->view('invoicing.customers.index', [
            'customers' => $customers,
            'figures' => $figures,
            'today' => $today,
            'receivables' => LedgerAccount::query()->where('role', 'receivables')->first(),
            'startDate' => $startDate,
        ]);
    }

    public function create(): Response
    {
        return $this->form(null, self::values(null), new Problems);
    }

    public function store(Request $request): Response|RedirectResponse
    {
        $values = self::typed($request);
        $problems = self::parsed($values);

        if ($problems->any()) {
            return $this->form(null, $values, $problems, 422);
        }

        try {
            $contact = DB::transaction(function () use ($values): Contact {
                $contact = $this->contacts->create(self::contactFields($values));
                $this->customers->change($contact, self::customerFields($values));

                return $contact;
            });
        } catch (Refused $refused) {
            return $this->form(null, $values, self::problems($refused->refusals()), 422);
        }

        return redirect()->route('contacts.show', $contact)->with('status', "{$contact->name} is added.");
    }

    public function edit(Contact $contact): Response
    {
        return $this->form($contact, self::values($contact), new Problems);
    }

    public function update(Request $request, Contact $contact): Response|RedirectResponse
    {
        $values = self::typed($request);
        $problems = self::parsed($values);

        if ($problems->any()) {
            return $this->form($contact, $values, $problems, 422);
        }

        $refusals = [];

        try {
            DB::transaction(function () use ($contact, $values, &$refusals): void {
                // Both are asked, so every reason is said at once; any refusal undoes both.
                try {
                    $this->contacts->change($contact, self::contactFields($values));
                } catch (Refused $refused) {
                    array_push($refusals, ...$refused->refusals());
                }

                try {
                    $this->customers->change($contact, self::customerFields($values));
                } catch (Refused $refused) {
                    array_push($refusals, ...$refused->refusals());
                }

                if ($refusals !== []) {
                    throw new Refused($refusals);
                }
            });
        } catch (Refused $refused) {
            return $this->form($contact, $values, self::problems($refused->refusals()), 422);
        }

        return redirect()->route('contacts.show', $contact)->with('status', 'Saved.');
    }

    /** @param array<string, mixed> $values */
    private function form(?Contact $contact, array $values, Problems $problems, int $code = 200): Response
    {
        return response()->view('invoicing.customers.form', [
            'contact' => $contact,
            'values' => $values,
            'problems' => $problems,
            'defaultTerms' => $this->settings->termsDays(),
        ], $code);
    }

    /** @return array{name: string, is_customer: bool, is_vendor: bool, email: string, phone: string, address: string, terms: string, tax_exempt: bool, tax_exempt_note: string} */
    private static function values(?Contact $contact): array
    {
        return [
            'name' => (string) $contact?->name,
            'is_customer' => $contact === null || (bool) $contact->is_customer,
            'is_vendor' => (bool) $contact?->is_vendor,
            'email' => (string) $contact?->email,
            'phone' => (string) $contact?->phone,
            'address' => (string) $contact?->address,
            'terms' => $contact?->terms_days === null ? '' : (string) $contact->terms_days,
            'tax_exempt' => (bool) $contact?->tax_exempt,
            'tax_exempt_note' => (string) $contact?->tax_exempt_note,
        ];
    }

    /** @return array{name: string, is_customer: bool, is_vendor: bool, email: string, phone: string, address: string, terms: string, tax_exempt: bool, tax_exempt_note: string} */
    private static function typed(Request $request): array
    {
        $text = static fn (string $key): string => is_string($request->input($key)) ? trim((string) $request->input($key)) : '';

        return [
            'name' => $text('name'),
            'is_customer' => $request->boolean('customer'),
            'is_vendor' => $request->boolean('vendor'),
            'email' => $text('email'),
            'phone' => $text('phone'),
            'address' => $text('address'),
            'terms' => $text('terms_days'),
            'tax_exempt' => $request->boolean('tax_exempt'),
            'tax_exempt_note' => $text('tax_exempt_note'),
        ];
    }

    /** What can't be read as typed: the terms. @param array<string, mixed> $values */
    private static function parsed(array $values): Problems
    {
        $problems = new Problems;

        if ($values['terms'] !== '' && (! ctype_digit($values['terms']) || (int) $values['terms'] > 365)) {
            $problems->add(Reasons::sentence(Reasons::TERMS_INVALID), 'ct-terms');
        }

        return $problems;
    }

    /** @param array<string, mixed> $values @return array<string, mixed> */
    private static function contactFields(array $values): array
    {
        $orNull = static fn (string $text): ?string => $text === '' ? null : $text;

        return [
            'name' => $values['name'],
            'is_customer' => $values['is_customer'],
            'is_vendor' => $values['is_vendor'],
            'email' => $orNull($values['email']),
            'phone' => $orNull($values['phone']),
            'address' => $orNull($values['address']),
        ];
    }

    /** @param array<string, mixed> $values @return array<string, mixed> */
    private static function customerFields(array $values): array
    {
        return [
            'terms_days' => $values['terms'] === '' ? null : (int) $values['terms'],
            'tax_exempt' => $values['tax_exempt'],
            'tax_exempt_note' => $values['tax_exempt_note'] === '' ? null : $values['tax_exempt_note'],
        ];
    }

    /** @param list<Refusal> $refusals */
    private static function problems(array $refusals): Problems
    {
        $problems = new Problems;

        foreach ($refusals as $refusal) {
            match ($refusal->reason) {
                Reasons::CUSTOMER_OR_VENDOR => $problems->add($refusal->sentence, 'ct-kind', null, null, null, 'ct-customer'),
                Reasons::NAME_REQUIRED => $problems->add($refusal->sentence, 'ct-name'),
                Reasons::NOT_A_CUSTOMER => $problems->add($refusal->sentence, 'ct-kind', null, null, null, 'ct-customer'),
                Reasons::TERMS_INVALID => $problems->add($refusal->sentence, 'ct-terms'),
                Reasons::NOTE_WITHOUT_EXEMPTION => $problems->add('An exemption note is kept only for a customer marked tax-exempt. Tick Tax-exempt, or clear the note.', 'ct-exempt-note'),
                Reasons::TOO_LONG => $problems->add($refusal->sentence, self::tooLongField($refusal->sentence)),
                default => $problems->add($refusal->sentence),
            };
        }

        return $problems;
    }

    private static function tooLongField(string $sentence): ?string
    {
        foreach (['A name' => 'name', 'An email address' => 'email', 'A phone number' => 'phone', 'An address' => 'address'] as $words => $key) {
            if (str_starts_with($sentence, $words)) {
                return self::FIELDS[$key];
            }
        }

        return str_contains($sentence, 'exemption') || str_contains($sentence, 'note') ? 'ct-exempt-note' : null;
    }
}
