<?php

namespace App\Http\Controllers\Sales;

use Anvil\Core\Clock;
use App\Http\Banking\AtTheBank;
use App\Http\Books\Problems;
use App\Http\Controllers\Controller;
use App\Http\Sales\SalesChoices;
use App\Http\Sales\Settling;
use App\Invoicing\CreditApplications;
use App\Invoicing\CustomerPayments;
use App\Invoicing\CustomerRefunds;
use App\Invoicing\DocumentVoids;
use App\Invoicing\RequestKeys;
use App\Invoicing\SettlementForms;
use App\Invoicing\Settlements;
use App\Ledger\Dates;
use App\Ledger\Lock;
use App\Ledger\Reasons;
use App\Ledger\Refusal;
use App\Ledger\Refused;
use App\Models\Contact;
use App\Models\CreditNote;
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
 * A customer's credit: applying it to open invoices, refunding it, and a
 * refund's page (mockups/books-0.7: apply-credit, apply-credit-none,
 * apply-credit-refused; refund, refund-over; a refund's page and its void are
 * not drawn, NOTES.md section 5, and follow the payment's).
 *
 * Apply credit posts nothing, so it records when sent. A refund pays money
 * out, so, checked first without writing, it asks once on a page of its own
 * before it is recorded. Both carry a request key: sent twice, they record
 * once. Every rule and figure is the services'.
 */
class CreditController extends Controller
{
    public function __construct(
        private readonly Settlements $settlements,
        private readonly SettlementForms $forms,
        private readonly CustomerPayments $payments,
        private readonly CreditApplications $applications,
        private readonly CustomerRefunds $refunds,
        private readonly Lock $lock,
    ) {}

    public function applyForm(Request $request): Response
    {
        $contact = self::contactOf((string) $request->query('customer', ''));
        $invoiceId = ctype_digit((string) $request->query('invoice', '')) ? (int) $request->query('invoice') : null;
        $form = ['customer' => $contact === null ? '' : (string) $contact->id, 'date' => Clock::date(), 'rows' => [], 'key' => RequestKeys::make()];

        if ($contact !== null) {
            $invoice = $invoiceId === null ? null : Invoice::query()->where('contact_id', $contact->id)->find($invoiceId);
            $form['date'] = $invoice === null ? Clock::date() : Settling::startDate(Clock::date(), Dates::plain((string) $invoice->issue_date));
            $form['rows'] = $this->fill($contact, $form['date'], $invoice?->id);
        }

        return $this->applyPage($form, new Problems);
    }

    public function apply(Request $request): Response|RedirectResponse
    {
        $form = [
            'customer' => self::text($request, 'customer'),
            'date' => self::text($request, 'date'),
            'rows' => self::rows($request),
            'key' => self::key($request),
        ];
        $contact = self::contactOf($form['customer']);
        $problems = new Problems;

        if ($request->input('action') !== 'apply') {
            if ($contact !== null && Dates::isDate($form['date']) && ($form['customer'] !== self::text($request, 'shown_customer') || $form['date'] !== self::text($request, 'shown_date'))) {
                $form['rows'] = $this->fill($contact, $form['date'], null);
            }

            return $this->applyPage($form, $problems);
        }

        $rows = [];

        foreach ($form['rows'] as $invoiceId => $typed) {
            $minor = Settling::amount($typed, $problems, "ac-{$invoiceId}", 'the credit applied to '.Invoice::query()->whereKey($invoiceId)->value('number'));

            if ($minor !== null && $minor !== 0) {
                $rows[] = ['invoice_id' => $invoiceId, 'amount_minor' => $minor];
            }
        }

        if ($problems->any()) {
            return $this->applyPage($form, $problems, 422);
        }

        try {
            $applied = $this->applications->apply($contact?->id ?? 0, ['applied_date' => $form['date'], 'applications' => $rows], $form['key']);
        } catch (Refused $refused) {
            foreach ($refused->refusals() as $refusal) {
                $field = match (true) {
                    $refusal->line !== null && isset($rows[$refusal->line - 1]) => 'ac-'.$rows[$refusal->line - 1]['invoice_id'],
                    in_array($refusal->reason, [Reasons::CUSTOMER_REQUIRED, Reasons::NOT_A_CUSTOMER], true) => 'ac-customer',
                    in_array($refusal->reason, [Reasons::DATE_INVALID, Reasons::DATE_IN_CLOSED_BOOKS, Reasons::BEFORE_BOOKS_START, Reasons::BEFORE_INVOICING_START, Reasons::NO_INVOICING_START_DATE, Reasons::APPLICATION_BEFORE_DOCUMENT_DATE], true) => 'ac-date',
                    default => null,
                };
                $problems->add($refusal->sentence, $field, null, null, $refusal->line);
            }

            return $this->applyPage($form, $problems, 422);
        }

        $done = $this->applications->applicationsOf($applied);
        $total = array_sum(array_map(static fn (InvoiceApplication $row): int => $row->amount_minor, $done));
        $numbers = Invoice::query()->whereIn('id', array_map(static fn (InvoiceApplication $row): int => $row->invoice_id, $done) ?: [0])->orderBy('number')->pluck('number')->all();

        // To the customer's page: credit may pay several invoices, and that page lists them all with what the customer still holds.
        return redirect()->to($contact === null ? route('sales') : route('sales.customer', $contact))->with('news', [
            'done' => 'Credit of '.Settling::words($total).' was applied to '.implode(', ', $numbers), 'entry' => null, 'entry_id' => null, 'again' => ! $applied->wasRecentlyCreated,
        ]);
    }

