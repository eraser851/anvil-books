<?php

namespace App\Http\Controllers\Banking;

use App\Banking\BankMatchReading;
use App\Banking\BankStartReading;
use App\Banking\PaymentsInDeposits;
use App\Banking\ReturnedPayments;
use App\Bills\PayablesSettings;
use App\Http\Banking\AtTheBank;
use App\Http\Banking\BankNews;
use App\Http\Banking\BankPages;
use App\Http\Banking\ReturnedBillPayment;
use App\Http\Books\Figures;
use App\Http\Books\Problems;
use App\Http\Controllers\Controller;
use App\Http\Sales\Settling;
use App\Invoicing\DocumentVoids;
use App\Invoicing\Settlements;
use App\Ledger\Dates;
use App\Ledger\LineInput;
use App\Ledger\Reasons;
use App\Ledger\Refused;
use App\Models\BankLine;
use App\Models\BillPayment;
use App\Models\Contact;
use App\Models\CustomerPayment;
use App\Models\Deposit;
use App\Models\DocumentVoid;
use App\Models\Invoice;
use App\Models\InvoiceApplication;
use App\Models\LedgerAccount;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * "The bank returned this payment" (mockups/books-0.9: returned-pick,
 * returned-question, returned-done): which payment a line of money out took
 * back, one question, and the payment's page once it is recorded. Everything
 * it does is App\Banking\ReturnedPayments'; its request key is the line's and
 * its attempt's, so a form sent twice returns once.
 *
 * A payment of bills comes back on a line of money in, once bills have a start
 * date: the same pages, whose words are App\Http\Banking\ReturnedBillPayment's.
 */
class ReturnsController extends Controller
{
    /** The most payments listed, the latest first. */
    private const SHOWN = 100;

    public function __construct(
        private readonly ReturnedPayments $returns,
        private readonly BankMatchReading $reading,
        private readonly BankStartReading $starts,
        private readonly Settlements $settlements,
        private readonly PayablesSettings $payables,
    ) {}

    public function pick(BankLine $line): Response|RedirectResponse
    {
        if ($this->starts->standing($line->account_id) === null) {
            return redirect()->route('bank');
        }

        $match = $this->reading->standing(BankMatchReading::BANK_LINE, [$line->id])[$line->id] ?? null;

        return match (true) {
            $match !== null => redirect()->route('bank.matches.show', $match)->with('bank_news', 'This line of the bank\'s is matched already.'),
            $line->amount_minor >= 0 && ! $this->ofBills($line) => redirect()->route('bank.account', $line->account_id)->with('bank_news', 'That line is money in. A payment is returned by a line of money out.'),
            default => $this->page($line, null, new Problems),
        };
    }

    public function store(Request $request, BankLine $line): Response|RedirectResponse
    {
        $id = $request->input('payment');
        $payment = is_string($id) && preg_match('/\A\d{1,18}\z/', $id) === 1 ? ($this->ofBills($line) ? BillPayment::query() : CustomerPayment::query())->find((int) $id) : null;
        $sent = $request->input('attempt');
        $attempt = is_string($sent) && preg_match('/\A\d{1,9}\z/', $sent) === 1 ? (int) $sent : -1;

        if ($request->input('step') === 'edit') {
            return $this->page($line, $payment, new Problems);
        }

        if ($payment === null) {
            return $this->page($line, null, (new Problems)->add('Choose which payment the bank took back.', 'rp-0'), 422);
        }

        try {
            $asked = $request->input('step') === 'confirm' ? null : $this->returns->preview($line, $payment, $attempt);

            if ($asked !== null) {
                return $asked['refusals'] === [] ? $this->question($line, $payment, $attempt, $asked['void'], $asked['return']) : throw new Refused($asked['refusals']);
            }

            return $this->recorded($line, $payment, $attempt);
        } catch (Refused $refused) {
            $problems = new Problems;

            foreach ($refused->refusals() as $refusal) {
                $problems->add($refusal->reason === Reasons::LINE_CHANGED
                    ? 'This line has changed since you opened the form: a match of it was taken off after that. Nothing was recorded. Choose the payment again.'
                    : $refusal->sentence);
            }

            return $this->page($line, $payment, $problems, 422);
        }
    }

    /** Whether what the line may have brought back is a payment of bills: money in, once bills have a start date. */
    private function ofBills(BankLine $line): bool
    {
        return $line->amount_minor > 0 && $this->payables->startDate() !== null;
    }

