<?php

namespace App\Http\Controllers\Banking;

use App\Banking\AccountsAtTheBank;
use App\Banking\BankImports;
use App\Banking\LineGroup;
use App\Banking\SortedLine;
use App\Http\Banking\BankPages;
use App\Http\Banking\ImportCheck;
use App\Http\Banking\TypedLineForm;
use App\Http\Books\Problems;
use App\Http\Controllers\Controller;
use App\Http\Sales\Settling;
use App\Ledger\Dates;
use App\Ledger\Refused;
use App\Models\BankLine;
use App\Models\LedgerAccount;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Typing a bank line from a statement (the bank import plan's section D;
 * mockups/books-0.9, "Typing a line"). A line that is new is added at once;
 * one the account holds already, or that looks like one, is asked about first
 * (no sheet draws that question). The rules are App\Banking\BankImports'.
 */
class TypedLinesController extends Controller
{
    public function __construct(private readonly BankImports $imports) {}

    public function create(Request $request): Response
    {
        $account = $request->query('account');

        return $this->page(TypedLineForm::blank(is_string($account) ? $account : ''), new Problems);
    }

    public function store(Request $request): Response|RedirectResponse
    {
        $form = TypedLineForm::fromRequest($request);
        $problems = new Problems;

        if ($request->input('step') === 'edit') {
            return $this->page($form, $problems);
        }

        // The same form again is answered with what it did, and asked nothing.
        $first = $this->imports->byRequestKey($form->key);

        if ($first === null) {
            $rows = $form->rows($problems);

            if ($form->account === '' || ! ctype_digit($form->account)) {
                $problems->add('Choose the account the line is on.', 'y-account');
            }

            try {
                if (ctype_digit($form->account)) {
                    $line = $this->imports->previewTyped((int) $form->account, $rows)->lines[0] ?? null;

                    if (! $problems->any() && $line !== null) {
                        if (in_array($line->group, [LineGroup::BeforeStart, LineGroup::Reconciled], true)) {
                            throw new \LogicException('A typed line dated where none comes in is refused before it is sorted.');
                        }

                        if ($form->held === '' && TypedLineForm::asks($line)) {
                            return $this->ask($form, $line);
                        }

                        $first = $this->imports->type((int) $form->account, $rows, $form->ticks(), $form->key)->import;
                    }
                }
            } catch (Refused $refused) {
                TypedLineForm::refused($refused->refusals(), $problems);
            }
        }

        if ($first === null) {
            return $this->page($form, $problems->any() ? $problems : $problems->add('The line was not added. Look at it again.'), 422);
        }

        $news = ['id' => $first->id, 'again' => ! $first->wasRecentlyCreated];

        return $form->another
            ? redirect()->route('bank.lines.create', ['account' => $first->account_id])->with('bank_typed', $news)
            : redirect()->route('bank.account', $first->account_id)->with('bank_typed', $news);
    }

    /** "Is this a second line?": the line typed and the one like it, side by side in words. */
    private function ask(TypedLineForm $form, SortedLine $line): Response
    {
        $account = LedgerAccount::query()->findOrFail((int) $form->account);
        $incoming = $line->line;
        $here = $line->group === LineGroup::LooksAlike
            ? BankLine::query()->with('import')->whereIn('id', $line->like)->orderBy('id')->limit(3)->get()
            : BankLine::query()->with('import')->where('account_id', $account->id)->where('identity', $incoming->identity)->whereHas('import', static fn ($query) => $query->whereDoesntHave('removal'))->orderBy('id')->limit(3)->get();
        $points = array_values($here->map(static fn (BankLine $one): string => sprintf(
            'Already here: %s, %s, %s, %s.', BankPages::words($one), Dates::words(Dates::plain($one->line_date)), Settling::plain($one->amount_minor), ImportCheck::from($one),
        ))->all());

        return response()->view('invoicing.settle.confirm', [
            'title' => 'Is this a second line?',
            'eyebrow' => 'Type a bank line',
            'facts' => array_values(array_filter([
                ['Account', BankPages::account($account), null],
                ['Date', Dates::words($incoming->date), $incoming->date],
                ['The bank\'s words', BankPages::shown($incoming->description), null],
                $incoming->checkNumber === null ? null : ['Check number', $incoming->checkNumber, null],
                ['Amount', Settling::words(abs($incoming->amountMinor)).' '.BankPages::direction($account, $incoming->amountMinor), null],
            ])),
            'points' => [
                ...$points,
                'If the statement shows it once, go back: it is in Anvil Books already.',
                'Add it only if the statement shows it one more time than Anvil Books does. It posts nothing.',
            ],
            'posts' => null, 'postsTitle' => '', 'postsNote' => null,
            'action' => route('bank.lines.store'),
            'hidden' => $form->hidden($line->held),
            'button' => 'Yes, add it as well',
            'back' => 'Back to the form, as typed',
        ]);
    }

    private function page(TypedLineForm $form, Problems $problems, int $code = 200): Response
    {
        return response()->view('bank.lines.form', [
            'form' => $form, 'problems' => $problems,
            'accounts' => array_values(array_map(static fn (array $row): LedgerAccount => $row['account'], array_filter(app(AccountsAtTheBank::class)->all(), static fn (array $row): bool => $row['start'] !== null))),
        ], $code);
    }
}
