<?php

namespace App\Http\Banking;

use Anvil\Core\Clock;
use App\Banking\AccountLines;
use App\Banking\BankRuleSuggestions;
use App\Banking\BankSuggestions;
use App\Banking\LinesToChoose;
use App\Banking\MoneyItem;
use App\Banking\RecordAs;
use App\Banking\SuggestedLine;
use App\Banking\SuggestedMatch;
use App\Banking\SuggestedRecording;
use App\Banking\SuggestionReason;
use App\Bills\OpenBillNotices;
use App\Bills\OpenBills;
use App\Http\Bills\OpenBillWords;
use App\Http\Books\Figures;
use App\Http\Sales\Settling;
use App\Ledger\Dates;
use App\Models\BankLine;
use App\Models\BankMatch;
use App\Models\BankMatchLine;
use App\Models\LedgerAccount;
use Illuminate\Support\HtmlString;

/**
 * An account's lines to match with what Books proposes for each, put in the
 * panels its page has (mockups/books-0.9: match, match-two-possible and
 * bank-no-suggestion): more than one possible, no suggestion, suggested, and
 * what a rule suggests. The answers are App\Banking\BankSuggestions' and
 * BankRuleSuggestions'; what is here is where each stands, and its words.
 *
 * A page holds AccountLines::PER_PAGE bank lines, the oldest first, whatever
 * panels they fall in. A group is drawn once, at its first line on the page.
 *
 * @phpstan-type BooksRow array{name: string, url: string|null, words: string, date: string, amount: int}
 */
final class ToMatch
{
    /** The most matches one "Confirm these" and recordings one "Record these" hold: a form PHP reads whole (max_input_vars). */
    public const TOGETHER = 100;

    public function __construct(
        private readonly BankSuggestions $suggestions,
        private readonly BankRuleSuggestions $rules,
        private readonly LinesToChoose $lines,
        private readonly OpenBillNotices $openBills,
    ) {}

    /**
     * @return array{
     *     possible: list<array{line: BankLine, attempt: int, more: bool, answers: list<array<string, mixed>>}>,
     *     alike: list<array<string, mixed>>,
     *     none: list<array{line: BankLine, attempt: int, tooMany: bool, openBills: array{title: string, words: HtmlString}|null}>,
     *     suggested: list<array<string, mixed>>,
     *     ruled: list<array{line: BankLine, says: SuggestedRecording, openBills: array{title: string, words: HtmlString}|null}>,
     *     confirm: int, record: int, count: int, page: int, last_page: int, shown: int
     * }
     */
    public function read(LedgerAccount $account, int $page): array
    {
        $found = $this->suggestions->read($account->id);
        $ruled = $this->rules->read($found);
        $count = count($found->lines);
        $last = max(1, (int) ceil($count / AccountLines::PER_PAGE));
        $page = min(max(1, $page), $last);
        $rows = array_slice($found->lines, ($page - 1) * AccountLines::PER_PAGE, AccountLines::PER_PAGE);
        $said = array_column($ruled->lines, null, 'bankLineId');
        $attempts = array_column($found->lines, 'attempt', 'bankLineId');
        $answers = array_merge(...array_map(static fn (SuggestedLine $row): array => $row->answers, $rows));
        $bank = self::bankLines([...array_column($rows, 'bankLineId'), ...array_merge(...array_column($answers, 'bankLineIds'))]);
        $books = $this->lines->named(array_merge(...array_column($answers, 'ledgerLineIds')), array_merge(...array_column($answers, 'startItemIds')));
        $undone = self::undone(array_values(array_filter(array_column($rows, 'bankLineId'), static fn (int $id): bool => $attempts[$id] > 0)));
        $names = self::names($books);
        $draw = static function (SuggestedMatch $answer) use ($account, $attempts, $bank, $books, $names, $undone): array {
            $items = self::items($answer->ledgerLineIds, $answer->startItemIds, $books);

            return [
                'bank' => array_map(static fn (int $id): BankLine => $bank[$id], $answer->bankLineIds),
                'books' => array_map(static fn (MoneyItem $item): array => $names[MatchForm::token($item)], $items),
                'why' => self::why($answer, array_map(static fn (int $id): BankLine => $bank[$id], $answer->bankLineIds), $items, $undone[self::sides($answer->bankLineIds, $answer->ledgerLineIds, $answer->startItemIds)] ?? null),
                'form' => MatchForm::ofFields([
                    'account_id' => $account->id,
                    'bank_lines' => array_map(static fn (int $id): array => ['id' => $id, 'attempt' => $attempts[$id]], $answer->bankLineIds),
                    'ledger_lines' => $answer->ledgerLineIds, 'start_items' => $answer->startItemIds,
                ]),
            ];
        };
        $page = ['possible' => [], 'alike' => [], 'none' => [], 'suggested' => [], 'ruled' => [], 'page' => $page];
        $drawn = [];

        foreach ($rows as $row) {
            $line = $bank[$row->bankLineId];

            if ($row->answers === []) {
                isset($said[$line->id])
                    ? $page['ruled'][] = ['line' => $line, 'says' => $said[$line->id]]
                    : $page['none'][] = ['line' => $line, 'attempt' => $row->attempt, 'tooMany' => $row->tooManyToTry];
            } elseif (count($row->answers) === 1 && $row->answers[0]->only) {
                if (! in_array($row->answers[0], $drawn, true)) {
                    $drawn[] = $row->answers[0];
                    $page['suggested'][] = $draw($row->answers[0]);
                }
            } else {
                $each = [];

                foreach ($row->answers as $answer) {
                    if ($answer->reason !== SuggestionReason::Alike) {
                        $each[] = $draw($answer);
                    } elseif (! in_array($answer, $drawn, true)) {
                        $drawn[] = $answer;
                        $page['alike'][] = $draw($answer);
                    }
                }

                $page['possible'][] = ['line' => $line, 'attempt' => $row->attempt, 'more' => $row->more, 'answers' => $each];
            }
        }

        $notices = $this->openBillsOf([...$page['none'], ...$page['ruled']]);

        foreach (['none', 'ruled'] as $panel) {
            $page[$panel] = array_map(static fn (array $row): array => $row + ['openBills' => $notices[$row['line']->id] ?? null], $page[$panel]);
        }

        return [...$page, 'confirm' => count($found->toConfirm()), 'record' => count($ruled->toRecord()), 'count' => $count, 'last_page' => $last, 'shown' => count($rows)];
    }

