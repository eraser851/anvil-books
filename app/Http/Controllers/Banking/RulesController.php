<?php

namespace App\Http\Controllers\Banking;

use App\Banking\BankRules;
use App\Banking\RuleToRemember;
use App\Http\Banking\BankNews;
use App\Http\Banking\BankPages;
use App\Http\Banking\RuleForm;
use App\Http\Banking\RuleWords;
use App\Http\Books\Problems;
use App\Http\Controllers\Controller;
use App\Http\Expenses\ExpenseChoices;
use App\Ledger\Refused;
use App\Models\BankLine;
use App\Models\BankMatch;
use App\Models\BankRule;
use App\Models\Contact;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The bank rules (mockups/books-0.9: rules, rules-none, rule-edit,
 * rule-remember): the list in the order they are read, making, changing and
 * removing one, and "Remember this", the same form filled in from a line just
 * recorded. What a rule may say, and its history, are App\Banking\BankRules'.
 */
class RulesController extends Controller
{
    public function __construct(private readonly BankRules $rules) {}

    public function index(): Response
    {
        return $this->list(new Problems);
    }

    /** An empty form; with ?match=, one filled in from what was recorded from a line. */
    public function create(Request $request, RuleToRemember $remember): Response|RedirectResponse
    {
        $id = $request->query('match');

        if (! is_string($id) || ! ctype_digit($id)) {
            return $this->page(RuleForm::blank(), null, null, new Problems);
        }

        $match = BankMatch::query()->findOrFail((int) $id);
        $fields = $remember->of($match);

        return $fields === null
            ? redirect()->route('bank.rules')->with('bank_news', 'There is no rule to remember from that line: a rule says the same already, or it was not recorded by hand as one that a rule can suggest.')
            : $this->page(RuleForm::remembered($fields), null, $match, new Problems);
    }

    public function store(Request $request): Response|RedirectResponse
    {
        $form = RuleForm::fromRequest($request);
        $problems = new Problems;
        $id = $request->input('match');
        $match = is_string($id) && ctype_digit($id) ? BankMatch::query()->find((int) $id) : null;

        try {
            $fields = $form->fields($problems);

            if (! $problems->any()) {
                $rule = $this->rules->make($fields);

                return redirect()->route('bank.rules')->with(BankNews::KEY, $rule->wasRecentlyCreated
                    ? BankNews::of('success', "Rule {$this->place($rule)} is saved.", ['It is read last. It suggests; nothing is recorded until you say so.'])
                    : BankNews::of('info', "Rule {$this->place($rule)} says this already.", ['No other was made.']));
            }
        } catch (Refused $refused) {
            RuleForm::refused($refused->refusals(), $problems);
        }

        return $this->page($form, null, $match, $problems, 422);
    }

    public function edit(BankRule $rule): Response|RedirectResponse
    {
        return $rule->isRetired() ? $this->removedAlready() : $this->page(RuleForm::of($rule), $rule, null, new Problems);
    }

    /** The rule as changed; or, with "Remove this rule", a question, and then the rule removed. */
    public function update(Request $request, BankRule $rule): Response|RedirectResponse
    {
        if ($rule->isRetired()) {
            return $this->removedAlready();
        }

        if ($request->input('action') === 'remove') {
            return match ($request->input('step')) {
                'edit' => redirect()->route('bank.rules.edit', $rule),
                'confirm' => $this->remove($rule),
                default => $this->ask($rule),
            };
        }

        $form = RuleForm::fromRequest($request);
        $problems = new Problems;

        try {
            $fields = $form->fields($problems);

            if (! $problems->any()) {
                $was = BankRules::describe($rule);
                $now = $this->rules->change($rule, $fields);

                return redirect()->route('bank.rules')->with(BankNews::KEY, BankRules::describe($now) === $was
                    ? BankNews::of('info', "Rule {$this->place($now)} is as it was.", ['Nothing was changed.'])
                    : BankNews::of('success', "Rule {$this->place($now)} is changed.", ['Nothing recorded is changed by it.']));
            }
        } catch (Refused $refused) {
            RuleForm::refused($refused->refusals(), $problems);
        }

        return $this->page($form, $rule, null, $problems, 422);
    }

