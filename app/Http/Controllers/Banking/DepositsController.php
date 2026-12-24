<?php

namespace App\Http\Controllers\Banking;

use Anvil\Core\Clock;
use App\Banking\BankMatchReading;
use App\Banking\BankStartReading;
use App\Banking\DepositReading;
use App\Banking\Deposits;
use App\Banking\UndepositedFunds;
use App\Http\Banking\AtTheBank;
use App\Http\Banking\BankPages;
use App\Http\Banking\DepositForm;
use App\Http\Books\Problems;
use App\Http\Controllers\Controller;
use App\Http\Expenses\ExpenseChoices;
use App\Http\Sales\Settling;
use App\Invoicing\RequestKeys;
use App\Ledger\Dates;
use App\Ledger\LineInput;
use App\Ledger\Lock;
use App\Ledger\Reasons;
use App\Ledger\Refusal;
use App\Ledger\Refused;
use App\Models\Deposit;
use App\Models\DepositLine;
use App\Models\DocumentVoid;
use App\Models\LedgerAccount;
use App\Models\LedgerEntry;
use App\Models\LedgerLine;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Collection;

/**
 * Deposits (mockups/books-0.9: deposits, deposit-form, deposit-fee,
 * deposit-no-payments, deposit, deposit-void, undeposited): the list, with the
 * returns; what waits in undeposited funds; a new one, with its question; its
 * page; and its void, which is asked and answered on one page. The rules are
 * App\Banking\Deposits'. Its form carries a request key and so does its void's,
 * so either sent twice records once.
 */
class DepositsController extends Controller
{
    private const PER_PAGE = 50;

    private const VOID = [
        Reasons::DATE_INVALID => 'v-date', Reasons::DATE_IN_CLOSED_BOOKS => 'v-date', Reasons::VOID_BEFORE_DOCUMENT_DATE => 'v-date',
        Reasons::REASON_REQUIRED => 'v-reason', Reasons::TOO_LONG => 'v-reason',
    ];

    public function __construct(
        private readonly Deposits $deposits,
        private readonly UndepositedFunds $funds,
        private readonly Lock $lock,
    ) {}

    public function index(BankMatchReading $matches, BankStartReading $starts): Response
    {
        $deposits = Deposit::query()->with('account')->orderByDesc('deposit_date')->orderByDesc('id')->paginate(self::PER_PAGE);
        $ids = $deposits->pluck('id')->all();
        // Each one's own money line: the first of its entry on the account it went into, or, for a return, out of.
        $lines = LedgerLine::query()->whereIn('entry_id', $deposits->pluck('entry_id')->all())->orderByDesc('line_no')->get(['id', 'entry_id', 'account_id'])
            ->mapWithKeys(static fn (LedgerLine $line): array => ["{$line->entry_id}|{$line->account_id}" => $line->id])->all();
        $matched = $matches->standing(BankMatchReading::MONEY_LINE, array_values($lines));
        $started = $deposits->pluck('account_id')->unique()->mapWithKeys(static fn (int $id): array => [$id => $starts->standing($id)])
            ->map(static fn ($start): ?string => $start === null ? null : Dates::plain($start->start_date));
        $rows = [];

        foreach ($deposits as $deposit) {
            $rows[] = [
                'deposit' => $deposit,
                'date' => $date = Dates::plain((string) $deposit->deposit_date),
                'matched' => isset($matched[$lines["{$deposit->entry_id}|{$deposit->account_id}"] ?? 0]),
                'counts' => $started[$deposit->account_id] !== null && $date > $started[$deposit->account_id],
            ];
        }

        return response()->view('bank.deposits.index', [
            'deposits' => $deposits,
            'rows' => $rows,
            'holds' => self::holds($deposits->getCollection()),
            'void' => DocumentVoid::query()->where('document_type', Deposit::DOCUMENT_TYPE)->whereIn('document_id', $ids)->pluck('document_id')->flip()->all(),
            'funds' => $this->funds->account(),
            'waiting' => count($this->funds->waiting()),
            'balance' => $this->funds->on(Clock::date())['balance'],
        ]);
    }

    /** What waits to be paid in, the oldest first, and anything else posted to the account. */
    public function undeposited(): Response
    {
        $today = Clock::date();
        $on = $this->funds->on($today);

        return response()->view('bank.deposits.undeposited', [
            'account' => $this->funds->account(), 'today' => $today, 'waiting' => $this->funds->waiting(),
            'balance' => $on['balance'], 'inToday' => $on['waiting'], 'other' => $on['other'],
        ]);
    }

