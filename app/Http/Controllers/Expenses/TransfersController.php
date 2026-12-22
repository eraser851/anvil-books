<?php

namespace App\Http\Controllers\Expenses;

use Anvil\Core\Clock;
use App\Expenses\CardAccounts;
use App\Expenses\TransferList;
use App\Expenses\Transfers;
use App\Http\Books\Figures;
use App\Http\Books\Problems;
use App\Http\Controllers\Controller;
use App\Http\Expenses\DocumentPages;
use App\Http\Expenses\ExpenseChoices;
use App\Http\Expenses\ExpenseWords;
use App\Http\Expenses\TransferForm;
use App\Http\Sales\ReadingDates;
use App\Http\Sales\Settling;
use App\Ledger\Dates;
use App\Ledger\LineInput;
use App\Ledger\Lock;
use App\Ledger\Refusal;
use App\Ledger\Refused;
use App\Models\LedgerAccount;
use App\Models\LedgerEntry;
use App\Models\Transfer;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Transfers and "Pay this card" (the expenses plan's section E;
 * mockups/books-0.8, BM166 to BM169): the list, a new transfer with its one
 * question before it is recorded, and a transfer's own page. The rules are
 * App\Expenses\Transfers'; what a card is owed is CardAccounts'.
 */
class TransfersController extends Controller
{
    public function __construct(
        private readonly Transfers $transfers,
        private readonly CardAccounts $cards,
        private readonly Lock $lock,
    ) {}

    /** Every transfer, newest first, or those of the dates asked for. */
    public function index(Request $request, TransferList $list): Response
    {
        $problems = new Problems;
        $given = static fn (string $name): bool => ReadingDates::typed($request, $name) !== null;
        // Only a date that was asked for limits the list, so each is read on its own.
        $from = $given('from') ? ReadingDates::one($request, 'from', Clock::date(), '"From"', 't-from', $problems) : null;
        $to = $given('to') ? ReadingDates::one($request, 'to', Clock::date(), '"To"', 't-to', $problems) : null;

        if ($from !== null && $to !== null && $from > $to) {
            $problems->add('"From" is after "To". Choose a "From" on or before the "To".', 't-from');
        }

        $voids = $request->query('void') === '1';

        return response()->view('expenses.transfers.index', [
            'list' => $problems->any() ? null : $list->read($from, $to, $voids, max(1, (int) $request->query('page', '1'))),
            'cards' => array_values(array_filter(array_column($this->cards->on(Clock::date()), 'account'), static fn (LedgerAccount $card): bool => ! $card->isRetired())),
            'today' => Clock::date(),
            'problems' => $problems,
            'typed' => ['from' => ReadingDates::shown($request, 'from', $from), 'to' => ReadingDates::shown($request, 'to', $to), 'void' => $voids],
        ], $problems->any() ? 422 : 200);
    }

    /** An empty form, or "Pay this card" (?card=) with the balance owed on a date (?on=, today when left out). */
    public function create(Request $request): Response
    {
        $id = $request->query('card');

        if (! is_string($id) || ! ctype_digit($id)) {
            return $this->page(TransferForm::blank(Clock::date()), new Problems);
        }

        $card = LedgerAccount::query()->where('subtype', CardAccounts::SUBTYPE)->findOrFail((int) $id);
        $form = TransferForm::payCard($this->cards->payForm($card, Clock::date()));
        $on = $request->query('on');

        return $this->page(is_string($on) && Dates::isDate($on) ? $form->paying($this->cards, $on) : $form, new Problems);
    }

