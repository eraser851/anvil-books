<?php

namespace App\Http\Controllers\Books;

use Anvil\Core\Clock;
use Anvil\Core\Money;
use App\Contacts\Contacts;
use App\Http\Books\Problems;
use App\Http\Controllers\Controller;
use App\Ledger\Reasons;
use App\Ledger\Refused;
use App\Ledger\Reports\ByContact;
use App\Models\Contact;
use App\Models\LedgerLine;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Customers and vendors (mockups/books-0.6: contacts, contacts-empty, contact,
 * contact-errors): the list with what each owes you and you owe them today
 * (receivables and payables by contact, App\Ledger\Reports\ByContact), a
 * contact's page (its details, what it owes or is owed, and the lines that
 * name it), adding, changing, retiring and bringing back. The rules are
 * App\Contacts\Contacts'.
 */
class ContactsController extends Controller
{
    /** The fields of the form, by the id each has on the page. */
    private const FIELDS = ['name' => 'ct-name', 'email' => 'ct-email', 'phone' => 'ct-phone', 'address' => 'ct-address', 'note' => 'ct-note'];

    public function __construct(
        private readonly Contacts $contacts,
        private readonly ByContact $byContact,
    ) {}

    public function index(): Response
    {
        $contacts = Contact::query()->orderBy('name')->get();

        if ($contacts->isEmpty()) {
            return response()->view('books.contacts.empty');
        }

        $today = Clock::date();
        $report = $this->byContact->on($today);

        return response()->view('books.contacts.index', [
            'contacts' => $contacts,
            'today' => $today,
            'report' => $report,
            'owes' => self::amounts($report->receivables['rows']),
            'owed' => self::amounts($report->payables['rows']),
        ]);
    }

    public function create(): Response
    {
        return $this->form(null, self::values(null), new Problems);
    }

    public function store(Request $request): Response|RedirectResponse
    {
        $values = self::typed($request);

        try {
            $contact = $this->contacts->create($values);
        } catch (Refused $refused) {
            return $this->form(null, $values, self::problems($refused), 422);
        }

        return redirect()->route('contacts.show', $contact)->with('status', "{$contact->name} is added.");
    }

    public function show(Contact $contact): Response
    {
        return $this->form($contact, self::values($contact), new Problems);
    }

    public function update(Request $request, Contact $contact): Response|RedirectResponse
    {
        $values = self::typed($request);

        try {
            $this->contacts->change($contact, $values);
        } catch (Refused $refused) {
            return $this->form($contact, $values, self::problems($refused), 422);
        }

        return redirect()->route('contacts.show', $contact)->with('status', 'Saved.');
    }

    public function retire(Contact $contact): RedirectResponse|Response
    {
        try {
            $this->contacts->retire($contact);
        } catch (Refused $refused) {
            // A customer that owes or holds credit (mockups/books-0.7, customer-retire-refused).
            return response()->view('books.contacts.retire-refused', ['contact' => $contact, 'refused' => $refused], 422);
        }

        return redirect()->route('contacts.show', $contact)->with('status', "{$contact->name} is retired: no longer offered on new lines.");
    }

    public function restore(Contact $contact): RedirectResponse
    {
        $this->contacts->restore($contact);

        return redirect()->route('contacts.show', $contact)->with('status', "{$contact->name} is back in the lists.");
    }

    /** @param array{name: string, is_customer: bool, is_vendor: bool, email: string|null, phone: string|null, address: string|null, note: string|null} $values */
    private function form(?Contact $contact, array $values, Problems $problems, int $code = 200): Response
    {
        $today = Clock::date();
        $owes = null;
        $owed = null;
        $lines = collect();

        if ($contact !== null) {
            $report = $this->byContact->on($today);
            $owes = self::amounts($report->receivables['rows'])[$contact->id] ?? null;
            $owed = self::amounts($report->payables['rows'])[$contact->id] ?? null;
            $lines = LedgerLine::query()
                ->where('ledger_lines.contact_id', $contact->id)
                ->join('ledger_entries', 'ledger_entries.id', '=', 'ledger_lines.entry_id')
                ->with('account')
                ->orderByDesc('ledger_lines.entry_date')->orderByDesc('ledger_entries.id')->orderBy('ledger_lines.line_no')
                ->limit(200)
                ->get(['ledger_lines.*', 'ledger_entries.number', 'ledger_entries.memo as entry_memo']);
        }

        return response()->view('books.contacts.form', [
            'contact' => $contact,
            'values' => $values,
            'problems' => $problems,
            'today' => $today,
            'owes' => $owes,
            'owed' => $owed,
            'lines' => $lines,
        ], $code);
    }

    /**
     * @param  list<array{contact_id: int|null, contact: string, amount: Money}>  $rows
     * @return array<int, Money>
     */
    private static function amounts(array $rows): array
    {
        $amounts = [];

        foreach ($rows as $row) {
            if ($row['contact_id'] !== null) {
                $amounts[$row['contact_id']] = $row['amount'];
            }
        }

        return $amounts;
    }

    /** @return array{name: string, is_customer: bool, is_vendor: bool, email: string|null, phone: string|null, address: string|null, note: string|null} */
    private static function values(?Contact $contact): array
    {
        return [
            'name' => (string) $contact?->name,
            'is_customer' => (bool) $contact?->is_customer,
            'is_vendor' => (bool) $contact?->is_vendor,
            'email' => $contact?->email,
            'phone' => $contact?->phone,
            'address' => $contact?->address,
            'note' => $contact?->note,
        ];
    }

    /** @return array{name: string, is_customer: bool, is_vendor: bool, email: string|null, phone: string|null, address: string|null, note: string|null} */
    private static function typed(Request $request): array
    {
        $text = static fn (string $key): ?string => trim((string) $request->input($key, '')) === '' ? null : trim((string) $request->input($key));

        return [
            'name' => trim((string) $request->input('name', '')),
            'is_customer' => $request->boolean('customer'),
            'is_vendor' => $request->boolean('vendor'),
            'email' => $text('email'),
            'phone' => $text('phone'),
            'address' => $text('address'),
            'note' => $text('note'),
        ];
    }

    private static function problems(Refused $refused): Problems
    {
        $problems = new Problems;

        foreach ($refused->refusals() as $refusal) {
            if ($refusal->reason === Reasons::CUSTOMER_OR_VENDOR) {
                $problems->add($refusal->sentence, 'ct-kind', null, null, null, 'ct-customer');

                continue;
            }

            $field = $refusal->reason === Reasons::NAME_REQUIRED ? 'ct-name' : null;

            if ($refusal->reason === Reasons::TOO_LONG) {
                foreach (['A name' => 'name', 'An email address' => 'email', 'A phone number' => 'phone', 'An address' => 'address', 'A note' => 'note'] as $words => $key) {
                    if (str_starts_with($refusal->sentence, $words)) {
                        $field = self::FIELDS[$key];
                    }
                }
            }

            $problems->add($refusal->sentence, $field);
        }

        return $problems;
    }
}
