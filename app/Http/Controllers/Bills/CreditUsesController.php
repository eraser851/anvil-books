<?php

namespace App\Http\Controllers\Bills;

use Anvil\Core\Clock;
use App\Bills\BillPayments;
use App\Bills\BillSettlements;
use App\Bills\CreditUses;
use App\Bills\PayablesSettings;
use App\Http\Bills\BillLinks;
use App\Http\Bills\Sent;
use App\Http\Bills\SettlementWords;
use App\Http\Bills\UseForm;
use App\Http\Books\Problems;
use App\Http\Controllers\Controller;
use App\Http\Expenses\ExpenseChoices;
use App\Http\Sales\Settling;
use App\Invoicing\RequestKeys;
use App\Ledger\Dates;
use App\Ledger\Lock;
use App\Ledger\Reasons;
use App\Ledger\Refusal;
use App\Ledger\Refused;
use App\Models\BillApplication;
use App\Models\BillPayment;
use App\Models\Contact;
use App\Models\VendorBill;
use App\Models\VendorCredit;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * "Use a credit": what a vendor holds of yours, a payment's rest or a vendor
 * credit, put on open bills (mockups/books-0.11, BM300); and taking off a bill
 * what was put on it. Neither posts anything. Using asks no question, as
 * applying a customer's credit does not; taking off gives its reason, and
 * asks. Every rule is App\Bills\CreditUses'.
 */
class CreditUsesController extends Controller
{
    public function __construct(
        private readonly CreditUses $uses,
        private readonly BillPayments $payments,
        private readonly BillSettlements $settlements,
        private readonly PayablesSettings $settings,
        private readonly Lock $lock,
    ) {}

    /** The form, empty or for a vendor (?vendor=), its amounts proposed. */
    public function create(Request $request): Response
    {
        $vendor = is_string($request->query('vendor')) ? (string) Sent::id($request->query('vendor')) : '';

        return $this->page(UseForm::blank(Clock::date(), $vendor)->filled($this->payments, $this->settlements), new Problems);
    }

    /** The form, sent: drawn again for its vendor and date, or used. */
    public function store(Request $request): Response|RedirectResponse
    {
        $form = UseForm::fromRequest($request, Clock::date());

        if ($request->input('action') !== 'use') {
            return $this->page($form->filled($this->payments, $this->settlements), new Problems);
        }

        $problems = new Problems;
        $amounts = $form->amounts($problems);
        $vendor = $form->contact();
        $uses = $vendor === null || ! Dates::isDate($form->date) ? [] : $this->uses->proposeUses($vendor->id, $form->date, $amounts)['uses'];
        $fields = ['contact_id' => $form->vendor, 'applied_date' => $form->date, 'uses' => $uses];

        if ($problems->any()) {
            return $this->refused($form, $amounts === [] ? [] : $this->uses->preview($fields)['refusals'], $uses, $problems);
        }

        try {
            $rows = $this->uses->record($fields, $form->key);
        } catch (Refused $refused) {
            return $this->refused($form, $refused->refusals(), $uses, $problems);
        }

        return $this->used($rows);
    }

    /** @param BillApplication $application what was put on a bill; what took one off has no form */
    public function takeOffForm(BillApplication $application): Response|RedirectResponse
    {
        abort_if($application->releases_application_id !== null, 404);

        return self::isOff($application)
            ? redirect()->to(BillLinks::to($this->bill($application)))
            : $this->takeOffPage($application, $this->starts($application), '', RequestKeys::make(), new Problems);
    }

    public function takeOff(Request $request, BillApplication $application): Response|RedirectResponse
    {
        abort_if($application->releases_application_id !== null, 404);
        [$date, $reason, $key, $step] = [Sent::text($request, 'date'), Sent::text($request, 'reason'), Sent::key($request), Sent::text($request, 'step')];

        if ($step === 'edit') {
            return $this->takeOffPage($application, $date, $reason, $key, new Problems);
        }

        // A date that is not one is said here: the service takes only dates.
        $refusals = Dates::isDate($date) ? ($step === 'confirm' ? [] : $this->uses->refusalsOn($application, $date, $reason)) : [
            Refusal::of(Reasons::DATE_INVALID),
            ...array_filter($this->uses->refusalsOn($application, $this->starts($application), $reason), static fn (Refusal $refusal): bool => (SettlementWords::TAKE_OFF[$refusal->reason] ?? null) !== 't-date'),
        ];

        if ($refusals !== []) {
            return $this->takeOffRefused($refusals, $application, $date, $reason, $key);
        }

        if ($step !== 'confirm') {
            return $this->takeOffQuestion($application, $date, $reason, $key);
        }

        try {
            $release = $this->uses->takeOff($application, $date, $reason, $key);
        } catch (Refused $refused) {
            return $this->takeOffRefused($refused->refusals(), $application, $date, $reason, $key);
        }

        $bill = $this->bill($application);

        return redirect()->to(BillLinks::to($bill))->with('news', [
            'done' => sprintf('%s of %s was taken off %s', Settling::words($application->amount_minor), $this->source($application)->label(), $bill->label()), 'entry' => null, 'entry_id' => null, 'again' => ! $release->wasRecentlyCreated,
        ]);
    }