    /** One rule up or down a place: the order wanted is worked out from the order the page showed. */
    public function reorder(Request $request): Response|RedirectResponse
    {
        $seen = array_values(is_array($request->input('seen')) ? $request->input('seen') : []);
        $wanted = $seen;

        foreach (['up' => -1, 'down' => 1] as $name => $step) {
            $at = $request->input($name);

            if (is_string($at) && ctype_digit($at) && isset($seen[(int) $at], $seen[(int) $at + $step])) {
                [$wanted[(int) $at], $wanted[(int) $at + $step]] = [$seen[(int) $at + $step], $seen[(int) $at]];
                break;
            }
        }

        try {
            $this->rules->reorder($wanted, $seen);
        } catch (Refused $refused) {
            $problems = new Problems;
            RuleForm::refused($refused->refusals(), $problems);

            return $this->list($problems, 422);
        }

        return redirect()->route('bank.rules')->with('bank_news', 'The rules are read in this order.');
    }

    private function list(Problems $problems, int $code = 200): Response
    {
        $rules = $this->rules->inOrder();

        return response()->view('bank.rules.index', [
            'rules' => $rules, 'problems' => $problems, 'chart' => ExpenseChoices::chart(),
            'contacts' => Contact::query()->whereIn('id', $rules->pluck('contact_id')->filter()->unique()->values()->all())->get()->keyBy('id'),
        ], $code);
    }

    private function page(RuleForm $form, ?BankRule $rule, ?BankMatch $match, Problems $problems, int $code = 200): Response
    {
        $chart = ExpenseChoices::chart();

        return response()->view('bank.rules.form', [
            'form' => $form, 'rule' => $rule, 'place' => $rule === null ? null : $this->place($rule), 'match' => $match, 'problems' => $problems, 'chart' => $chart,
            'line' => $match === null ? null : BankLine::query()->find($match->lines()->whereNotNull('bank_line_id')->value('bank_line_id')),
            'moneyAccounts' => ExpenseChoices::moneyAccounts($chart), 'lineAccounts' => ExpenseChoices::lineAccounts($chart),
            'vendors' => ExpenseChoices::vendors($form->vendor),
        ], $code);
    }

    private function ask(BankRule $rule): Response
    {
        $chart = ExpenseChoices::chart();
        $place = $this->place($rule);
        $suggests = RuleWords::suggests($rule, $chart, Contact::query()->whereKey($rule->contact_id)->get()->keyBy('id'));

        return response()->view('invoicing.settle.confirm', [
            'title' => "Remove rule {$place}?", 'eyebrow' => 'Rules',
            'facts' => [
                ['When the bank writes', BankPages::shown($rule->text), null],
                ['On', RuleWords::on($rule, $chart), null],
                ['Suggests', "{$suggests['name']}. {$suggests['words']}", null],
            ],
            'points' => ['What it suggested and you recorded stays as it is.', 'The rules after it move up one place.', 'A rule removed is not brought back. To have it again, make a new one.'],
            'posts' => null, 'postsTitle' => '', 'postsNote' => null,
            'action' => route('bank.rules.update', $rule), 'hidden' => ['action' => 'remove'],
            'button' => 'Remove the rule', 'back' => 'Back, nothing removed',
        ]);
    }

    private function remove(BankRule $rule): RedirectResponse
    {
        $place = $this->place($rule);
        $this->rules->remove($rule);

        return redirect()->route('bank.rules')->with(BankNews::KEY, BankNews::of('success', "Rule {$place} is removed.", ['It suggests nothing more. What was recorded stays.']));
    }

    private function removedAlready(): RedirectResponse
    {
        return redirect()->route('bank.rules')->with('bank_news', 'That rule was removed already.');
    }

    /** Its place in the order, from 1. */
    private function place(BankRule $rule): int
    {
        return (int) $this->rules->inOrder()->search(static fn (BankRule $one): bool => $one->id === $rule->id) + 1;
    }
}
