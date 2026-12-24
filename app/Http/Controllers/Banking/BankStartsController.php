<?php

namespace App\Http\Controllers\Banking;

use Anvil\Core\Clock;
use App\Banking\BankBalance;
use App\Banking\BankStarts;
use App\Banking\MoneyItem;
use App\Banking\StartSums;
use App\Expenses\ExpenseAccounts;
use App\Http\Banking\BankPages;
use App\Http\Banking\StartForm;
use App\Http\Books\Problems;
use App\Http\Controllers\Controller;
use App\Http\Sales\Settling;
use App\Ledger\Balances;
use App\Ledger\Dates;
use App\Ledger\Lock;
use App\Ledger\Reasons;
use App\Ledger\Refusal;
use App\Ledger\Refused;
use App\Models\BankAccount;
use App\Models\BankStart;
use App\Models\BankStartItem;
use App\Models\LedgerAccount;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * An account's bank start (the bank import plan's section H; mockups/books-0.9,
 * "Bank start"): the form with its sums, the start's own page, and taking it
 * off. The rules are App\Banking\BankStarts'. Giving a start asks no question:
 * it posts nothing, and it can be taken off.
 */
class BankStartsController extends Controller
{
    public const REASON_LIMIT = 200;

    public function __construct(
        private readonly BankStarts $starts,
        private readonly Lock $lock,
    ) {}

    /** The form, empty, dated the end of last month (or the day the books start, when later). An account with a start goes to it. */
    public function create(LedgerAccount $account): Response|RedirectResponse
    {
        abort_unless(ExpenseAccounts::isMoney($account), 404);
        $standing = BankStart::query()->where('account_id', $account->id)->whereDoesntHave('removal')->first();

        if ($standing !== null) {
            return redirect()->route('bank.starts.show', $standing);
        }

        $lastMonth = Dates::addDays(substr(Clock::date(), 0, 8).'01', -1);

        return $this->page(StartForm::blank($account, max($lastMonth, $this->lock->booksStart() ?? $lastMonth)), new Problems);
    }

    public function store(Request $request, LedgerAccount $account): Response|RedirectResponse
    {
        abort_unless(ExpenseAccounts::isMoney($account), 404);
        $form = StartForm::fromRequest($request, $account);
        $action = is_string($request->input('action')) ? $request->input('action') : 'sums';
        $problems = new Problems;

        if ($action === 'add') {
            return $this->page($form->withRow(), $problems);
        }

        if (preg_match('/\Aremove-(\d{1,4})\z/', $action, $match) === 1) {
            return $this->page($form->withoutRow((int) $match[1]), $problems);
        }

        if ($action === 'months') {
            return $this->page($form->withEveryMonth(), $problems);
        }

        $fields = $form->fields($problems);

        if ($action !== 'start') {
            return $this->page($form, $problems, $problems->any() ? 422 : 200, $this->starts->preview($fields)['sums']);
        }

        try {
            if ($problems->any()) {
                $refusals = $this->starts->preview($fields)['refusals'];
            } else {
                $start = $this->starts->give($fields, $form->key);

                return redirect()->route('bank.starts.show', $start)->with('bank_start', $start->wasRecentlyCreated ? 'given' : 'again');
            }
        } catch (Refused $refused) {
            $refusals = $refused->refusals();
        }

        $sums = $this->starts->preview($fields)['sums'];
        StartForm::refused(array_values(array_filter($refusals, static fn (Refusal $refusal): bool => $refusal->reason !== Reasons::START_DOES_NOT_AGREE)), $problems);

        foreach ($refusals as $refusal) {
            if ($refusal->reason === Reasons::START_DOES_NOT_AGREE) {
                $problems->add($refusal->sentence, 's-bank', $sums === null ? null : self::apart($account, $sums));
            }
        }

        return $this->page($form, $problems, 422, $sums);
    }

    /** What was given, by whom, its items, and what can be done with it. One that was taken off says so. */
    public function show(BankStart $start): Response
    {
        $start->load(['account', 'items.ledgerLine.entry', 'removal']);
        $items = array_values($start->items->map(static fn (BankStartItem $item): MoneyItem => MoneyItem::ofStartItem($item))->all());
        $known = BankAccount::query()->where('account_id', $start->account_id)->first();

        return response()->view('bank.starts.show', [
            'start' => $start,
            'account' => $start->account,
            'items' => BankPages::inTheBooks($items),
            'outstanding' => Settling::plain($start->bank_minor - $start->book_minor),
            'names' => BankPages::names([$start->started_by, $start->removal?->removed_by]),
            'lastFour' => $start->removal === null ? $known?->last_four : null,
            'numberKept' => $start->removal === null && $known?->file_key !== null,
            'stays' => $start->removal === null ? $this->starts->whyItStays($start) : [],
        ]);
    }

    /** "Take off the bank start?", or why it can't be now. One already off goes to its page. */
    public function takeOffForm(BankStart $start): Response|RedirectResponse
    {
        return $start->removal()->exists() ? redirect()->route('bank.starts.show', $start) : $this->takeOffPage($start, '', new Problems);
    }

    public function takeOff(Request $request, BankStart $start): Response|RedirectResponse
    {
        $reason = is_string($request->input('reason')) ? trim($request->input('reason')) : '';

        if ($request->input('step') !== 'confirm') {
            return $this->takeOffPage($start, $reason, new Problems);
        }

        $again = $start->removal()->exists();

        try {
            $this->starts->takeOff($start, $reason);
        } catch (Refused $refused) {
            $problems = new Problems;

            foreach ($refused->refusals() as $refusal) {
                $problems->add($refusal->sentence, $refusal->reason === Reasons::TOO_LONG ? 'q-reason' : null);
            }

            return $this->takeOffPage($start, $reason, $problems, 422);
        }

        return redirect()->route('bank.starts.show', $start)->with('bank_start', $again ? 'off-again' : 'off');
    }

    private function takeOffPage(BankStart $start, string $reason, Problems $problems, int $code = 200): Response
    {
        $stays = $this->starts->whyItStays($start);

        if (! $problems->any()) {
            foreach ($stays as $refusal) {
                $problems->add($refusal->sentence);
            }
        }

        return response()->view('bank.starts.take-off', [
            'start' => $start, 'account' => $start->account, 'reason' => $reason, 'problems' => $problems, 'stays' => $stays !== [],
        ], $code);
    }

    private function page(StartForm $form, Problems $problems, int $code = 200, ?StartSums $sums = null): Response
    {
        $books = Dates::isDate($form->date) ? (app(Balances::class)->asOf($form->date)[$form->account->id] ?? null)?->minor() ?? 0 : null;

        return response()->view('bank.starts.form', [
            'form' => $form,
            'account' => $form->account,
            'card' => BankPages::isCard($form->account),
            'books' => $books,
            'sums' => $sums,
            'problems' => $problems,
            ...$form->lines(),
            'numberKept' => BankAccount::query()->where('account_id', $form->account->id)->whereNotNull('file_key')->exists(),
        ], $code);
    }

    /** "This is $0.01 less than the books and the outstanding items come to, 5,747.65." A card's is what is owed. */
    private static function apart(LedgerAccount $account, StartSums $sums): string
    {
        $card = BankPages::isCard($account);
        $difference = BankBalance::stored((int) $sums->difference(), $card);

        return sprintf(
            'This is %s %s than the books and the outstanding items come to, %s.',
            Settling::words(abs($difference)), $difference < 0 ? 'less' : 'more', Settling::plain(BankBalance::stored($sums->comesTo(), $card)),
        );
    }
}