    /** @param list<BillApplication> $rows what the form put on bills, one bill or several of one vendor */
    private function used(array $rows): RedirectResponse
    {
        $on = [];

        foreach ($rows as $row) {
            $on[$row->vendor_bill_id] = ($on[$row->vendor_bill_id] ?? 0) + $row->amount_minor;
        }

        $names = array_map(static fn (int $id, int $amount): string => Settling::words($amount)." of credit was used on Bill {$id}", array_keys($on), $on);

        return redirect()->route('expenses.bills.show', array_key_first($on))->with('news', [
            'done' => implode(', and ', $names), 'entry' => null, 'entry_id' => null, 'again' => ! $rows[0]->wasRecentlyCreated,
        ]);
    }

    /**
     * @param  list<Refusal>  $refusals
     * @param  list<array{from_type: string|null, from_id: int|null, vendor_bill_id: int, amount_minor: int}>  $uses
     */
    private function refused(UseForm $form, array $refusals, array $uses, Problems $problems): Response
    {
        $listed = array_map(static fn (array $row): int => $row['bill']->id, $this->open($form));
        $held = array_sum(array_column($this->held($form), 'left'));
        SettlementWords::useRefused($refusals, $form, array_column($uses, 'vendor_bill_id'), $listed, $held, $problems, $this->lock->closedThrough());

        return $this->page($form, $problems, 422);
    }

    /** @return list<array{source: BillPayment|VendorCredit, left: int}> */
    private function held(UseForm $form): array
    {
        $vendor = $form->contact();

        return $vendor === null || ! Dates::isDate($form->date) ? [] : $this->settlements->held($vendor->id, $form->date);
    }

    /** @return list<array{bill: VendorBill, owed: int}> */
    private function open(UseForm $form): array
    {
        $vendor = $form->contact();

        return $vendor === null || ! Dates::isDate($form->date) ? [] : $this->settlements->openBills($vendor->id, $form->date);
    }

    private function page(UseForm $form, Problems $problems, int $code = 200): Response
    {
        $held = $this->held($form);

        return response()->view('expenses.bills.credits.use', [
            'form' => $form,
            'problems' => $problems,
            'contact' => $form->contact(),
            'held' => $held,
            'credit' => array_sum(array_column($held, 'left')),
            'open' => $this->open($form),
            'vendors' => ExpenseChoices::vendors($form->vendor),
            'startDate' => $this->settings->startDate(),
            'closedThrough' => $this->lock->closedThrough(),
        ], $code);
    }

    private static function isOff(BillApplication $application): bool
    {
        return BillApplication::query()->where('releases_application_id', $application->id)->exists();
    }

    private function bill(BillApplication $application): VendorBill
    {
        return VendorBill::query()->with('contact')->findOrFail($application->vendor_bill_id);
    }

    private function source(BillApplication $application): BillPayment|VendorCredit
    {
        return BillSettlements::source($application->from_type, $application->from_id) ?? abort(404);
    }

    private function starts(BillApplication $application): string
    {
        return Settling::startDate(Clock::date(), Dates::plain((string) $application->applied_date));
    }

    /** @param list<Refusal> $refusals */
    private function takeOffRefused(array $refusals, BillApplication $application, string $date, string $reason, string $key): Response
    {
        $problems = new Problems;
        SettlementWords::takeOffRefused($refusals, $date, $problems, $this->lock->closedThrough());

        return $this->takeOffPage($application, $date, $reason, $key, $problems, 422);
    }

    private function takeOffPage(BillApplication $application, string $date, string $reason, string $key, Problems $problems, int $code = 200): Response
    {
        return response()->view('expenses.bills.take-off-form', [
            'application' => $application,
            'bill' => $this->bill($application),
            'source' => $this->source($application),
            'applied' => Dates::plain((string) $application->applied_date),
            'date' => $date,
            'reason' => $reason,
            'key' => $key,
            'problems' => $problems,
            'closedThrough' => $this->lock->closedThrough(),
        ], $code);
    }

    /** "Take $38.15 off Bill 7?": what is owed and held again, and that nothing posts. */
    private function takeOffQuestion(BillApplication $application, string $date, string $reason, string $key): Response
    {
        [$bill, $source] = [$this->bill($application), $this->source($application)];
        [$amount, $words, $applied] = [Settling::words($application->amount_minor), Dates::words($date), Dates::plain((string) $application->applied_date)];

        return response()->view('invoicing.settle.confirm', [
            'title' => "Take {$amount} off {$bill->label()}?",
            'eyebrow' => $bill->label(),
            'facts' => [['Vendor', (string) Contact::query()->whereKey($bill->contact_id)->value('name'), null], ['Put on it', "{$source->label()}, {$amount}, on ".Dates::words($applied), null], ['Date', $words, $date], ['Reason', $reason, null]],
            'points' => [
                "{$bill->label()} is owed {$amount} more from {$words}.",
                "The {$amount} of {$source->label()} is left as credit again: it can pay another bill, or be refunded.",
                "{$bill->label()} and {$source->label()} keep both lines, what was put on and what was taken off.",
                'Nothing posts to the books: what you owe the vendor in all does not change.',
            ],
            'posts' => null,
            'postsTitle' => '',
            'postsNote' => null,
            'action' => route('expenses.bills.take-off.store', $application),
            'hidden' => ['date' => $date, 'reason' => $reason, 'key' => $key],
            'button' => 'Take it off',
            'back' => 'Back to the form, as typed',
        ]);
    }
}
