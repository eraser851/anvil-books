<?php

namespace App\Http\Controllers\Books;

use Anvil\Core\Clock;
use Anvil\Core\Money;
use App\Bills\PayablesSettings;
use App\Contacts\Contacts;
use App\Expenses\ExpenseAccounts;
use App\Expenses\Vendors;
use App\Http\Books\Problems;
use App\Http\Controllers\Controller;
use App\Http\Expenses\ExpenseChoices;
use App\Ledger\Reasons;
use App\Ledger\Refused;
use App\Ledger\Reports\ByContact;
use App\Models\Contact;
use App\Models\LedgerAccount;
use App\Models\LedgerLine;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

/**
 * Customers and vendors (mockups/books-0.6: contacts, contacts-empty, contact,
 * contact-errors): the list with what each owes you and you owe them today
 * (receivables and payables by contact, App\Ledger\Reports\ByContact), a
 * contact's page (its details, what it owes or is owed, and the lines that
 * name it), adding, changing, retiring and bringing back. The rules are
 * App\Contacts\Contacts'. A vendor's form has one field more, its default
 * account (mockups/books-0.8, BM180), and, once bills have a start date, its
 * payment terms (mockups/books-0.11's answers); their rules are App\Expenses\Vendors'.
 */
class ContactsController extends Controller
{
    /** How many of the lines that name a contact its page shows at a time (R293). */
    public const LINES_PER_PAGE = 50;

    /** The fields of the form, by the id each has on the page. */
    private const FIELDS = ['name' => 'ct-name', 'email' => 'ct-email', 'phone' => 'ct-phone', 'address' => 'ct-address', 'note' => 'ct-note'];

    /** Why an account can't be a vendor's default (App\Expenses\ExpenseAccounts). */
    private const ACCOUNT_REASONS = [Reasons::UNKNOWN_ACCOUNT, Reasons::RETIRED_ACCOUNT, Reasons::ACCOUNT_NOT_ALLOWED_ON_EXPENSE];

