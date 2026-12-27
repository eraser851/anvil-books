<?php

namespace App\Http\Controllers\Banking;

use App\Banking\AccountLines;
use App\Banking\BankLineReading;
use App\Banking\BankMatches;
use App\Banking\BankMatchReading;
use App\Banking\BankRules;
use App\Banking\BankStartReading;
use App\Banking\LinesToChoose;
use App\Banking\MoneyItem;
use App\Bills\PayablesSettings;
use App\Http\Banking\BankNews;
use App\Http\Banking\BankPages;
use App\Http\Banking\MatchForm;
use App\Http\Banking\ToMatch;
use App\Http\Books\Problems;
use App\Http\Controllers\Controller;
use App\Ledger\Dates;
use App\Ledger\Reasons;
use App\Ledger\Refusal;
use App\Ledger\Refused;
use App\Models\BankLine;
use App\Models\BankMatch;
use App\Models\BankMatchLine;
use App\Models\BankRule;
use App\Models\BankStart;
use App\Models\LedgerAccount;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Matching (mockups/books-0.9: match-confirm, match-by-hand, match-cent-off,
 * match-take-off): one suggestion confirmed, several confirmed after a
 * question, lines chosen by hand, a match's own page and taking it off. What
 * may be matched, and what is said when it may not, is App\Banking\BankMatches'.
 */
class MatchesController extends Controller
{
    /** How far from the bank's lines the books' are listed at first, and how much further each time more are asked for. */
    private const DAYS = 7;

    private const FURTHER = 60;

    public function __construct(
        private readonly BankMatches $matches,
        private readonly BankMatchReading $reading,
        private readonly BankStartReading $starts,
        private readonly BankLineReading $lines,
        private readonly LinesToChoose $choose,
        private readonly ToMatch $toMatch,
        private readonly PayablesSettings $payables,
    ) {}

    /** Choosing by hand: with ?line=12 (or 12,13) those of the bank's lines are chosen already. */
    public function create(Request $request, LedgerAccount $account): Response|RedirectResponse
    {
        $start = $this->starts->standing($account->id);

        if ($start === null) {
            return redirect()->route('bank');
        }

        $named = $request->query('line');
        $ids = is_string($named) ? array_values(array_filter(array_map(intval(...), array_slice(explode(',', $named), 0, 50)))) : [];
        $ids = $this->reading->unmatched($this->lines->counting($start), BankMatchReading::BANK_LINE)->whereIn('id', $ids)->pluck('id')->map(static fn (mixed $id): int => (int) $id)->all();

        return $this->byHand($account, $start, new MatchForm(array_fill_keys($ids, 0), [], '', MatchForm::fromInput([])->key), null, new Problems);
    }

    /** A suggestion confirmed, or lines chosen by hand; "Update the sums" and "Show earlier and later lines" only draw the page again. */
    public function store(Request $request, LedgerAccount $account): Response|RedirectResponse
    {
        $start = $this->starts->standing($account->id);

        if ($start === null) {
            return redirect()->route('bank');
        }

        $form = MatchForm::fromRequest($request);
        $dates = self::datesOf($request);
        $problems = new Problems;

        if ($request->input('action') === 'further') {
            return $this->byHand($account, $start, $form, [Dates::addDays($dates[0] ?? Dates::plain($start->start_date), -self::FURTHER), Dates::addDays($dates[1] ?? Dates::plain($start->start_date), self::FURTHER)], $problems);
        }

        if ($request->input('action') !== 'match') {
            return $this->byHand($account, $start, $form, $dates, $problems);
        }

        try {
            $match = $this->matches->make($form->fields($account->id), $form->key);
        } catch (Refused $refused) {
            foreach ($refused->refusals() as $refusal) {
                $problems->add($refusal->sentence, in_array($refusal->reason, [Reasons::GROUP_WITHOUT_A_REASON, Reasons::TOO_LONG], true) ? 'h-reason' : null);
            }

            return $this->byHand($account, $start, $form, $dates, $problems, 422);
        }

        [$bank, $books] = $this->sides($match);
        $what = $bank === [] ? 'These lines in the books are matched to each other.' : ucfirst(implode(' and ', array_map(BankNews::line(...), $bank))).(count($bank) === 1 ? ' is ' : ' are ').self::named($books).'.';
        $news = $match->wasRecentlyCreated
            ? BankNews::of('success', 'Matched.', [$what], [], ['text' => 'See the match', 'href' => route('bank.matches.show', $match)])
            : BankNews::of('info', 'This form was sent already.', ['The match was made once.'], [], ['text' => 'See the match', 'href' => route('bank.matches.show', $match)]);

        return redirect()->route('bank.account', $account)->with(BankNews::KEY, $news);
    }

