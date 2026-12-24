<?php

namespace App\Http\Controllers\Sales;

use Anvil\Core\Clock;
use Anvil\Core\Money;
use App\Banking\UndepositedFunds;
use App\Http\Banking\AtTheBank;
use App\Http\Books\Choices;
use App\Http\Books\Problems;
use App\Http\Controllers\Controller;
use App\Http\Sales\SalesChoices;
use App\Http\Sales\Settling;
use App\Invoicing\CustomerPayments;
use App\Invoicing\DocumentVoids;
use App\Invoicing\InvoicePdfs;
use App\Invoicing\PaymentReceipts;
use App\Invoicing\RequestKeys;
use App\Invoicing\SettlementForms;
use App\Invoicing\Settlements;
use App\Ledger\Dates;
use App\Ledger\Lock;
use App\Ledger\Reasons;
use App\Ledger\Refusal;
use App\Ledger\Refused;
use App\Models\Contact;
use App\Models\CustomerPayment;
use App\Models\CustomerRefund;
use App\Models\Invoice;
use App\Models\InvoiceApplication;
use App\Models\LedgerAccount;
use App\Models\LedgerEntry;
use App\Models\RefundDraw;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Recording a payment, and a payment's page with its receipt
 * (mockups/books-0.7: payment-form and its states payment-leftover,
 * payment-credit, payment-over-balance, payment-closed, payment-no-open;
 * payment, payment-repeat, payment-voided).
 *
 * The form lists the customer's open invoices, the oldest due first, and
 * fills the amount into them oldest first (CustomerPayments::proposeFill());
 * every amount can be typed over. What is left over is kept as the customer's
 * credit only when "Keep $X as credit" is ticked for that very amount: the
 * tick carries the amount it was drawn with, and is sent to the service as
 * exactly true only when the amounts still leave that much over. Without
 * JavaScript it all works the same: Enter, or Update totals, draws the form
 * again with the sums (and a new fill when the customer, the date or the
 * amount changed). The form carries a request key, so sent twice it records
 * one payment.
 */
class PaymentsController extends Controller
{
    public function __construct(
        private readonly CustomerPayments $payments,
        private readonly Settlements $settlements,
        private readonly Lock $lock,
    ) {}

    public function create(Request $request): Response
    {
        $today = Clock::date();
        $invoice = ctype_digit((string) $request->query('invoice', '')) ? Invoice::query()->find((int) $request->query('invoice')) : null;
        $customer = $invoice !== null ? (string) $invoice->contact_id : (ctype_digit((string) $request->query('customer', '')) ? (string) $request->query('customer') : '');
        $form = [
            'customer' => $customer, 'date' => $today, 'amount' => '', 'method' => 'check', 'reference' => '',
            'account' => (string) (Settling::bankAccounts()[0][0] ?? ''), 'memo' => '', 'rows' => [], 'keep' => false, 'key' => RequestKeys::make(),
        ];

        if ($invoice !== null) {
            $open = $this->settlements->lowestOpenBalanceFrom($invoice, max($today, Dates::plain((string) $invoice->issue_date)));

            if ($open > 0) {
                $form['amount'] = Settling::typed($open);
                $form['rows'] = [$invoice->id => Settling::typed($open)];
            }
        }

        return $this->page($form, new Problems);
    }