    public function create(): Response
    {
        return $this->page(DepositForm::blank(Clock::date(), (string) (Settling::bankAccounts()[0][0] ?? ''), array_slice($this->funds->waiting(), 0, Deposits::PAYMENTS_LIMIT)), new Problems);
    }

    /** The form again with its sums, its question, or the deposit recorded once the question is answered. */
    public function store(Request $request): Response|RedirectResponse
    {
        $form = DepositForm::fromRequest($request);
        $problems = new Problems;

        if ($request->input('step') === 'edit') {
            return $this->page($form, $problems);
        }

        if ($request->input('step') !== 'confirm' && $request->input('action') !== 'record') {
            return $this->page($form->pressed($request, $problems), $problems, $problems->any() ? 422 : 200);
        }

        $fields = $form->fields($problems);

        if ($problems->any()) {
            return $this->page($form, $problems, 422);
        }

        try {
            if ($request->input('step') === 'confirm') {
                $deposit = $this->deposits->record($fields, $form->typed->key);

                return $this->recorded($deposit, "{$deposit->label()} was recorded", $deposit->entry_id, ! $deposit->wasRecentlyCreated);
            }

            $asked = $this->deposits->preview($fields);

            return $asked['refusals'] === [] ? $this->question($form, $asked['lines']) : throw new Refused($asked['refusals']);
        } catch (Refused $refused) {
            $form->refused($refused->refusals(), $problems, $this->lock->closedThrough());

            return $this->page($form, $problems, 422);
        }
    }

    public function show(Deposit $deposit, DepositReading $reading, AtTheBank $bank): Response
    {
        $read = $reading->read($deposit);
        $void = $read['void'];

        return response()->view('bank.deposits.show', [
            ...$read,
            'account' => LedgerAccount::query()->findOrFail($deposit->account_id),
            'entry' => LedgerEntry::query()->findOrFail($deposit->entry_id),
            'reversal' => $void === null ? null : LedgerEntry::query()->findOrFail($void->reversal_entry_id),
            'payment' => $deposit->returnedPayment,
            'names' => BankPages::names([$deposit->recorded_by, $void?->voided_by]),
            'atTheBank' => $bank->of($deposit->entry_id, $void === null),
            'refusals' => $void === null ? $this->standing($deposit) : [],
        ]);
    }

    public function voidForm(Deposit $deposit): Response|RedirectResponse
    {
        return self::isVoid($deposit)
            ? redirect()->route('bank.deposits.show', $deposit)
            : $this->voidPage($deposit, Settling::startDate(Clock::date(), Dates::plain((string) $deposit->deposit_date)), '', RequestKeys::make(), new Problems);
    }

    public function void(Request $request, Deposit $deposit): Response|RedirectResponse
    {
        $text = static fn (string $name): string => is_string($request->input($name)) ? trim((string) $request->input($name)) : '';
        [$date, $reason, $key] = [$text('date'), $text('reason'), $text('key')];
        $key = preg_match('/\A[0-9a-f]{32}\z/', $key) === 1 ? $key : RequestKeys::make();

        try {
            if (! Dates::isDate($date)) {
                // The rest, on a date nothing is said about: the reason, and what stands in the way whatever the date.
                throw new Refused([Refusal::of(Reasons::DATE_INVALID), ...array_filter(
                    $this->deposits->voidRefusalsOn($deposit, Settling::startDate(Clock::date(), Dates::plain((string) $deposit->deposit_date)), $reason),
                    static fn (Refusal $refusal): bool => (self::VOID[$refusal->reason] ?? null) !== 'v-date',
                )]);
            }

            $void = $this->deposits->void($deposit, $date, $reason, $key);

            return $this->recorded($deposit, "{$deposit->label()} was voided", $void->reversal_entry_id, ! $void->wasRecentlyCreated);
        } catch (Refused $refused) {
            if (self::isVoid($deposit)) {
                return redirect()->route('bank.deposits.show', $deposit)->with('bank_news', $refused->refusals()[0]->sentence);
            }

            $problems = new Problems;
            Settling::refused($refused->refusals(), $problems, self::VOID, app(AtTheBank::class)->leads($refused->refusals(), $deposit->entry_id));

            return $this->voidPage($deposit, $date, $reason, $key, $problems, 422);
        }
    }