    public function refundForm(Request $request): Response
    {
        $contact = self::contactOf((string) $request->query('customer', ''));
        $date = Clock::date();
        $credit = $contact === null ? 0 : $this->settlements->lowestCreditFrom($contact->id, $date);

        return $this->refundPage([
            'customer' => $contact === null ? '' : (string) $contact->id, 'date' => $date, 'amount' => $credit > 0 ? Settling::typed($credit) : '',
            'method' => 'check', 'reference' => '', 'account' => (string) (Settling::bankAccounts()[0][0] ?? ''), 'memo' => '', 'key' => RequestKeys::make(),
        ], new Problems);
    }

    public function pay(Request $request): Response|RedirectResponse
    {
        $form = [];

        foreach (['customer', 'date', 'amount', 'method', 'reference', 'account', 'memo'] as $name) {
            $form[$name] = self::text($request, $name);
        }

        $form['key'] = self::key($request);
        $step = self::text($request, 'step');
        $problems = new Problems;
        $contact = self::contactOf($form['customer']);
        $amount = Settling::amount($form['amount'], $problems, 'r-amount', 'the amount');

        if ($step === 'edit' || $step === 'update') {
            return $this->refundPage($form, new Problems);
        }

        if ($problems->any()) {
            return $this->refundPage($form, $problems, 422);
        }

        $fields = [
            'refund_date' => $form['date'], 'amount_minor' => $amount ?? 0, 'account_id' => ctype_digit($form['account']) ? (int) $form['account'] : null,
            'method' => $form['method'], 'reference' => $form['reference'], 'memo' => $form['memo'],
        ];

        if ($step === 'confirm') {
            try {
                $refund = $this->refunds->pay($contact?->id ?? 0, $fields, $form['key']);
            } catch (Refused $refused) {
                self::refundRefused($refused->refusals(), $problems);

                return $this->refundPage($form, $problems, 422);
            }

            $entry = LedgerEntry::query()->find($refund->entry_id, ['id', 'number']);

            return redirect()->route('sales.refund', $refund)->with('news', [
                'done' => "Refund {$refund->id} was recorded", 'entry' => $entry?->number, 'entry_id' => $entry?->id, 'again' => ! $refund->wasRecentlyCreated,
            ]);
        }

        // Checked without writing: what CustomerRefunds would refuse.
        $refusals = [...$this->forms->customer($contact)];

        if (! Dates::isDate($form['date'])) {
            $refusals[] = Refusal::of(Reasons::DATE_INVALID);
        } else {
            array_push($refusals, ...$this->forms->dates($form['date'], 'a refund'));
        }

        array_push($refusals, ...$this->forms->money($amount ?? 0, $fields['account_id'], $form['method'], SettlementForms::text($form['reference']), SettlementForms::text($form['memo'])));

        if ($contact !== null && $amount !== null && $amount > 0 && Dates::isDate($form['date'])) {
            [$over] = $this->refunds->overCredit($contact, $form['date'], $amount);

            if ($over !== null) {
                $refusals[] = $over;
            }
        }

        if ($refusals !== []) {
            self::refundRefused($refusals, $problems);

            return $this->refundPage($form, $problems, 422);
        }

        /** @var Contact $contact */
        /** @var int $amount */
        $words = Dates::words($form['date']);
        $account = LedgerAccount::query()->findOrFail((int) $form['account']);
        $receivables = (int) LedgerAccount::query()->where('role', 'receivables')->value('id');

        return response()->view('invoicing.settle.confirm', [
            'title' => 'Refund '.Settling::words($amount).' to '.$contact->name.'?',
            'eyebrow' => $contact->name,
            'facts' => [['Date', $words, $form['date']], ['Amount', Settling::words($amount), null], ['Method', Settling::method($form['method'], $form['reference']), null], ['Paid from', "{$account->code} {$account->name}", null]],
            'points' => [
                "It posts an entry dated {$words}: receivables up by ".Settling::words($amount)." for {$contact->name} (their credit used), {$account->code} {$account->name} down by the same.",
                'It is drawn from their oldest credit first; Anvil Books records which payment or credit note it came from.',
                'It records the refund only: the money itself is paid by you, outside Anvil Books.',
                'It is recorded at once and stays in the books. A refund recorded by mistake is voided.',
            ],
            'posts' => [Settling::line($receivables, $contact->id, $amount), Settling::line($account->id, null, -$amount)],
            'postsTitle' => 'The refund\'s entry',
            'postsNote' => 'Receivables up for the customer (their credit used up), the bank account down.',
            'action' => route('sales.refunds.store'),
            'hidden' => [...array_diff_key($form, ['key' => true]), 'key' => $form['key']],
            'button' => 'Record the refund',
            'back' => 'Back to the form',
        ]);
    }

