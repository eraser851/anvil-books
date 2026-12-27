<?php

namespace App\Http\Controllers\Bills;

use App\Bills\BillForms;
use App\Bills\CarriedIn;
use App\Bills\CarriedInCheck;
use App\Bills\PayablesSettings;
use App\Http\Bills\BillWords;
use App\Http\Books\Problems;
use App\Http\Controllers\Controller;
use App\Http\Expenses\ExpenseChoices;
use App\Http\Sales\Settling;
use App\Invoicing\RequestKeys;
use App\Ledger\Reasons;
use App\Ledger\Refused;
use App\Models\Contact;
use App\Models\LedgerAccount;
use App\Models\VendorBill;
use App\Models\VendorCredit;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Settings › Bills › Carried-in bills (mockups/books-0.11, BM307 and BM308):
 * the bills and credits from before the start date that are still open, entered
 * so they can be paid and aged, and the check, vendor by vendor, that they
 * equal payables on the day before the start. They post nothing and are never
 * changed (App\Bills\CarriedIn).
 */
class CarriedInBillsController extends Controller
{
    /** The form's fields, but its key. */
    private const FIELDS = ['vendor', 'number', 'date', 'due', 'amount', 'memo', 'another'];

    public function __construct(
        private readonly CarriedIn $carriedIn,
        private readonly CarriedInCheck $check,
        private readonly PayablesSettings $settings,
    ) {}

    public function show(): Response
    {
        return $this->page(array_fill_keys(self::FIELDS, '') + ['key' => RequestKeys::make()], new Problems);
    }

    public function store(Request $request): Response|RedirectResponse
    {
        $text = static fn (string $name): string => is_string($request->input($name)) ? trim((string) $request->input($name)) : '';
        $values = array_combine(self::FIELDS, array_map($text, self::FIELDS)) + ['key' => preg_match('/\A[0-9a-f]{32}\z/', $text('key')) === 1 ? $text('key') : RequestKeys::make()];
        $credit = $text('kind') === 'credit';
        $problems = new Problems;
        $amount = Settling::amount($values['amount'], $problems, 'ci-amount', 'the amount');

        if ($problems->any()) {
            return $this->page($values, $problems, 422, $credit);
        }

        $vendor = ctype_digit($values['vendor']) ? Contact::query()->find((int) $values['vendor']) : null;
        $same = $credit ? null : BillForms::sameNumber($vendor, $values['number'] === '' ? null : $values['number']);
        $fields = ['contact_id' => $values['vendor'], 'number' => $values['number'], 'total_minor' => $amount, 'memo' => $values['memo']];

        try {
            $entered = $credit
                ? $this->carriedIn->credit($fields + ['credit_date' => $values['date']], $values['key'])
                // The tick answers for the bill that has the number, as on a new bill's form (App\Http\Bills\BillForm).
                : $this->carriedIn->bill($fields + ['bill_date' => $values['date'], 'due_date' => $values['due'], 'another_bill' => $same !== null && $values['another'] === (string) $same->id], $values['key']);
        } catch (Refused $refused) {
            BillWords::carriedInRefused($refused->refusals(), $same, $vendor, $credit, $values['amount'], $problems);

            return $this->page($values, $problems, 422, $credit, in_array(Reasons::DUPLICATE_BILL_NUMBER, $refused->reasons(), true) || ($same !== null && $values['another'] === (string) $same->id) ? $same : null);
        }

        return redirect()->route('bills-settings.carry-in')->with('status', $entered->wasRecentlyCreated ? "{$entered->label()} was carried in." : "{$entered->label()} was carried in already, with this form. Nothing new was entered.");
    }

    /**
     * @param  array<string, string>  $values
     * @param  bool  $credit  whether the refused form was a credit
     * @param  VendorBill|null  $same  the vendor's bill that has the number, when the form asks about it
     */
    private function page(array $values, Problems $problems, int $code = 200, bool $credit = false, ?VendorBill $same = null): Response
    {
        $startDate = $this->settings->startDate();
        // A vendor with nothing carried in and nothing on payables has nothing to check.
        $rows = array_filter($this->check->byVendor(), static fn (array $row): bool => [$row['carried_in_bills'], $row['carried_in_credits'], $row['payables']] !== [0, 0, 0]);

        return response()->view('expenses.bills.carried-in', [
            'values' => $values,
            'problems' => $problems,
            'credit' => $credit,
            'same' => $same,
            'startDate' => $startDate,
            'on' => $this->check->on(),
            'rows' => $rows,
            'matches' => $this->check->matches(),
            'bills' => VendorBill::query()->with('contact')->where('kind', VendorBill::KIND_CARRIED_IN)->orderBy('bill_date')->orderBy('id')->get(),
            'credits' => VendorCredit::query()->with('contact')->where('kind', VendorCredit::KIND_CARRIED_IN)->orderBy('credit_date')->orderBy('id')->get(),
            // One retired since is offered while payables hold something for it.
            'vendors' => ExpenseChoices::vendors($values['vendor'], array_keys($rows)),
            'payables' => LedgerAccount::query()->where('role', 'payables')->first(),
        ], $code);
    }
}