    /**
     * The notice that a line of money out may have paid a bill (mockups/books-0.11, BM311): where nothing is suggested,
     * and where a rule suggests an expense, whose own vendor then decides.
     *
     * @param  list<array{line: BankLine, says?: SuggestedRecording}>  $rows
     * @return array<int, array{title: string, words: HtmlString}|null> by the line's id
     */
    public function openBillsOf(array $rows): array
    {
        $lines = [];

        foreach ($rows as $row) {
            $says = $row['says'] ?? null;

            if ($row['line']->amount_minor < 0 && ($says === null || $says->kind === RecordAs::Expense)) {
                $lines[$row['line']->id] = ['words' => (string) $row['line']->description, 'date' => Dates::plain($row['line']->line_date), 'vendor' => $says?->fields['contact_id'] ?? null];
            }
        }

        return array_map(static fn (?OpenBills $open): ?array => $open === null ? null : OpenBillWords::notice($open->atTheBank()), $this->openBills->ofEach($lines));
    }

    /**
     * "Confirm these 9": the matches that may be confirmed together, the first TOGETHER of them, with both sides to look at.
     *
     * @return array{pairs: list<array{form: MatchForm, bank: list<BankLine>, books: list<BooksRow>}>, count: int}
     */
    public function together(LedgerAccount $account): array
    {
        $all = $this->suggestions->read($account->id)->toConfirm();
        $some = array_slice($all, 0, self::TOGETHER);
        $bank = self::bankLines(array_merge(...array_map(static fn (array $one): array => array_column($one['bank_lines'], 'id'), $some)));
        $books = $this->lines->named(array_merge(...array_column($some, 'ledger_lines')), array_merge(...array_column($some, 'start_items')));

        $names = self::names($books);

        return [
            'pairs' => array_map(static fn (array $one): array => [
                'form' => MatchForm::ofFields($one),
                'bank' => array_map(static fn (array $line): BankLine => $bank[$line['id']], $one['bank_lines']),
                'books' => array_map(static fn (MoneyItem $item): array => $names[MatchForm::token($item)], self::items($one['ledger_lines'], $one['start_items'], $books)),
            ], $some),
            'count' => count($all),
        ];
    }

    /**
     * @param  list<int>  $ids
     * @return array<int, BankLine>
     */
    public static function bankLines(array $ids): array
    {
        $lines = [];

        foreach (array_chunk(array_values(array_unique($ids)), 500) as $some) {
            $lines += BankLine::query()->whereIn('id', $some)->get()->keyBy('id')->all();
        }

        return $lines;
    }

    /**
     * What an answer names in the books, in date order.
     *
     * @param  list<int>  $lines
     * @param  list<int>  $startItems
     * @param  array{lines: array<int, MoneyItem>, items: array<int, MoneyItem>}  $books
     * @return list<MoneyItem>
     */
    private static function items(array $lines, array $startItems, array $books): array
    {
        $items = [...array_map(static fn (int $id): MoneyItem => $books['lines'][$id], $lines), ...array_map(static fn (int $id): MoneyItem => $books['items'][$id], $startItems)];
        usort($items, static fn (MoneyItem $a, MoneyItem $b): int => strcmp($a->date, $b->date));

        return $items;
    }

