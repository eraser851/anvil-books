<?php

namespace App\Http\Controllers\Sales;

use Anvil\Core\AmountException;
use Anvil\Core\AmountParser;
use App\Http\Books\Problems;
use App\Http\Controllers\Controller;
use App\Http\Sales\SalesChoices;
use App\Invoicing\CarriedIn;
use App\Invoicing\CarriedInCheck;
use App\Invoicing\InvoicingSettings;
use App\Invoicing\RequestKeys;
use App\Ledger\Reasons;
use App\Ledger\Refused;
use App\Models\CreditNote;
use App\Models\Invoice;
use App\Models\LedgerAccount;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Settings › Invoicing › Carried-in items (mockups/books-0.7: carry-in,
 * carry-in-first, carry-in-difference): the open invoices and credits from
 * before the invoicing start date, entered so they can be paid and aged, and
 * the check, customer by customer, that they equal receivables on the day
 * before the start. They post nothing and are never changed (App\Invoicing\CarriedIn).
 */
class CarryInController extends Controller
{
    public function __construct(
        private readonly CarriedIn $carriedIn,
        private readonly CarriedInCheck $check,
        private readonly InvoicingSettings $settings,
    ) {}

    public function show(): Response
    {
        return $this->page(self::blank(), new Problems);
    }

    public function store(Request $request): Response|RedirectResponse
    {
        $text = static fn (string $key): string => is_string($request->input($key)) ? trim((string) $request->input($key)) : '';
        $values = [
            'customer' => $text('customer'),
            'number' => $text('number'),
            'issue_date' => $text('issue_date'),
            'due_date' => $text('due_date'),
            'amount' => $text('amount'),
            'key' => preg_match('/\A[0-9a-f]{32}\z/', $text('request_key')) === 1 ? $text('request_key') : RequestKeys::make(),
        ];
        $credit = $request->input('kind') === 'credit';
        $problems = new Problems;
        $amount = null;

        try {
            $amount = $values['amount'] === '' ? 0 : AmountParser::parse($values['amount'])->minor();
        } catch (AmountException $exception) {
            $problems->add("The amount can't be read as an amount: {$exception->getMessage()}", 'ci-amount');
        }

        if ($problems->any()) {
            return $this->page($values, $problems, 422);
        }

        try {
            if ($credit) {
                $note = $this->carriedIn->credit([
                    'contact_id' => ctype_digit($values['customer']) ? (int) $values['customer'] : null,
                    'credit_date' => $values['issue_date'],
                    'amount_minor' => $amount,
                    'note' => $values['number'] === '' ? null : $values['number'],
                ], $values['key']);
                $status = "Carried-in credit {$note->number} is entered for {$note->bill_to_name}.";
            } else {
                $invoice = $this->carriedIn->invoice([
                    'contact_id' => ctype_digit($values['customer']) ? (int) $values['customer'] : null,
                    'old_number' => $values['number'],
                    'issue_date' => $values['issue_date'],
                    'due_date' => $values['due_date'],
                    'amount_minor' => $amount,
                ]);
                $status = "Invoice {$invoice->number} is carried in for {$invoice->bill_to_name}.";
            }
        } catch (Refused $refused) {
            foreach ($refused->refusals() as $refusal) {
                $field = match ($refusal->reason) {
                    Reasons::CUSTOMER_REQUIRED, Reasons::NOT_A_CUSTOMER, Reasons::CUSTOMER_RETIRED, Reasons::UNKNOWN_CONTACT => 'ci-customer',
                    Reasons::OLD_NUMBER_REQUIRED, Reasons::OLD_NUMBER_USED => 'ci-number',
                    Reasons::TOO_LONG => 'ci-number',
                    Reasons::DATE_REQUIRED => str_contains($refusal->sentence, 'due') ? 'ci-due' : 'ci-issued',
                    Reasons::DATE_INVALID, Reasons::CARRIED_IN_NOT_BEFORE_START => 'ci-issued',
                    Reasons::DUE_BEFORE_ISSUE => 'ci-due',
                    Reasons::AMOUNT_NOT_ABOVE_ZERO, Reasons::AMOUNT_TOO_LARGE => 'ci-amount',
                    default => null,
                };
                if ($refusal->reason === Reasons::NO_INVOICING_START_DATE) {
                    $problems->add('Invoicing has no start date yet. Set it in Settings, Invoicing, then carry in what was open the day before.', null, null, ['text' => 'Set it in Settings, Invoicing', 'href' => route('invoicing-settings.edit'), 'after' => '.']);

                    continue;
                }

                $problems->add($refusal->sentence, $field);
            }

            return $this->page($values, $problems, 422, $credit);
        }

        return redirect()->route('invoicing-settings.carry-in')->with('status', $status);
    }

    /** @param array<string, string> $values */
    private function page(array $values, Problems $problems, int $code = 200, bool $credit = false): Response
    {
        $startDate = $this->settings->startDate();

        return response()->view('invoicing.carry-in.show', [
            'values' => $values,
            'problems' => $problems,
            'credit' => $credit,
            'startDate' => $startDate,
            'on' => $this->check->on(),
            'rows' => $startDate === null ? [] : $this->check->byCustomer(),
            'matches' => $startDate !== null && $this->check->matches(),
            'invoices' => Invoice::query()->where('kind', Invoice::KIND_CARRIED_IN)->orderBy('issue_date')->orderBy('id')->get(),
            'credits' => CreditNote::query()->where('kind', CreditNote::KIND_CARRIED_IN)->orderBy('credit_date')->orderBy('id')->get(),
            'customers' => SalesChoices::customers(ctype_digit($values['customer']) ? [(int) $values['customer']] : []),
            'receivables' => LedgerAccount::query()->where('role', 'receivables')->first(),
        ], $code);
    }

    /** @return array<string, string> */
    private static function blank(): array
    {
        return ['customer' => '', 'number' => '', 'issue_date' => '', 'due_date' => '', 'amount' => '', 'key' => RequestKeys::make()];
    }
}