    /** @param  list<LineInput>  $posts  the lines the entry would hold */
    private function question(DepositForm $form, array $posts): Response
    {
        $account = LedgerAccount::query()->findOrFail((int) $form->typed->money);
        $total = $posts[0]->amountMinor;
        $payments = $form->payments;
        sort($payments);

        return response()->view('invoicing.settle.confirm', [
            'title' => 'Record this deposit?',
            'eyebrow' => 'Deposits',
            'facts' => array_values(array_filter([
                ['Date', Dates::words($form->typed->date), $form->typed->date],
                ['Into', BankPages::account($account), null],
                ['Amount', Settling::words($total), null],
                ['It holds', DepositForm::named($payments), null],
                $form->typed->memo === '' ? null : ['Memo', $form->typed->memo, null],
            ])),
            'points' => [
                'The bank\'s statement shows it as one amount, '.Settling::words($total).'. If the slip says something else, go back.',
                match (count($payments)) {
                    0 => 'It holds no payments, so nothing leaves undeposited funds.',
                    1 => DepositForm::named($payments).' no longer waits in undeposited funds. What it paid does not change.',
                    default => DepositForm::named($payments).' no longer wait in undeposited funds. What they paid does not change.',
                },
                'It is recorded once and never edited: a mistake is corrected by a void, while the bank\'s line is not matched to it.',
            ],
            'posts' => array_map(static fn (LineInput $post): array => Settling::line((int) $post->account, $post->contactId, $post->amountMinor), $posts),
            'postsTitle' => 'One entry, line by line',
            'postsNote' => null,
            'action' => route('bank.deposits.store'),
            'hidden' => $form->hidden(),
            'button' => 'Record the deposit',
            'back' => 'Back to the form, as typed',
        ]);
    }

    private function recorded(Deposit $deposit, string $done, int $entryId, bool $again): RedirectResponse
    {
        return redirect()->route('bank.deposits.show', $deposit)->with('news', [
            'done' => $done, 'entry' => LedgerEntry::query()->whereKey($entryId)->value('number'), 'entry_id' => $entryId, 'again' => $again,
        ]);
    }

    private function page(DepositForm $form, Problems $problems, int $code = 200): Response
    {
        $data = DepositForm::data($form->typed, $form->payments);

        return response()->view('bank.deposits.form', [
            ...$data, 'problems' => $problems, 'accounts' => ExpenseChoices::moneyAccounts($data['chart']), 'closedThrough' => $this->lock->closedThrough(),
        ], $code);
    }

    private function voidPage(Deposit $deposit, string $date, string $reason, string $key, Problems $problems, int $code = 200): Response
    {
        return response()->view('bank.deposits.void', [
            'deposit' => $deposit, 'account' => LedgerAccount::query()->findOrFail($deposit->account_id),
            'payments' => array_values(DepositLine::query()->where('deposit_id', $deposit->id)->whereNotNull('customer_payment_id')->orderBy('line_no')->pluck('customer_payment_id')->all()),
            'date' => $date, 'reason' => $reason, 'key' => $key, 'problems' => $problems, 'closedThrough' => $this->lock->closedThrough(),
            'stays' => $this->standing($deposit), 'posts' => Settling::turnedAround($deposit->entry_id),
        ], $code);
    }

    /**
     * What stands in the way of its void whatever its date and its reason.
     *
     * @return list<Refusal>
     */
    private function standing(Deposit $deposit): array
    {
        $on = Settling::startDate(Clock::date(), Dates::plain((string) $deposit->deposit_date));

        return array_values(array_filter($this->deposits->voidRefusalsOn($deposit, $on), static fn (Refusal $refusal): bool => ! isset(self::VOID[$refusal->reason])));
    }

    private static function isVoid(Deposit $deposit): bool
    {
        return DocumentVoid::query()->where('document_type', Deposit::DOCUMENT_TYPE)->where('document_id', $deposit->id)->exists();
    }

    /**
     * What each deposit holds, in a few words: "Payments 15 and 16, Bank fees"; "Payment 15, taken back by the bank".
     *
     * @param  Collection<int, Deposit>  $deposits
     * @return array<int, string> by the deposit's id
     */
    private static function holds(Collection $deposits): array
    {
        $lines = DepositLine::query()->with('account')->whereIn('deposit_id', $deposits->pluck('id')->all())->orderBy('line_no')->get()->groupBy('deposit_id');
        $holds = [];

        foreach ($deposits as $deposit) {
            $all = $lines->get($deposit->id, collect());
            $payments = array_values($all->pluck('customer_payment_id')->filter()->all());
            $others = $all->whereNull('customer_payment_id')->map(static fn (DepositLine $line): string => (string) $line->account?->name)->unique()->values()->all();
            $holds[$deposit->id] = $deposit->kind === Deposit::KIND_RETURN
                ? "Payment {$deposit->returned_payment_id}, taken back by the bank"
                : implode(', ', [...($payments === [] ? [] : [DepositForm::named($payments)]), ...(count($others) > 3 ? [count($others).' other accounts'] : $others)]);
        }

        return $holds;
    }
}