    /** The form, sent: the balance filled in, the question before it is recorded, back from it, or recorded. */
    public function store(Request $request): Response|RedirectResponse
    {
        $confirmed = $request->input('step') === 'confirm';
        $action = $confirmed || $request->input('step') === 'edit' ? null : $request->input('action');
        $form = TransferForm::fromRequest($request)->withBalance($this->cards, $action === 'totals');
        $problems = new Problems;

        if (! $confirmed && $action !== 'record') {
            return $this->page($form, $problems);
        }

        $fields = $form->fields($problems);

        if (! $confirmed || $problems->any()) {
            $preview = $this->transfers->preview($fields);

            return $problems->any() || $preview['refusals'] !== [] ? $this->refused($form, $preview['refusals'], $problems) : $this->ask($form, $preview['lines']);
        }

        try {
            $transfer = $this->transfers->record($fields, $form->key);
        } catch (Refused $refused) {
            return $this->refused($form, $refused->refusals(), $problems);
        }

        $entry = LedgerEntry::query()->find($transfer->entry_id, ['id', 'number']);

        return redirect()->route('expenses.transfers.show', $transfer)->with('news', [
            'done' => "{$transfer->label()} was recorded", 'entry' => $entry?->number, 'entry_id' => $entry?->id, 'again' => ! $transfer->wasRecentlyCreated,
        ]);
    }

    public function show(Transfer $transfer, DocumentPages $pages): Response
    {
        return $pages->transfer($transfer);
    }

    /** @param list<Refusal> $refusals */
    private function refused(TransferForm $form, array $refusals, Problems $problems): Response
    {
        ExpenseWords::transferRefused($refusals, $form, $problems, $this->lock->closedThrough());

        return $this->page($form, $problems, 422);
    }

    /**
     * "Record this transfer?": what it posts, and that it is recorded once.
     *
     * @param  non-empty-list<LineInput>  $lines  what Transfers::preview() says the entry would hold
     */
    private function ask(TransferForm $form, array $lines): Response
    {
        $chart = ExpenseChoices::chart();
        [$from, $to] = [$chart[$lines[0]->account], $chart[$lines[1]->account]];
        [$date, $amount] = [Dates::words($form->date), Settling::words($lines[1]->amountMinor)];
        $pays = $to->subtype === CardAccounts::SUBTYPE;

        return response()->view('invoicing.settle.confirm', [
            'title' => 'Record this transfer?',
            'eyebrow' => 'Expenses',
            'facts' => array_values(array_filter([
                ['Date', $date, $form->date],
                ['From', ExpenseWords::account($from), null],
                ['To', ExpenseWords::account($to), null],
                ['Amount', $amount, null],
                $form->reference === '' ? null : ['Reference', $form->reference, null],
                $form->memo === '' ? null : ['Memo', $form->memo, null],
            ])),
            'points' => array_values(array_filter([
                sprintf('It posts to the books on %s: %s by %s, %s by the same.', $date, ExpenseWords::moves($from, $lines[0]->amountMinor), $amount, ExpenseWords::moves($to, $lines[1]->amountMinor)),
                'It is not an expense: profit does not change, and it is not counted as money out.',
                $pays ? 'The charges on the card were counted when they were recorded; this pays for them.' : null,
                'It takes the next transfer number when it is recorded.',
                'It is recorded once and never edited: a mistake is corrected by voiding it.',
            ])),
            'posts' => array_map(static fn (LineInput $line): array => Settling::line((int) $line->account, null, $line->amountMinor), $lines),
            'postsTitle' => 'The entry, line by line',
            'postsNote' => 'The account the money leaves comes first, then the one it goes to.',
            'action' => route('expenses.transfers.store'),
            'hidden' => $form->hidden(),
            'button' => 'Record the transfer',
            'back' => 'Back to the form, as typed',
        ]);
    }

    private function page(TransferForm $form, Problems $problems, int $code = 200): Response
    {
        $chart = ExpenseChoices::chart();
        $card = $form->paidCard();

        return response()->view('expenses.transfers.form', [
            'form' => $form,
            'problems' => $problems,
            'chart' => $chart,
            'moneyAccounts' => ExpenseChoices::moneyAccounts($chart),
            'closedThrough' => $this->lock->closedThrough(),
            'card' => $card,
            'owed' => $card === null || ! Dates::isDate($form->balanceShown) ? null : $this->cards->owed($card, $form->balanceShown),
            'shownOn' => Dates::isDate($form->balanceShown) ? Figures::words($form->balanceShown) : null,
        ], $code);
    }
}