    public function refund(CustomerRefund $refund): Response
    {
        $on = max(Clock::date(), Dates::plain((string) $refund->refund_date));
        $void = $this->settlements->voidOf(DocumentVoids::CUSTOMER_REFUND, $refund->id);
        $entries = LedgerEntry::query()->whereIn('id', array_filter([$refund->entry_id, $void?->reversal_entry_id]))->orderBy('id')->get(['id', 'number'])->keyBy('id');
        $drawn = [];

        foreach (RefundDraw::query()->where('refund_id', $refund->id)->orderBy('id')->get() as $draw) {
            if ($draw->from_type === InvoiceApplication::FROM_PAYMENT) {
                $payment = CustomerPayment::query()->find($draw->from_id);
                $name = "Payment {$draw->from_id}".($payment === null ? '' : ' ('.Settling::method($payment->method, $payment->reference).')');
                $url = route('sales.payment', $draw->from_id);
            } else {
                $note = CreditNote::query()->find($draw->from_id);
                $name = ($note?->kind === CreditNote::KIND_CARRIED_IN ? 'Carried-in credit ' : 'Credit note ').(string) $note?->number;
                $url = route('sales.credit-note', $draw->from_id);
            }

            $drawn[] = ['name' => $name, 'url' => $url, 'amount_minor' => $draw->amount_minor];
        }

        return response()->view('invoicing.refunds.show', [
            'refund' => $refund,
            'contact' => Contact::query()->find($refund->contact_id),
            'account' => LedgerAccount::query()->find($refund->account_id),
            'entry' => $entries->get($refund->entry_id),
            'void' => $void,
            'reversal' => $void === null ? null : $entries->get($void->reversal_entry_id),
            'drawn' => $drawn,
            'voidRefusals' => $void === null ? app(DocumentVoids::class)->refusals(DocumentVoids::CUSTOMER_REFUND, $refund->id, $on) : [],
            'atTheBank' => app(AtTheBank::class)->of($refund->entry_id, $void === null),
            'on' => $on,
            'news' => session('news'),
        ]);
    }

    /**
     * Credit filled into the open invoices, the oldest due first (or into one
     * invoice, when the form was opened from it), as far as the credit goes.
     *
     * @return array<int, string> invoice id => amount as typed
     */
    private function fill(Contact $contact, string $date, ?int $only): array
    {
        $credit = $this->settlements->lowestCreditFrom($contact->id, $date);
        $rows = [];

        foreach ($this->payments->openInvoices($contact->id, $date) as ['invoice' => $invoice, 'open' => $open]) {
            $amount = $only !== null && $invoice->id !== $only ? 0 : min($credit, $open);
            $rows[$invoice->id] = $amount > 0 ? Settling::typed($amount) : '';
            $credit -= max(0, $amount);
        }

        return $rows;
    }

