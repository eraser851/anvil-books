<?php

namespace App\Http\Controllers\Banking;

use App\Banking\AccountLines;
use App\Banking\BankMatchReading;
use App\Banking\BankRecordings;
use App\Banking\BankRuleSuggestions;
use App\Banking\BankStartReading;
use App\Banking\BankSuggestions;
use App\Banking\LinesToChoose;
use App\Banking\RecordAs;
use App\Banking\RuleToRemember;
use App\Banking\SuggestedLine;
use App\Banking\SuggestedRecording;
use App\Http\Banking\BankNews;
use App\Http\Banking\BankPages;
use App\Http\Banking\RecordForm;
use App\Http\Banking\RecordWords;
use App\Http\Bills\OpenBillWords;
use App\Http\Books\Figures;
use App\Http\Books\Problems;
use App\Http\Controllers\Controller;
use App\Http\Sales\Settling;
use App\Ledger\Dates;
use App\Ledger\LineInput;
use App\Ledger\Lock;
use App\Ledger\Reasons;
use App\Ledger\Refused;
use App\Models\BankLine;
use App\Models\BankMatch;
use App\Models\LedgerAccount;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * "Record as" (mockups/books-0.9, record-*): the form of one of the nine
 * kinds, filled in from a bank line; one question that says what will be
 * recorded; and recording it, matched in the same step. What may be recorded
 * is App\Banking\BankRecordings' and each kind's own service's to say; the
 * request key is made of the line, the kind and the line's attempt, so a form
 * sent twice records once.
 */
class RecordingsController extends Controller
{
    public function __construct(
        private readonly BankRecordings $recordings,
        private readonly BankMatchReading $reading,
        private readonly BankStartReading $starts,
        private readonly BankSuggestions $suggestions,
        private readonly BankRuleSuggestions $rules,
        private readonly Lock $lock,
    ) {}

    /** The form filled in from the line, or from a rule in use that suggests this kind for it (?rule=). */
    public function create(Request $request, BankLine $line, RecordAs $kind): Response|RedirectResponse
    {
        $elsewhere = $this->elsewhere($line, $kind);

        if ($elsewhere !== null) {
            return $elsewhere;
        }

        $account = $this->account($line);
        $rule = $request->query('rule');
        // A notice of open bills leads here for its vendor.
        $vendor = $request->query('vendor');
        $for = in_array($kind, [RecordAs::BillPayment, RecordAs::VendorCreditRefund], true) && is_string($vendor) && ctype_digit($vendor) ? ['contact_id' => (int) $vendor] : [];
        $says = is_string($rule) && ctype_digit($rule) ? $this->suggested($line, $kind, (int) $rule) : null;

        return $this->page($says !== null
            ? RecordForm::start($line, $account, $kind, $says->attempt, $says->ruleId, $says->fields)
            : RecordForm::start($line, $account, $kind, $this->attempt($line), null, $for + $this->recordings->startingForm($line, $kind)), new Problems);
    }

    /** The question for the form as typed, or the document recorded once the question is answered. */
    public function store(Request $request, BankLine $line, RecordAs $kind): Response|RedirectResponse
    {

        if (! $kind->fits($line->amount_minor)) {
            return $this->wrongWay($line, $kind);
        }

        $account = $this->account($line);
        $form = RecordForm::read($line, $account, $kind, $request->all());
        $problems = new Problems;

        if ($request->input('step') === 'edit') {
            return $this->page($form, $problems);
        }

        if ($request->input('step') !== 'confirm' && $request->input('action') !== 'record') {
            $form->pressed($request, $problems);

            return $this->page($form, $problems, $problems->any() ? 422 : 200);
        }

        $fields = $form->fields($problems);

        if ($problems->any()) {
            return $this->page($form, $problems, 422);
        }

        try {
            $asked = $request->input('step') === 'confirm' ? null : $this->recordings->preview($line, $kind, $fields, $form->attempt, $form->rule);

            if ($asked !== null) {
                return $asked['refusals'] === [] ? $this->question($form, $asked['lines'], $asked['notices']) : throw new Refused($asked['refusals']);
            }

            // The question was answered; or the form was sent and answered before, and recording it again only finds what it made.
            return $this->recorded($this->recordings->record($line, $kind, $fields, $form->attempt, $form->rule), $form);
        } catch (Refused $refused) {
            $form->refused($refused->refusals(), $problems, $this->lock->closedThrough());

            // Read again, the form is the line's as it is now; what was typed stays (R11).
            return $this->page(in_array(Reasons::LINE_CHANGED, array_column($refused->refusals(), 'reason'), true) ? RecordForm::read($line, $account, $kind, ['attempt' => (string) $this->attempt($line)] + $request->all()) : $form, $problems, 422);
        }
    }