    public function __construct(
        private readonly Contacts $contacts,
        private readonly ByContact $byContact,
        private readonly Vendors $vendors,
        private readonly PayablesSettings $payables,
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

    /** An empty form; ?vendor=1 starts it marked a vendor (Expenses › Vendors, Add a vendor). */
    public function create(Request $request): Response
    {
        return $this->form(null, ['is_vendor' => $request->query('vendor') === '1'] + self::values(null), new Problems);
    }

    public function store(Request $request): Response|RedirectResponse
    {
        $values = self::typed($request);

        try {
            $contact = $this->save($request, null, $values);
        } catch (Refused $refused) {
            return $this->form(null, $values, self::problems($refused), 422, self::typedAccount($request), self::typedTerms($request));
        }

        return redirect()->route('contacts.show', $contact)->with('status', "{$contact->name} is added.");
    }

    /** A contact, with the lines that name it: LINES_PER_PAGE to a page, ?page=2. A page past the end is the last; what is not a page is the first. */
    public function show(Request $request, Contact $contact): Response
    {
        $asked = $request->query('page');

        return $this->form($contact, self::values($contact), new Problems, page: is_string($asked) && preg_match('/^\d{1,9}$/D', $asked) === 1 ? (int) $asked : 1);
    }

    public function update(Request $request, Contact $contact): Response|RedirectResponse
    {
        $values = self::typed($request);

        try {
            $this->save($request, $contact, $values);
        } catch (Refused $refused) {
            return $this->form($contact, $values, self::problems($refused), 422, self::typedAccount($request), self::typedTerms($request));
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

    /**
     * The contact, and its default account and payment terms when the form had their fields (it has them for a vendor), in
     * one transaction: saved together or not at all, with everything that is wrong said at once.
     *
     * @param  array{name: string, is_customer: bool, is_vendor: bool, email: string|null, phone: string|null, address: string|null, note: string|null}  $values
     *
     * @throws Refused nothing was written
     */
    private function save(Request $request, ?Contact $contact, array $values): Contact
    {
        return DB::transaction(function () use ($request, $contact, $values): Contact {
            $typed = self::typedAccount($request);
            $account = $typed === null || $typed === '' ? null : (ctype_digit($typed) ? (int) $typed : 0);
            $typedTerms = self::typedTerms($request);
            // What is not a number of days is no terms the service takes: it is refused as one below zero.
            $terms = $typedTerms === null || $typedTerms === '' ? null : (ctype_digit($typedTerms) && strlen($typedTerms) < 10 ? (int) $typedTerms : -1);
            $wasVendor = $contact?->is_vendor === true;
            $refusals = [];

            // A vendor's account and terms first, so they can be changed in the same form that stops it being a vendor.
            if ($wasVendor) {
                foreach ([
                    $typed === null ? null : fn (): Contact => $this->vendors->setDefaultAccount($contact, $account),
                    $typedTerms === null ? null : fn (): Contact => $this->vendors->setTerms($contact, $terms),
                ] as $set) {
                    try {
                        $set === null || $set();
                    } catch (Refused $refused) {
                        array_push($refusals, ...$refused->refusals());
                    }
                }
            }

            try {
                $contact = $contact === null ? $this->contacts->create($values) : $this->contacts->change($contact, $values);

                if ($typed !== null && ! $wasVendor) {
                    $this->vendors->setDefaultAccount($contact, $account);
                }

                if ($typedTerms !== null && ! $wasVendor) {
                    $this->vendors->setTerms($contact, $terms);
                }
            } catch (Refused $refused) {
                array_push($refusals, ...$refused->refusals());

                // The same of its terms, when they were not what was refused.
                if (! $wasVendor && ! in_array(Reasons::TERMS_INVALID, $refused->reasons(), true)) {
                    array_push($refusals, ...Vendors::termsRefusals($terms));
                }

                // The contact itself was refused before its account was looked at: say what is wrong with that too.
                if ($account !== null && ! $wasVendor && array_intersect($refused->reasons(), self::ACCOUNT_REASONS) === []) {
                    array_push($refusals, ...ExpenseAccounts::refusals(LedgerAccount::query()->find($account)));
                }
            }

            return $refusals === [] ? $contact : throw new Refused($refusals);
        });
    }

    /** What the default account field sent ('' is "None"), or null when the form had no such field. */
    private static function typedAccount(Request $request): ?string
    {
        $sent = $request->input('default_account');

        // A list, which no form of Anvil Books sends, is no account: it is refused as one that is not known.
        return $request->has('default_account') ? (is_scalar($sent) || $sent === null ? trim((string) $sent) : 'list') : null;
    }

    /** What the payment terms field sent ('' is none), or null when the form had no such field. */
    private static function typedTerms(Request $request): ?string
    {
        $sent = $request->input('vendor_terms');

        return $request->has('vendor_terms') ? (is_scalar($sent) || $sent === null ? trim((string) $sent) : 'list') : null;
    }

    /**
     * @param  array{name: string, is_customer: bool, is_vendor: bool, email: string|null, phone: string|null, address: string|null, note: string|null}  $values
     * @param  string|null  $account  the default account as sent, on a form sent back
     * @param  string|null  $terms  the payment terms as sent, on a form sent back
     */
    private function form(?Contact $contact, array $values, Problems $problems, int $code = 200, ?string $account = null, ?string $terms = null, int $page = 1): Response
    {
        $today = Clock::date();
        $owes = null;
        $owed = null;
        $lines = collect();
        [$count, $pages] = [0, 1];

        if ($contact !== null) {
            $report = $this->byContact->on($today);
            $owes = self::amounts($report->receivables['rows'])[$contact->id] ?? null;
            $owed = self::amounts($report->payables['rows'])[$contact->id] ?? null;
            $count = LedgerLine::query()->where('contact_id', $contact->id)->count();
            $pages = max(1, (int) ceil($count / self::LINES_PER_PAGE));
            $page = min(max(1, $page), $pages);
            // One order on every engine: no two lines of an entry have the same number.
            $lines = LedgerLine::query()
                ->where('ledger_lines.contact_id', $contact->id)
                ->join('ledger_entries', 'ledger_entries.id', '=', 'ledger_lines.entry_id')
                ->with('account')
                ->orderByDesc('ledger_lines.entry_date')->orderByDesc('ledger_entries.id')->orderBy('ledger_lines.line_no')
                ->offset(($page - 1) * self::LINES_PER_PAGE)->limit(self::LINES_PER_PAGE)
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
            'lineCount' => $count,
            'page' => $page,
            'pages' => $pages,
            'perPage' => self::LINES_PER_PAGE,
            // Terms give a bill its due date, so they are asked for once bills have a start date.
            'terms' => $values['is_vendor'] || $terms !== null ? ($terms ?? (string) $contact?->vendor_terms_days) : null,
            'asksTerms' => $this->payables->startDate() !== null,
        ] + ($values['is_vendor'] || $account !== null ? self::accounts($account ?? (string) $contact?->default_account_id) : ['account' => null]), $code);
    }

    /**
     * The default account field: the one chosen, the accounts an expense's line may name, and the chosen one when it is
     * not among them (retired since, refused, or payables once bills have a start date).
     *
     * @return array{account: string, accounts: list<array{label: string, options: list<array{0: int, 1: string}>}>, accountNotOffered: LedgerAccount|null}
     */
    private static function accounts(string $chosen): array
    {
        $chart = ExpenseChoices::chart();
        $account = ctype_digit($chosen) ? $chart->get((int) $chosen) : null;

        return ['account' => $chosen, 'accounts' => ExpenseChoices::lineAccounts($chart), 'accountNotOffered' => $account !== null && (ExpenseAccounts::refusals($account) !== [] || app(PayablesSettings::class)->keeps($account)) ? $account : null];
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
            if ($refusal->reason === Reasons::NOT_A_VENDOR) {
                $problems->add($refusal->sentence, 'ct-kind', null, null, null, 'ct-vendor');

                continue;
            }

            $field = match ($refusal->reason) {
                Reasons::NAME_REQUIRED => 'ct-name',
                Reasons::TERMS_INVALID => 'ct-terms',
                default => in_array($refusal->reason, self::ACCOUNT_REASONS, true) ? 'ct-default' : null,
            };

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