    /**
     * The refund's refusals on the form's fields. One recorded from a bank line says them the same (App\Http\Banking\RefundRecord).
     *
     * @param  list<Refusal>  $refusals
     */
    public static function refundRefused(array $refusals, Problems $problems): void
    {
        $fields = [
            Reasons::CUSTOMER_REQUIRED => 'r-customer', Reasons::NOT_A_CUSTOMER => 'r-customer',
            Reasons::DATE_INVALID => 'r-date', Reasons::DATE_IN_CLOSED_BOOKS => 'r-date', Reasons::BEFORE_BOOKS_START => 'r-date', Reasons::BEFORE_INVOICING_START => 'r-date', Reasons::NO_INVOICING_START_DATE => 'r-date',
            Reasons::AMOUNT_NOT_ABOVE_ZERO => 'r-amount', Reasons::AMOUNT_TOO_LARGE => 'r-amount', Reasons::REFUND_OVER_CREDIT => 'r-amount',
            Reasons::ACCOUNT_NOT_BANK => 'r-account', Reasons::METHOD_INVALID => 'r-method',
        ];

        foreach ($refusals as $refusal) {
            $field = $fields[$refusal->reason] ?? null;

            if ($refusal->reason === Reasons::TOO_LONG) {
                $field = str_starts_with($refusal->sentence, 'The reference') ? 'r-ref' : 'r-memo';
            }

            $problems->add($refusal->sentence, $field);
        }
    }

    /** @param array{customer: string, date: string, rows: array<int, string>, key: string} $form */
    private function applyPage(array $form, Problems $problems, int $code = 200): Response
    {
        $contact = self::contactOf($form['customer']);
        $date = Dates::isDate($form['date']) ? $form['date'] : Clock::date();

        return response()->view('invoicing.credit.apply', [
            'form' => $form,
            'problems' => $problems,
            'contact' => $contact,
            'date' => $date,
            'credit' => $contact === null ? 0 : $this->settlements->creditOn($contact->id, $date),
            'credits' => $contact === null ? [] : Settling::credits($this->settlements, $contact->id, $date),
            'open' => $contact === null ? [] : $this->payments->openInvoices($contact->id, $date),
            'customers' => SalesChoices::customers($contact === null ? [] : [$contact->id]),
            'closedThrough' => $this->lock->closedThrough(),
        ], $code);
    }

    /** @param array<string, string> $form */
    private function refundPage(array $form, Problems $problems, int $code = 200): Response
    {
        $contact = self::contactOf($form['customer']);
        $date = Dates::isDate($form['date']) ? $form['date'] : Clock::date();

        return response()->view('invoicing.credit.refund', [
            'form' => $form,
            'problems' => $problems,
            'contact' => $contact,
            'date' => $date,
            'credit' => $contact === null ? 0 : $this->settlements->creditOn($contact->id, $date),
            'credits' => $contact === null ? [] : Settling::credits($this->settlements, $contact->id, $date),
            'customers' => SalesChoices::customers($contact === null ? [] : [$contact->id]),
            'accounts' => Settling::bankAccounts(ctype_digit($form['account']) ? (int) $form['account'] : null),
            'closedThrough' => $this->lock->closedThrough(),
        ], $code);
    }

    private static function contactOf(string $id): ?Contact
    {
        return ctype_digit($id) ? Contact::query()->find((int) $id) : null;
    }

    private static function text(Request $request, string $name): string
    {
        return is_string($request->input($name)) ? trim((string) $request->input($name)) : '';
    }

    private static function key(Request $request): string
    {
        $key = self::text($request, 'key');

        return preg_match('/\A[0-9a-f]{32}\z/', $key) === 1 ? $key : RequestKeys::make();
    }

    /** @return array<int, string> */
    private static function rows(Request $request): array
    {
        $rows = [];
        $given = $request->input('apply');

        foreach (is_array($given) ? $given : [] as $invoiceId => $typed) {
            if (ctype_digit((string) $invoiceId)) {
                $rows[(int) $invoiceId] = is_string($typed) ? trim($typed) : '';
            }
        }

        return $rows;
    }
}
