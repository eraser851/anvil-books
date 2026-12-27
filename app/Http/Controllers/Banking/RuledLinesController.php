<?php

namespace App\Http\Controllers\Banking;

use App\Banking\AccountLines;
use App\Banking\BankRecordings;
use App\Banking\BankRules;
use App\Banking\BankRuleSuggestions;
use App\Banking\BankStartReading;
use App\Banking\BankSuggestions;
use App\Banking\RecordAs;
use App\Banking\SuggestedRecording;
use App\Http\Banking\BankNews;
use App\Http\Banking\BankPages;
use App\Http\Banking\RecordForm;
use App\Http\Banking\RecordWords;
use App\Http\Banking\ToMatch;
use App\Http\Books\Problems;
use App\Http\Controllers\Controller;
use App\Http\Expenses\ExpenseChoices;
use App\Http\Sales\Settling;
use App\Ledger\Refusal;
use App\Models\BankLine;
use App\Models\BankMatch;
use App\Models\Contact;
use App\Models\LedgerAccount;
use App\Models\LedgerEntry;
use App\Models\LedgerLine;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * "Record these 4" (mockups/books-0.9: rule-record, rule-recorded,
 * rule-recorded-part): what the rules suggest for an account's lines, all to
 * look at with a tick each, then recorded one after the other by
 * App\Banking\BankRecordings::recordEach(), each with its own key. The
 * question reads the lines again, so one that agrees with something recorded
 * since the list was shown is not in it.
 */
class RuledLinesController extends Controller
{
    public function __construct(
        private readonly BankSuggestions $suggestions,
        private readonly BankRuleSuggestions $rules,
        private readonly BankRecordings $recordings,
        private readonly BankStartReading $starts,
        private readonly ToMatch $toMatch,
    ) {}

    /** The question; ?seen= is how many the list offered, so that fewer are not passed over in silence. */
    public function question(Request $request, LedgerAccount $account): Response|RedirectResponse
    {
        $seen = $request->query('seen');

        return $this->ask($account, new Problems, is_string($seen) && ctype_digit($seen) ? (int) $seen : 0);
    }

    public function store(Request $request, LedgerAccount $account): Response|RedirectResponse
    {
        [$forms, $lines, $not] = $this->ticked($request, $account);

        if ($forms === [] && $not === []) {
            return $this->ask($account, (new Problems)->add('Tick what to record, or go back.', 'c-on-0'), 0, 422);
        }

        $made = [];
        $again = 0;

        foreach ($this->recordings->recordEach($forms) as $index => $one) {
            if ($one->match === null) {
                $not[] = [self::notRecorded($lines[$index]), implode(' ', array_map(static fn (Refusal $refusal): string => $refusal->sentence, $one->refused?->refusals() ?? [])).' Nothing was recorded for it.'];
            } else {
                $made[] = $one->match;
                $again += $one->match->wasRecentlyCreated ? 0 : 1;
            }
        }

        return redirect()->route('bank.account', $account)->with(BankNews::KEY, self::news($made, $again, $not, array_values(array_unique(array_column($forms, 'kind')))));
    }

    /**
     * What was ticked, each form read as "Record as" reads its own; its types are looked at here, since recordEach() takes them as they are.
     *
     * @return array{0: array<int, array{bank_line: int, kind: string, fields: array<string, mixed>, attempt: int, rule: int|null}>, 1: array<int, BankLine>, 2: list<array{0: string, 1: string}>}
     */
    private function ticked(Request $request, LedgerAccount $account): array
    {
        [$forms, $lines, $not] = [[], [], []];

        foreach (array_slice(array_values(is_array($request->input('row')) ? $request->input('row') : []), 0, ToMatch::TOGETHER) as $index => $row) {
            if (! is_array($row) || ($row['on'] ?? null) !== '1') {
                continue;
            }

            parse_str(is_string($row['form'] ?? null) ? $row['form'] : '', $input);
            $kind = is_string($input['kind'] ?? null) && in_array($input['kind'], BankRules::KINDS, true) ? RecordAs::from($input['kind']) : null;
            $line = is_string($input['line'] ?? null) && ctype_digit($input['line']) ? BankLine::query()->where('account_id', $account->id)->find((int) $input['line']) : null;

            if ($kind === null || $line === null || ! $kind->fits($line->amount_minor)) {
                $not[] = ['Not recorded:', 'one of the lines ticked could not be read. Look at the list again.'];

                continue;
            }

            $form = RecordForm::read($line, $account, $kind, $input);
            $problems = new Problems;
            $fields = $form->fields($problems);

            if ($problems->any()) {
                $not[] = [self::notRecorded($line), implode(' ', array_column($problems->summary(), 'text')).' Nothing was recorded for it.'];
            } else {
                $forms[$index] = ['bank_line' => $line->id, 'kind' => $kind->value, 'fields' => $fields, 'attempt' => $form->attempt, 'rule' => $form->rule];
                $lines[$index] = $line;
            }
        }

        return [$forms, $lines, $not];
    }