    /**
     * @param  list<LineInput>  $void  the lines the void would post
     * @param  list<LineInput>  $return  the return's, none when there is none
     */
    private function question(BankLine $line, CustomerPayment|BillPayment $payment, int $attempt, array $void, array $return): Response
    {
        $account = LedgerAccount::query()->findOrFail($line->account_id);

        if ($payment instanceof BillPayment) {
            return response()->view('invoicing.settle.confirm', ReturnedBillPayment::question($line, $account, $payment, $attempt, $void));
        }

        [$name, $date, $amount] = ["Payment {$payment->id}", Figures::words(Dates::plain($line->line_date)), Settling::words($payment->amount_minor)];
        $received = Dates::plain((string) $payment->payment_date);
        $customer = (string) Contact::query()->whereKey($payment->contact_id)->value('name');
        $paid = $this->paid($payment);
        $through = $this->through($payment);

        return response()->view('invoicing.settle.confirm', [
            'title' => "Record that the bank returned {$name}?",
            'eyebrow' => 'Bank, '.BankPages::account($account),
            'facts' => [
                ['The bank\'s line', "{$date}, ".BankPages::words($line).', '.Settling::plain($line->amount_minor), null],
                ['Payment', "{$name}, {$customer}, ".Settling::method((string) $payment->method, $payment->reference), null],
                ['Received', Figures::words($received), $received],
                ['Amount', $amount, null],
            ],
            'points' => array_values(array_filter([
                "{$name} is voided, dated {$date}.".($paid === [] ? " It paid no invoice: {$customer}'s credit falls by {$amount}." : ' What it paid is owed again: '.implode(', ', $paid).'.'),
                BankPages::account($account)." goes down by {$amount} on {$date}, and that is matched to the bank's line in the same step.",
                $through === null ? null : 'The statement reconciled through '.Figures::words($through).' stays finished and stays true: the payment did reach the bank.',
                'A fee the bank took for it is another line, and an expense.',
                'It is recorded once and is final.',
            ])),
            'posts' => array_map(static fn (LineInput $post): array => Settling::line((int) $post->account, $post->contactId, $post->amountMinor), [...$void, ...$return]),
            'postsTitle' => $return === [] ? 'One entry: the void' : 'Two entries: the void, then the return',
            'postsNote' => $return === []
                ? 'The payment went straight into '.BankPages::account($account).', so its void takes it out again.'
                : 'The payment went in through undeposited funds, so its void comes back there, and the return takes the same amount from the bank. Undeposited funds ends where it was.',
            'action' => route('bank.returned.store', $line),
            'hidden' => ['payment' => (string) $payment->id, 'attempt' => (string) $attempt],
            'button' => 'Record the return',
            'back' => 'Choose another payment',
        ]);
    }

    private function recorded(BankLine $line, CustomerPayment|BillPayment $payment, int $attempt): RedirectResponse
    {
        $match = $this->returns->record($line, $payment, $attempt);
        // The first form's payment, should this one have named another.
        $void = $match->document_type === 'void' ? DocumentVoid::query()->findOrFail($match->document_id) : null;
        $date = Figures::words(Dates::plain($line->line_date));
        $on = ['text' => 'Go on matching', 'href' => route('bank.account', $line->account_id)];
        $again = BankNews::of('info', 'This form was sent already.', ['The return was recorded once.']);

        if ($payment instanceof BillPayment) {
            $of = BillPayment::query()->findOrFail($void?->document_id);

            return redirect()->route('expenses.bills.payments.show', $of)->with(BankNews::KEY, $match->wasRecentlyCreated ? BankNews::of('success', 'The return is recorded and matched.', ReturnedBillPayment::done($of, $date), [], $on) : $again);
        }

        $of = CustomerPayment::query()->findOrFail($void->document_id ?? Deposit::query()->findOrFail($match->document_id)->returned_payment_id);
        $paid = array_values(Invoice::query()->whereIn('id', self::invoicesOf($of))->orderBy('id')->pluck('number')->all());

        return redirect()->route('sales.payment', $of)->with(BankNews::KEY, $match->wasRecentlyCreated
            ? BankNews::of('success', 'The return is recorded and matched.', array_values(array_filter([
                "Payment {$of->id} is void from {$date}.",
                $paid === [] ? null : implode(' and ', $paid).(count($paid) === 1 ? ' is' : ' are').' owed again.',
                'If the bank took a fee for it, that is another line, still to match.',
            ])), [], $on)
            : $again);
    }