    /**
     * @param  list<LineInput>  $posts  the lines the entry would hold
     * @param  list<string>  $notices  what the person should know first; an expense's are the open bills it may be paying
     */
    private function question(RecordForm $form, array $posts, array $notices): Response
    {
        [$line, $account, $kind] = [$form->line, $form->account, $form->kind];
        $noun = RecordWords::noun($kind);
        $near = $this->near($line);
        $toTheBill = $kind !== RecordAs::Expense ? null : route('bank.record', array_filter([$line, RecordAs::BillPayment->value, 'vendor' => $form->hidden()['vendor'] ?? '']));

        return response()->view('invoicing.settle.confirm', [
            'title' => "Record this {$noun} and match it?",
            'eyebrow' => 'Bank, '.BankPages::account($account),
            'notice' => $near === null ? null : [
                'title' => 'Is it in the books already?',
                'words' => ucfirst($near).' '.(str_contains($near, ' and ') ? 'agree' : 'agrees').' with this line. If that is what the bank shows, go back and match it: recording it here would put it in the books twice.',
                'text' => 'See it beside the bank\'s line', 'href' => route('bank.match', [$account, 'line' => $line->id]),
            ],
            'openBills' => $toTheBill === null ? [] : array_map(static fn (string $notice): array => OpenBillWords::notice($notice, $toTheBill), $notices),
            'facts' => array_values(array_filter([
                ['Date', Figures::words($form->date()), $form->date()],
                [RecordWords::side($kind, $line->amount_minor), BankPages::account($account), null],
                ['Amount', Settling::words($form->amount()), null],
                ...$form->facts(),
            ])),
            'points' => [
                ...$form->about($posts),
                ...($toTheBill === null ? $notices : []),
                'It is matched to '.BankNews::line($line).', in the same step.',
                'It is recorded once and never edited: a mistake is corrected by taking the match off, then voiding it.',
            ],
            'posts' => array_map(static fn (LineInput $post): array => Settling::line((int) $post->account, $post->contactId, $post->amountMinor), $posts),
            'postsTitle' => 'One entry, '.($form->date() === Dates::plain($line->line_date) ? 'dated the bank\'s date' : 'dated '.Figures::words($form->date())),
            'postsNote' => null,
            'action' => route('bank.record.store', [$line, $kind->value]),
            'hidden' => $form->hidden(),
            'button' => 'Record and match',
            'back' => 'Back to the form, as typed',
        ]);
    }

    private function recorded(BankMatch $match, RecordForm $form): RedirectResponse
    {
        $done = redirect()->route('bank.account', $form->account);
        $items = app(AccountLines::class)->booksOf([$match->id])[$match->id] ?? [];
        [$book] = BankPages::inTheBooks($items);
        $link = ['text' => "See {$book['name']}", 'href' => $book['url'] ?? route('bank.matches.show', $match)];

        if (! $match->wasRecentlyCreated) {
            return $done->with(BankNews::KEY, BankNews::of('info', 'This form was sent already.', $match->removal()->exists()
                ? ["{$book['name']} was recorded once. Its match has been taken off since."]
                : ["{$book['name']} was recorded and matched once."], [], $link));
        }

        return $done->with(BankNews::KEY, BankNews::of('success', "{$book['name']} is recorded and matched.", [
            "{$book['name']}, ".Settling::words($form->amount()).', posted as '.$items[0]->line?->entry?->number.', is matched to '.BankNews::line($form->line).'.',
        ], [], $link))->with('bank_remember', app(RuleToRemember::class)->of($match) === null ? null : [
            'match' => $match->id, 'what' => RecordWords::noun($form->kind), 'words' => BankPages::words($form->line),
        ]);
    }

    private function page(RecordForm $form, Problems $problems, int $code = 200): Response
    {
        return response()->view('bank.record.form', [
            'record' => $form, 'line' => $form->line, 'account' => $form->account, 'kind' => $form->kind, 'problems' => $problems,
            'closedThrough' => $this->lock->closedThrough(),
            ...$form->data(),
        ], $code);
    }

    /** Where a line that can't be recorded so leads: the line's match, or the account's page and why. */
    private function elsewhere(BankLine $line, RecordAs $kind): ?RedirectResponse
    {
        if ($this->starts->standing($line->account_id) === null) {
            return redirect()->route('bank');
        }

        $match = $this->reading->standing(BankMatchReading::BANK_LINE, [$line->id])[$line->id] ?? null;

        return match (true) {
            $match !== null => redirect()->route('bank.matches.show', $match)->with('bank_news', 'This line of the bank\'s is matched already.'),
            ! $kind->fits($line->amount_minor) => $this->wrongWay($line, $kind),
            default => null,
        };
    }

    private function wrongWay(BankLine $line, RecordAs $kind): RedirectResponse
    {
        try {
            $this->recordings->startingForm($line, $kind);
        } catch (Refused $refused) {
            return redirect()->route('bank.account', $line->account_id)->with('bank_news', $refused->refusals()[0]->sentence);
        }

        return redirect()->route('bank.account', $line->account_id);
    }

    private function account(BankLine $line): LedgerAccount
    {
        return LedgerAccount::query()->findOrFail($line->account_id);
    }

    private function attempt(BankLine $line): int
    {
        return $this->reading->attempts([$line->id])[$line->id] ?? 0;
    }

    private function suggested(BankLine $line, RecordAs $kind, int $rule): ?SuggestedRecording
    {
        foreach ($this->rules->read($this->suggestions->read($line->account_id))->lines as $says) {
            if ($says->bankLineId === $line->id && $says->ruleId === $rule && $says->kind === $kind) {
                return $says;
            }
        }

        return null;
    }

    /** What in the books agrees with the line at this moment: "Expense 28", "Payment 15 and Payment 16"; null when nothing does. */
    private function near(BankLine $line): ?string
    {
        $row = array_values(array_filter($this->suggestions->read($line->account_id)->lines, static fn (SuggestedLine $row): bool => $row->bankLineId === $line->id))[0] ?? null;
        $answer = $row->answers[0] ?? null;

        if ($answer === null) {
            return null;
        }

        $books = app(LinesToChoose::class)->named($answer->ledgerLineIds, $answer->startItemIds);

        return implode(' and ', array_column(BankPages::inTheBooks([...array_values($books['lines']), ...array_values($books['items'])]), 'name'));
    }
}