    private function ask(LedgerAccount $account, Problems $problems, int $seen, int $code = 200): Response|RedirectResponse
    {
        if ($this->starts->standing($account->id) === null) {
            return redirect()->route('bank');
        }

        $all = array_values(array_filter($this->rules->read($this->suggestions->read($account->id))->lines, static fn (SuggestedRecording $says): bool => $says->refusals === []));
        $some = array_slice($all, 0, ToMatch::TOGETHER);

        if ($some === []) {
            return redirect()->route('bank.account', $account)->with('bank_news', 'There is nothing left to record as the rules suggest.');
        }

        $lines = BankLine::query()->whereIn('id', array_column($some, 'bankLineId'))->get()->keyBy('id');
        $chart = ExpenseChoices::chart();
        $contacts = Contact::query()->whereIn('id', array_filter(array_map(static fn (SuggestedRecording $says): ?int => $says->fields['contact_id'] ?? null, $some)))->pluck('name', 'id');
        $rows = array_map(static function (SuggestedRecording $says) use ($lines, $account): array {
            $line = $lines[$says->bankLineId];
            $form = RecordForm::start($line, $account, $says->kind, $says->attempt, $says->ruleId, $says->fields);
            $transfer = $says->kind === RecordAs::Transfer;

            return [
                'line' => $line, 'kind' => $says->kind, 'place' => $says->place, 'contact' => $says->fields['contact_id'] ?? null, 'memo' => $form->hidden()['memo'],
                'account' => $transfer ? $says->fields[$line->amount_minor < 0 ? 'to_account_id' : 'from_account_id'] : $says->fields['lines'][0]['account_id'],
                'form' => http_build_query(['line' => $line->id, 'kind' => $says->kind->value] + $form->hidden()),
            ];
        }, $some);
        $total = array_sum(array_map(static fn (array $row): int => $row['line']->amount_minor, $rows));

        $openBills = $this->toMatch->openBillsOf(array_map(static fn (SuggestedRecording $says): array => ['line' => $lines[$says->bankLineId], 'says' => $says], $some));

        return response()->view('bank.record.together', [
            // Said once for each vendor and what it is owed, however many lines are to it.
            'openBills' => array_values(array_column(array_filter($openBills), null, 'title')),
            'account' => $account, 'problems' => $problems, 'rows' => $rows, 'count' => count($all), 'fewer' => max(0, $seen - count($some)),
            'chart' => $chart, 'contacts' => $contacts, 'total' => $total, 'what' => self::what(array_column($rows, 'kind'), count($rows)),
            // Each entry has two lines: the bank's account, and the one its rule names. The bank's are added up here.
            'posts' => [
                ...array_map(static fn (array $row): array => Settling::line($row['account'], $row['contact'], -$row['line']->amount_minor), $rows),
                Settling::line($account->id, null, $total),
            ],
        ], $code);
    }

    /**
     * "expenses", "vendor refunds"; "lines" when they are not all of one kind.
     *
     * @param  list<RecordAs>  $kinds
     */
    private static function what(array $kinds, int $count): string
    {
        $one = count(array_unique(array_column($kinds, 'value'))) === 1 ? RecordWords::noun($kinds[0]) : 'line';

        return $count === 1 ? $one : "{$one}s";
    }

    private static function notRecorded(BankLine $line): string
    {
        return 'Not recorded: '.BankNews::line($line).'.';
    }

    /**
     * @param  list<BankMatch>  $made
     * @param  list<array{0: string, 1: string}>  $not
     * @param  list<string>  $kinds
     * @return array<string, mixed>
     */
    private static function news(array $made, int $again, array $not, array $kinds): array
    {
        [$done, $all] = [count($made), count($made) + count($not)];
        $what = self::what(array_map(RecordAs::from(...), $kinds), $all === 1 ? 1 : 2);

        if ($done === 0) {
            return BankNews::of('warning', $all === 1 ? 'It was not recorded.' : 'None of these was recorded.', [], $not);
        }

        $books = app(AccountLines::class)->booksOf(array_column($made, 'id'));
        $names = array_map(static fn (BankMatch $match): string => BankPages::inTheBooks($books[$match->id] ?? [])[0]['name'] ?? '', $made);
        $numbers = LedgerEntry::query()->whereIn('id', LedgerLine::query()->whereIn('id', self::moneyLines($made))->select('entry_id'))->orderBy('id')->pluck('number')->all();
        $last = array_pop($names);
        $words = [($names === [] ? '' : implode(', ', $names).' and ')."{$last}, posted as ".(count($numbers) === 1 ? $numbers[0] : "{$numbers[0]} to {$numbers[count($numbers) - 1]}").'.'];

        return match (true) {
            $not !== [] => BankNews::of('warning', "{$done} of the {$all} {$what} ".($done === 1 ? 'is' : 'are').' recorded. '.count($not).' '.(count($not) === 1 ? 'was' : 'were').' not.', $words, $not),
            $again === $done => BankNews::of('info', 'This form was sent already.', ['Each was recorded once.']),
            default => BankNews::of('success', $done === 1 ? 'One '.self::what(array_map(RecordAs::from(...), $kinds), 1).' is recorded and matched.' : "{$done} {$what} are recorded and matched.", $words),
        };
    }

    /**
     * @param  list<BankMatch>  $made
     * @return list<int>
     */
    private static function moneyLines(array $made): array
    {
        return array_merge(...array_map(static fn (BankMatch $match): array => $match->lines()->whereNotNull('ledger_line_id')->pluck('ledger_line_id')->all(), $made));
    }
}