    /** "Confirm these 9 matches?": all of them to look at, each with a tick. */
    public function question(LedgerAccount $account, ToMatch $toMatch): Response|RedirectResponse
    {
        return $this->starts->standing($account->id) === null ? redirect()->route('bank') : $this->ask($account, $toMatch, new Problems);
    }

    public function confirm(Request $request, LedgerAccount $account, ToMatch $toMatch): Response|RedirectResponse
    {
        $forms = [];

        foreach (is_array($request->input('pair')) ? $request->input('pair') : [] as $pair) {
            if (is_array($pair) && ($pair['on'] ?? null) === '1') {
                $form = MatchForm::fromInput($pair);
                $forms[] = ['fields' => $form->fields($account->id), 'request_key' => $form->key];
            }
        }

        if ($forms === []) {
            return $this->starts->standing($account->id) === null
                ? redirect()->route('bank')
                : $this->ask($account, $toMatch, (new Problems)->add('Tick the matches to confirm, or go back.', 'c-on-0'), 422);
        }

        $made = $again = 0;
        $not = [];

        foreach ($this->matches->confirm($forms) as $index => $one) {
            if ($one->match === null) {
                $line = BankLine::query()->find($forms[$index]['fields']['bank_lines'][0]['id'] ?? 0);
                $not[] = [$line === null || $line->account_id !== $account->id ? 'Not matched:' : 'Not matched: '.BankNews::line($line).'.', implode(' ', array_map(static fn (Refusal $refusal): string => $refusal->sentence, $one->refused?->refusals() ?? []))];
            } else {
                $one->match->wasRecentlyCreated ? $made++ : $again++;
            }
        }

        $matched = $made + $again;
        $title = match (true) {
            $matched === 0 => 'None of these is matched.',
            $not !== [] => "{$matched} of the ".count($forms).' matches '.($matched === 1 ? 'is' : 'are').' made. '.count($not).' '.(count($not) === 1 ? 'was' : 'were').' not.',
            $made === 0 => 'This form was sent already.',
            default => ucfirst(ToMatch::number($matched)).($matched === 1 ? ' match is made.' : ' matches are made.'),
        };

        return redirect()->route('bank.account', $account)->with(BankNews::KEY, BankNews::of(
            $not !== [] ? 'warning' : ($made === 0 ? 'info' : 'success'), $title,
            $matched === 0 ? [] : [$made === 0 ? 'Each match was made once.' : 'Nothing was posted. They are under Matched, where each can be taken off.'], $not,
        ));
    }

    /** A match's own page: both sides, how it came to be, and what became of it. */
    public function show(BankMatch $match, BankRules $rules): Response
    {
        return response()->view('bank.match.show', $this->about($match, $rules) + ['stays' => $match->removal === null ? $this->matches->whyItStays($match) : []]);
    }

    /** The question, or what stands in the way. One off already goes to its page. */
    public function takeOffForm(BankMatch $match, BankRules $rules): Response|RedirectResponse
    {
        return $match->removal()->exists() ? redirect()->route('bank.matches.show', $match) : $this->takeOffPage($match, $rules, '', new Problems);
    }

    public function takeOff(Request $request, BankMatch $match, BankRules $rules): Response|RedirectResponse
    {
        $reason = is_string($request->input('reason')) ? trim($request->input('reason')) : '';
        $again = $match->removal()->exists();

        try {
            $this->matches->takeOff($match, $reason);
        } catch (Refused $refused) {
            $problems = new Problems;
            // What stands in the way is on the page already; then a missing reason is not worth saying.
            $stays = $this->matches->whyItStays($match);

            foreach ($stays === [] ? $refused->refusals() : $stays as $refusal) {
                $problems->add($refusal->sentence, in_array($refusal->reason, [Reasons::REASON_REQUIRED, Reasons::TOO_LONG], true) ? 'u-reason' : null);
            }

            return $this->takeOffPage($match, $rules, $reason, $problems, 422);
        }

        [$bank, $books] = $this->sides($match);
        $words = $bank === []
            ? ['The lines in the books are unmatched again.']
            : [ucfirst(implode(' and ', array_map(BankNews::line(...), $bank))).(count($bank) === 1 ? ' is' : ' are').' to match again.', ucfirst(self::named($books)).(count($books) === 1 ? ' is' : ' are').' still in the books.'];

        return redirect()->route('bank.account', $match->account_id)->with(BankNews::KEY, $again
            ? BankNews::of('info', 'This match was taken off already.', ['Nothing changed.'])
            : BankNews::of('success', 'The match is taken off.', $words));
    }

    private function takeOffPage(BankMatch $match, BankRules $rules, string $reason, Problems $problems, int $code = 200): Response
    {
        $stays = $this->matches->whyItStays($match);

        if (! $problems->any()) {
            array_map(static fn (Refusal $refusal): Problems => $problems->add($refusal->sentence), $stays);
        }

        return response()->view('bank.match.take-off', $this->about($match, $rules) + ['reason' => $reason, 'problems' => $problems, 'stays' => $stays !== []], $code);
    }