    private function page(BankLine $line, CustomerPayment|BillPayment|null $chosen, Problems $problems, int $code = 200): Response
    {
        $ofBills = $this->ofBills($line);

        if ($ofBills) {
            $standing = ReturnedBillPayment::standing($line, self::SHOWN + 1);
            $rows = $standing->map(static fn (BillPayment $payment): array => ['id' => $payment->id, 'name' => "{$payment->label()}, {$payment->contact->name}", 'words' => ReturnedBillPayment::about($payment, $line)]);
        } else {
            $standing = CustomerPayment::query()->where('amount_minor', -$line->amount_minor)
                ->whereNotIn('id', DocumentVoid::query()->where('document_type', DocumentVoids::CUSTOMER_PAYMENT)->select('document_id'))
                ->orderByDesc('payment_date')->orderByDesc('id')->limit(self::SHOWN + 1)->get();
            $names = Contact::query()->whereIn('id', $standing->pluck('contact_id'))->pluck('name', 'id');
            $rows = $standing->map(fn (CustomerPayment $payment): array => ['id' => $payment->id, 'name' => "Payment {$payment->id}, {$names[$payment->contact_id]}", 'words' => $this->about($payment, $line)]);
        }

        return response()->view('bank.returned.pick', [
            'line' => $line, 'account' => LedgerAccount::query()->findOrFail($line->account_id), 'problems' => $problems, 'chosen' => $chosen?->id,
            'attempt' => $this->reading->attempts([$line->id])[$line->id] ?? 0,
            'ofBills' => $ofBills,
            'more' => $standing->count() > self::SHOWN,
            'payments' => $rows->take(self::SHOWN)->all(),
        ], $code);
    }

    /** "Check 8841, received August 4, 2027, paid INV-1056. Paid in with Deposit 1, on the statement reconciled through August 31, 2027." */
    private function about(CustomerPayment $payment, BankLine $line): string
    {
        $paid = Invoice::query()->whereIn('id', self::invoicesOf($payment))->orderBy('id')->pluck('number')->all();
        [$deposit] = PaymentsInDeposits::holding($payment->id, false);
        $through = $this->through($payment);
        $on = $through === null ? '' : 'on the statement reconciled through '.Figures::words($through);

        return implode(' ', array_filter([
            ucfirst(Settling::method((string) $payment->method, $payment->reference)).', received '.Figures::words(Dates::plain((string) $payment->payment_date)).($paid === [] ? ', kept as credit' : ', paid '.implode(', ', $paid)).'.',
            $deposit !== null ? "Paid in with Deposit {$deposit}".($on === '' ? '' : ", {$on}").'.' : ($on === '' ? null : ucfirst($on).'.'),
            BankPages::namesTheNumber($line, $payment->reference) ? 'The bank\'s words name the same number.' : null,
        ]));
    }

    /** The end of the finished statement the payment, or the deposit it was in, is on; or null. */
    private function through(CustomerPayment $payment): ?string
    {
        [$deposit] = PaymentsInDeposits::holding($payment->id, false);
        $facts = app(AtTheBank::class)->of($deposit === null ? $payment->entry_id : Deposit::query()->findOrFail($deposit)->entry_id);

        return $facts[0]['through'] ?? null;
    }

    /** @return list<string> "INV-1056 by $350.00": what the payment pays now */
    private function paid(CustomerPayment $payment): array
    {
        $by = [];

        foreach ($this->settlements->applicationsFrom(InvoiceApplication::FROM_PAYMENT, $payment->id) as $application) {
            $by[$application->invoice_id] = ($by[$application->invoice_id] ?? 0) + $application->amount_minor;
        }

        $by = array_filter($by);
        $numbers = Invoice::query()->whereIn('id', array_keys($by))->orderBy('id')->pluck('number', 'id');

        return array_values($numbers->map(static fn (string $number, int $id): string => "{$number} by ".Settling::words($by[$id]))->all());
    }

    /** @return Builder<InvoiceApplication> */
    private static function invoicesOf(CustomerPayment $payment): Builder
    {
        return InvoiceApplication::query()->where('from_type', InvoiceApplication::FROM_PAYMENT)->where('from_id', $payment->id)->select('invoice_id');
    }
}