    public function store(Request $request): Response|RedirectResponse
    {
        $form = self::typed($request);
        $problems = new Problems;
        $amount = Settling::amount($form['amount'], $problems, 'p-amount', 'the amount');

        if ($request->input('action') !== 'record') {
            // Enter, or Update totals: the form again with its sums; filled anew when what it was filled from changed.
            $changed = $form['customer'] !== self::text($request, 'shown_customer') || $form['date'] !== self::text($request, 'shown_date') || $form['amount'] !== self::text($request, 'shown_amount');

            if ($changed && ctype_digit($form['customer']) && Dates::isDate($form['date'])) {
                $fill = $this->payments->proposeFill((int) $form['customer'], $form['date'], max(0, (int) $amount));
                $form['rows'] = [];

                foreach ($fill['rows'] as $row) {
                    $form['rows'][$row['invoice_id']] = $row['amount_minor'] === 0 ? '' : Settling::typed($row['amount_minor']);
                }

                $form['keep'] = false;
            }

            return $this->page($form, new Problems);
        }

        $rows = [];

        foreach ($form['rows'] as $invoiceId => $typed) {
            $minor = Settling::amount($typed, $problems, "a-{$invoiceId}", 'the amount applied to '.self::number($invoiceId));

            if ($minor !== null && $minor !== 0) {
                $rows[] = ['invoice_id' => $invoiceId, 'amount_minor' => $minor];
            }
        }

        if ($problems->any()) {
            return $this->page($form, $problems, 422);
        }

        $applied = array_sum(array_column($rows, 'amount_minor'));
        // The tick keeps the very amount it was shown with: when the amounts have changed since, it is not kept, and is shown again unticked.
        $keep = $form['keep'] && $amount !== null && self::text($request, 'shown_left') === (string) ($amount - $applied);
        $form['keep'] = $keep;

        try {
            $payment = $this->payments->record([
                'contact_id' => ctype_digit($form['customer']) ? (int) $form['customer'] : null,
                'payment_date' => $form['date'],
                'amount_minor' => $amount ?? 0,
                'method' => $form['method'],
                'reference' => $form['reference'],
                'account_id' => ctype_digit($form['account']) ? (int) $form['account'] : null,
                'memo' => $form['memo'],
                'applications' => $rows,
                'keep_credit' => $keep === true,
            ], $form['key']);
        } catch (Refused $refused) {
            $refusals = $refused->refusals();

            // A date that is not one is refused alone; the rest is asked of the same read-only checks, so every reason is said at once.
            if (in_array(Reasons::DATE_INVALID, $refused->reasons(), true)) {
                $contact = ctype_digit($form['customer']) ? Contact::query()->find((int) $form['customer']) : null;
                $forms = app(SettlementForms::class);
                $refusals = [...$forms->customer($contact), ...$refusals, ...$forms->money($amount ?? 0, ctype_digit($form['account']) ? (int) $form['account'] : null, $form['method'], SettlementForms::text($form['reference']), SettlementForms::text($form['memo']), mayWait: true)];
            }

            self::refused($this->payments, $refusals, $rows, $form, $problems);

            return $this->page($form, $problems, 422);
        }

        $entry = LedgerEntry::query()->find($payment->entry_id, ['id', 'number']);

        return redirect()->route('sales.payment', $payment)->with('news', [
            'done' => "Payment {$payment->id} was recorded", 'entry' => $entry?->number, 'entry_id' => $entry?->id, 'again' => ! $payment->wasRecentlyCreated,
        ]);
    }

    public function show(CustomerPayment $payment): Response
    {
        $today = Clock::date();
        $on = max($today, Dates::plain((string) $payment->payment_date));
        $void = $this->settlements->voidOf(DocumentVoids::CUSTOMER_PAYMENT, $payment->id);
        $paymentDate = Dates::plain((string) $payment->payment_date);
        $rows = [];
        $invoices = Invoice::query()->whereIn('id', InvoiceApplication::query()->where('from_type', InvoiceApplication::FROM_PAYMENT)->where('from_id', $payment->id)->select('invoice_id'))->orderBy('id')->get()->keyBy('id');

        foreach ($this->settlements->applicationsFrom(InvoiceApplication::FROM_PAYMENT, $payment->id) as $application) {
            $date = Dates::plain((string) $application->applied_date);
            $rows[] = [
                'date' => $date,
                'name' => (string) $invoices->get($application->invoice_id)?->number,
                'url' => route('sales.invoice', $application->invoice_id),
                'what' => match (true) {
                    $application->releases_application_id !== null => 'Released: '.$application->reason,
                    $date === $paymentDate => 'Applied when received',
                    default => 'Credit applied later',
                },
                'amount_minor' => $application->amount_minor,
            ];
        }

        foreach (RefundDraw::query()->where('from_type', InvoiceApplication::FROM_PAYMENT)->where('from_id', $payment->id)->orderBy('id')->get() as $draw) {
            $refund = CustomerRefund::query()->find($draw->refund_id);

            if ($refund !== null) {
                $rows[] = ['date' => Dates::plain((string) $refund->refund_date), 'name' => "Refund {$refund->id}", 'url' => route('sales.refund', $refund), 'what' => 'Refunded'.($this->settlements->voidOf(DocumentVoids::CUSTOMER_REFUND, $refund->id) !== null ? ' (the refund is void)' : ''), 'amount_minor' => $draw->amount_minor];
            }
        }

        usort($rows, static fn (array $a, array $b): int => $a['date'] <=> $b['date']);
        $source = ['type' => InvoiceApplication::FROM_PAYMENT, 'id' => $payment->id, 'date' => $paymentDate, 'amount' => $payment->amount_minor, 'void' => $void === null ? null : Dates::plain((string) $void->void_date)];
        $bank = app(AtTheBank::class);
        $entries = LedgerEntry::query()->whereIn('id', array_filter([$payment->entry_id, $void?->reversal_entry_id]))->orderBy('id')->get(['id', 'number'])->keyBy('id');

        return response()->view('invoicing.payments.show', [
            'payment' => $payment,
            'contact' => Contact::query()->find($payment->contact_id),
            'account' => LedgerAccount::query()->find($payment->account_id),
            'entry' => $entries->get($payment->entry_id),
            'void' => $void,
            'reversal' => $void === null ? null : $entries->get($void->reversal_entry_id),
            'rows' => $rows,
            'on' => $on,
            'applied' => $this->settlements->appliedFrom(InvoiceApplication::FROM_PAYMENT, $payment->id, $on),
            'refunded' => $this->settlements->drawnFrom(InvoiceApplication::FROM_PAYMENT, $payment->id, $on),
            'left' => $this->settlements->leftOn($source, $on),
            'voidRefusals' => $void === null ? app(DocumentVoids::class)->refusals(DocumentVoids::CUSTOMER_PAYMENT, $payment->id, $on) : [],
            'news' => session('news'),
            'atTheBank' => $bank->of($payment->entry_id, $void === null),
            ...$bank->ofPayment($payment, $void),
        ]);
    }