    /**
     * What each is called and where it opens, all asked for at once.
     *
     * @param  array{lines: array<int, MoneyItem>, items: array<int, MoneyItem>}  $books
     * @return array<string, BooksRow> by its token (MatchForm::token())
     */
    private static function names(array $books): array
    {
        $items = [...array_values($books['lines']), ...array_values($books['items'])];

        return array_combine(array_map(MatchForm::token(...), $items), BankPages::inTheBooks($items));
    }

    /**
     * Why it is said, in words (App\Banking\SuggestionReason), and that the same match was taken off before.
     *
     * @param  list<BankLine>  $bank
     * @param  list<MoneyItem>  $items
     * @param  array{on: string, reason: string|null}|null  $undone
     */
    private static function why(SuggestedMatch $answer, array $bank, array $items, ?array $undone): string
    {
        $apart = self::apart($bank, $items);
        $start = array_filter($items, static fn (MoneyItem $item): bool => $item->isStartItem()) !== [] ? ' '.(count($items) === 1 ? 'It was' : 'One of them was').' outstanding at the bank start.' : '';
        $count = self::number(max(count($bank), count($items)));

        $why = match ($answer->reason) {
            SuggestionReason::Amount => "Same amount, {$apart}.",
            SuggestionReason::CheckNumber => "Same amount and same check number, {$apart}.",
            SuggestionReason::DayPayments => sprintf('%s payments received on %s add up to the bank\'s line, %s. They are all of that day\'s.', ucfirst($count), Dates::words($items[0]->date), $apart),
            SuggestionReason::Group => count($bank) > 1 ? "These {$count} lines add up to it, {$apart}. No other lines do." : "These {$count} add up to the bank's line, {$apart}. No others do.",
            SuggestionReason::Alike => sprintf('Whichever way they are paired, the sums agree: %s on each side.', Settling::plain(array_sum(array_column($bank, 'amount_minor')))),
        };

        return $why.$start.($undone === null ? '' : sprintf(' The same match was taken off on %s%s', Dates::words($undone['on']), $undone['reason'] === null ? '.' : ": \"{$undone['reason']}\"."));
    }

    /**
     * How far the two sides' dates are from each other: "same day", "1 day apart", "up to 3 days apart".
     *
     * @param  list<BankLine>  $bank
     * @param  list<MoneyItem>  $items
     */
    private static function apart(array $bank, array $items): string
    {
        $days = [];

        foreach ($bank as $line) {
            foreach ($items as $item) {
                $days[] = (int) abs(Dates::parse(Dates::plain($line->line_date))->diffInDays(Dates::parse($item->date)));
            }
        }

        $most = max($days);

        return $most === 0 ? 'same day' : (min($days) === $most ? '' : 'up to ').Figures::count($most, 'day', 'days').' apart';
    }

    /** "two" to "nine", then figures. */
    public static function number(int $count): string
    {
        return ['no', 'one', 'two', 'three', 'four', 'five', 'six', 'seven', 'eight', 'nine'][$count] ?? number_format($count);
    }

    /**
     * The matches of these lines that were taken off, by what they were made of: a suggestion of the same two sides says so.
     *
     * @param  list<int>  $bankLines
     * @return array<string, array{on: string, reason: string|null}>
     */
    private static function undone(array $bankLines): array
    {
        $undone = [];
        $matches = $bankLines === [] ? [] : BankMatch::query()->with(['lines', 'removal'])->whereHas('removal')
            ->whereHas('lines', static fn ($query) => $query->whereIn('bank_line_id', $bankLines))->orderBy('id')->get();

        foreach ($matches as $match) {
            $ids = static fn (string $column): array => array_values($match->lines->map(static fn (BankMatchLine $line): ?int => $line->{$column})->filter()->all());
            $undone[self::sides($ids('bank_line_id'), $ids('ledger_line_id'), $ids('start_item_id'))] = ['on' => Clock::local($match->removal->removed_at)->format('Y-m-d'), 'reason' => $match->removal->reason];
        }

        return $undone;
    }

    /**
     * @param  list<int>  $bank
     * @param  list<int>  $lines
     * @param  list<int>  $items
     */
    private static function sides(array $bank, array $lines, array $items): string
    {
        return implode('|', array_map(static function (array $ids): string {
            sort($ids);

            return implode(',', $ids);
        }, [$bank, $lines, $items]));
    }
}