    /** @return array<string, mixed> what both pages of a match say of it */
    private function about(BankMatch $match, BankRules $rules): array
    {
        $match->load(['account', 'removal']);
        [$bank, $books] = $this->sides($match);
        $place = $match->rule_id === null ? false : $rules->inOrder()->search(static fn (BankRule $rule): bool => $rule->id === $match->rule_id);

        return [
            'match' => $match, 'account' => $match->account, 'bank' => $bank, 'books' => $books,
            'names' => BankPages::names([$match->matched_by, $match->removal?->removed_by]),
            // The rule's place now; one removed since has none.
            'rule' => $match->rule_id === null ? null : ($place === false ? 'A rule removed since' : 'Rule '.($place + 1)),
        ];
    }

    /** @return array{0: list<BankLine>, 1: list<array{name: string, url: string|null, words: string, date: string, amount: int}>} */
    private function sides(BankMatch $match): array
    {
        return [
            array_values($match->lines()->with('bankLine')->get()->map(static fn (BankMatchLine $line): ?BankLine => $line->bankLine)->filter()->all()),
            BankPages::inTheBooks(app(AccountLines::class)->booksOf([$match->id])[$match->id] ?? []),
        ];
    }

    /** @param  list<array{name: string}>  $books */
    private static function named(array $books): string
    {
        $names = array_column($books, 'name');
        $last = array_pop($names);

        return ($names === [] ? '' : implode(', ', $names).' and ').($last ?? 'other lines of the bank');
    }

    private function ask(LedgerAccount $account, ToMatch $toMatch, Problems $problems, int $code = 200): Response|RedirectResponse
    {
        $all = $toMatch->together($account);

        return $all['pairs'] === []
            ? redirect()->route('bank.account', $account)->with('bank_news', 'There is nothing left to confirm together.')
            : response()->view('bank.match.together', ['account' => $account, 'problems' => $problems, ...$all], $code);
    }

    /**
     * @param  array{0: string, 1: string}|null  $dates  the days listed; near the chosen lines when none are given
     */
    private function byHand(LedgerAccount $account, BankStart $start, MatchForm $form, ?array $dates, Problems $problems, int $code = 200): Response
    {
        $dates ??= $this->near($start, array_keys($form->bank));
        $bank = $this->choose->bank($start, $dates[0], $dates[1], array_keys($form->bank));
        $books = $this->choose->books($start, $dates[0], $dates[1], $form->ids('l'), $form->ids('s'));
        $chosen = array_values(array_filter($bank['rows'], static fn (BankLine $line): bool => array_key_exists($line->id, $form->bank)));
        $only = count($chosen) === 1 ? $chosen[0] : null;

        return response()->view('bank.match.by-hand', [
            'account' => $account, 'form' => $form, 'problems' => $problems, 'dates' => $dates, 'bank' => $bank, 'books' => $books,
            'named' => BankPages::inTheBooks($books['rows']),
            // Each line is given with its attempt as it is now: what was sent is judged by the service, not here.
            'attempts' => $this->reading->attempts(array_map(static fn (BankLine $line): int => $line->id, $bank['rows'])),
            'only' => $only,
            'openBills' => $only === null ? null : $this->toMatch->openBillsOf([['line' => $only]])[$only->id] ?? null,
            'withBills' => $this->payables->startDate() !== null,
            'sums' => [
                'bank' => array_map(static fn (BankLine $line): int => $line->amount_minor, $chosen),
                'books' => array_values(array_map(static fn (MoneyItem $item): int => $item->amountMinor, array_filter($books['rows'], $form->has(...)))),
            ],
        ], $code);
    }

    /**
     * The days around the chosen bank lines, or around every line to match when none is chosen.
     *
     * @param  list<int>  $ids
     * @return array{0: string, 1: string}
     */
    private function near(BankStart $start, array $ids): array
    {
        $lines = $this->reading->unmatched($this->lines->counting($start), BankMatchReading::BANK_LINE);
        $of = $ids === [] ? $lines : $lines->whereIn('id', $ids);
        [$first, $last] = [(clone $of)->min('line_date') ?? $start->start_date, (clone $of)->max('line_date') ?? $start->start_date];

        return [Dates::addDays(Dates::plain((string) $first), -self::DAYS), Dates::addDays(Dates::plain((string) $last), self::DAYS)];
    }

    /** @return array{0: string, 1: string}|null the days the form listed */
    private static function datesOf(Request $request): ?array
    {
        [$from, $to] = [$request->input('from'), $request->input('to')];

        return is_string($from) && is_string($to) && Dates::isDate($from) && Dates::isDate($to) && $from <= $to ? [$from, $to] : null;
    }
}