    /** The receipt, made when asked from the payment as recorded, and not stored: opened (Print) or downloaded. */
    public function receipt(Request $request, CustomerPayment $payment, PaymentReceipts $receipts, InvoicePdfs $pdfs): Response
    {
        $bytes = $pdfs->receipt($receipts->for($payment->id), Clock::now());

        return response($bytes, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => ($request->boolean('download') ? 'attachment' : 'inline').'; filename="receipt-payment-'.$payment->id.'.pdf"',
            'Cache-Control' => 'no-store',
        ]);
    }

    /**
     * The form as typed.
     *
     * @return array{customer: string, date: string, amount: string, method: string, reference: string, account: string, memo: string, rows: array<int, string>, keep: bool, key: string}
     */
    private static function typed(Request $request): array
    {
        $rows = [];
        $given = $request->input('apply');

        foreach (is_array($given) ? $given : [] as $invoiceId => $typed) {
            if (ctype_digit((string) $invoiceId)) {
                $rows[(int) $invoiceId] = is_string($typed) ? trim($typed) : '';
            }
        }

        $key = self::text($request, 'key');

        return [
            'customer' => self::text($request, 'customer'),
            'date' => self::text($request, 'date'),
            'amount' => self::text($request, 'amount'),
            'method' => self::text($request, 'method'),
            'reference' => self::text($request, 'reference'),
            'account' => self::text($request, 'account'),
            'memo' => self::text($request, 'memo'),
            'rows' => $rows,
            'keep' => $request->input('keep') === '1',
            'key' => preg_match('/\A[0-9a-f]{32}\z/', $key) === 1 ? $key : RequestKeys::make(),
        ];
    }

    private static function text(Request $request, string $name): string
    {
        return is_string($request->input($name)) ? trim((string) $request->input($name)) : '';
    }

    private static function number(int $invoiceId): string
    {
        return (string) Invoice::query()->whereKey($invoiceId)->value('number');
    }

    /**
     * The service's refusals on the form's fields: a row's on its Apply box. A payment recorded from a bank line says
     * them the same (App\Http\Banking\PaymentRecord).
     *
     * @param  list<Refusal>  $refusals
     * @param  list<array{invoice_id: int, amount_minor: int}>  $rows  as sent to the service, in order
     * @param  array{customer: string, date: string}  $form
     */
    public static function refused(CustomerPayments $payments, array $refusals, array $rows, array $form, Problems $problems): void
    {
        $fields = [
            Reasons::CUSTOMER_REQUIRED => 'p-customer', Reasons::NOT_A_CUSTOMER => 'p-customer',
            Reasons::DATE_INVALID => 'p-date', Reasons::DATE_IN_CLOSED_BOOKS => 'p-date', Reasons::BEFORE_BOOKS_START => 'p-date',
            Reasons::BEFORE_INVOICING_START => 'p-date', Reasons::NO_INVOICING_START_DATE => 'p-date',
            Reasons::AMOUNT_NOT_ABOVE_ZERO => 'p-amount', Reasons::AMOUNT_TOO_LARGE => 'p-amount', Reasons::APPLICATIONS_OVER_PAYMENT => 'p-amount',
            Reasons::ACCOUNT_NOT_BANK => 'p-account', Reasons::METHOD_INVALID => 'p-method', Reasons::LEFTOVER_NOT_KEPT_AS_CREDIT => 'p-keep',
        ];
        $open = [];

        if (ctype_digit($form['customer']) && Dates::isDate($form['date'])) {
            foreach ($payments->openInvoices((int) $form['customer'], $form['date']) as ['invoice' => $invoice, 'open' => $balance]) {
                $open[$invoice->id] = $balance;
            }
        }

        foreach ($refusals as $refusal) {
            if ($refusal->line !== null && isset($rows[$refusal->line - 1])) {
                $row = $rows[$refusal->line - 1];
                $fieldText = $refusal->reason === Reasons::APPLICATION_OVER_OPEN_BALANCE && isset($open[$row['invoice_id']])
                    ? sprintf('More than the open balance, %s, by %s.', Money::ofMinor($open[$row['invoice_id']])->format(), Money::ofMinor(max(0, $row['amount_minor'] - $open[$row['invoice_id']]))->format())
                    : null;
                // An invoice not open on the date chosen (issued after it, say) has no row on
                // the form drawn for that date: the sentence goes on the date instead.
                $listed = ! (ctype_digit($form['customer']) && Dates::isDate($form['date'])) || isset($open[$row['invoice_id']]);
                $problems->add($refusal->sentence, $listed ? "a-{$row['invoice_id']}" : 'p-date', $fieldText, null, $listed ? $refusal->line : null);

                continue;
            }

            $field = $fields[$refusal->reason] ?? null;

            if ($refusal->reason === Reasons::TOO_LONG) {
                $field = str_starts_with($refusal->sentence, 'The reference') ? 'p-ref' : 'p-memo';
            }

            $problems->add($refusal->sentence, $field);
        }
    }

    /**
     * Where a payment can go: what CustomerPayments takes, and no more. The bank accounts, and undeposited funds for
     * money to be paid in later. An account sent that is neither stays in the list, to be refused where it was chosen.
     *
     * @return list<array{label: string, options: list<array{0: int, 1: string}>}>
     */
    private static function receivedInto(string $chosen): array
    {
        $funds = app(UndepositedFunds::class)->account();
        $named = ctype_digit($chosen) && (int) $chosen !== $funds?->id ? (int) $chosen : null;

        return array_values(array_filter([
            ['label' => 'Bank accounts', 'options' => Settling::bankAccounts($named)],
            $funds === null ? null : ['label' => 'Not paid in yet', 'options' => [[$funds->id, Choices::accountLabel($funds)]]],
        ]));
    }

    /** @param array{customer: string, date: string, amount: string, method: string, reference: string, account: string, memo: string, rows: array<int, string>, keep: bool, key: string} $form */
    private function page(array $form, Problems $problems, int $code = 200): Response
    {
        $contact = ctype_digit($form['customer']) ? Contact::query()->find((int) $form['customer']) : null;
        $date = Dates::isDate($form['date']) ? $form['date'] : null;
        $open = $contact !== null && $date !== null ? $this->payments->openInvoices($contact->id, $date) : [];
        $quiet = new Problems;
        $amount = Settling::amount($form['amount'], $quiet, 'p-amount', 'the amount');
        $applied = 0;

        foreach ($open as ['invoice' => $invoice]) {
            $applied += (int) Settling::amount($form['rows'][$invoice->id] ?? '', $quiet, 'x', 'x');
        }

        return response()->view('invoicing.payments.form', [
            'form' => $form,
            'problems' => $problems,
            'contact' => $contact,
            'open' => $open,
            'amount' => $amount,
            'applied' => $applied,
            'left' => $amount === null ? null : $amount - $applied,
            'customers' => SalesChoices::customers($contact === null ? [] : [$contact->id]),
            'accounts' => self::receivedInto($form['account']),
            'closedThrough' => $this->lock->closedThrough(),
        ], $code);
    }
}
