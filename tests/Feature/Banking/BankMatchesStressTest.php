<?php

namespace Tests\Feature\Banking;

use App\Banking\BankMatches;
use App\Banking\BankSuggestions;
use App\Ledger\Refused;
use App\Models\BankLine;
use App\Models\BankMatch;
use App\Models\BankMatchRemoval;
use App\Models\BankStartItem;
use App\Models\LedgerLine;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Random\Engine\Mt19937;
use Random\Randomizer;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\MatchesBankLines;
use Tests\TestCase;

/**
 * Matching with generated lines of few different amounts, so that much agrees
 * by chance. Whatever is tried, a match is made exactly when a plain reading of
 * the rules says it may be; each standing match has equal sides, and no line is
 * in two. And what is suggested is what trying every pair and every group of up
 * to four gives, and all of what may be confirmed together goes through.
 */
class BankMatchesStressTest extends TestCase
{
    use MatchesBankLines;
    use RunsOnEngines;

    private Randomizer $dice;

    /** @var list<BankLine> */
    private array $bank = [];

    /** @var list<LedgerLine|BankStartItem> what is open in the books */
    private array $books = [];

    /** @var array<string, string|null> a line of either side => its check number */
    private array $numbers = [];

    /** @return array<string, array{int}> */
    public static function seeds(): array
    {
        return ['1' => [1], '2' => [2], '3' => [3], '4' => [4], '5' => [5], '6' => [6]];
    }

    private function generate(int $seed): void
    {
        $this->dice = new Randomizer(new Mt19937($seed));
        $this->startExpenseBooks();
        $ticked = [$this->moneyLine('2027-04-27', -300), $this->moneyLine('2027-04-29', 200)];
        $this->books = $this->giveStart($this->startForm(['outstanding' => array_column($ticked, 'id')]))->items->all();
        $lines = [];

        for ($i = 0; $i < 14; $i++) {
            $amount = $this->amount();
            $number = $amount < 0 && $this->dice->getInt(0, 3) === 0 ? (string) $this->dice->getInt(1, 3) : null;
            $lines[] = [$this->day(), $amount, "LINE {$i}", $number];
        }

        // And two alike on each side, which nothing else agrees with.
        array_push($lines, ['2027-05-04', 1100, 'ALIKE'], ['2027-05-04', 1100, 'ALIKE']);
        array_push($this->books, $this->moneyLine('2027-05-05', 1100), $this->moneyLine('2027-05-05', 1100));
        $this->bank = $this->bankLines($lines);

        foreach ($this->bank as $line) {
            $this->numbers[self::called($line)] = $line->check_number;
        }

        for ($i = 0; $i < 14; $i++) {
            $amount = $this->amount();
            $number = $amount < 0 && $this->dice->getInt(0, 3) === 0 ? (string) $this->dice->getInt(1, 3) : null;
            $line = $number === null ? $this->moneyLine($this->day(), $amount) : LedgerLine::query()->where('line_no', 1)->where('entry_id', $this->recordExpense($this->expenseForm([
                'expense_date' => $this->day(), 'account_id' => $this->accountId('1010'), 'amount_minor' => -$amount, 'method' => 'check', 'reference' => $number,
            ]), "check {$i}")->entry_id)->sole();
            $this->books[] = $line;
            $this->numbers[self::called($line)] = $number;
        }
    }

    private function amount(): int
    {
        return $this->dice->getInt(1, 9) * ($this->dice->getInt(0, 2) === 0 ? 100 : -100);
    }

    private function day(): string
    {
        return Carbon::parse('2027-05-01')->addDays($this->dice->getInt(0, 9))->toDateString();
    }

    private static function called(BankLine|LedgerLine|BankStartItem $line): string
    {
        return class_basename($line).$line->id;
    }

    /**
     * @template T of BankLine|LedgerLine|BankStartItem
     *
     * @param  list<T>  $lines
     * @return list<T> none to three of them
     */
    private function some(array $lines, int $least): array
    {
        $many = $this->dice->getInt($least, 3);

        return $many === 0 ? [] : array_values(array_map(static fn (int $key) => $lines[$key], $this->dice->pickArrayKeys($lines, $many)));
    }

    #[DataProvider('seeds')]
    public function test_a_match_is_made_exactly_when_the_rules_say_so(int $seed): void
    {
        $this->generate($seed);
        $service = app(BankMatches::class);
        /** @var array<string, int> $held line => match, as the test keeps it */
        $held = [];
        $attempts = array_fill_keys(array_map(self::called(...), $this->bank), 0);
        $told = ['made' => 0, 'alone' => 0, 'refused' => 0, 'off' => 0];

        for ($step = 0; $step < 250; $step++) {
            if ($held !== [] && $this->dice->getInt(0, 11) === 0) {
                $match = array_values($held)[$this->dice->getInt(0, count($held) - 1)];
                $service->takeOff($match);

                foreach (array_keys($held, $match, true) as $name) {
                    unset($held[$name]);

                    if (isset($attempts[$name])) {
                        $attempts[$name]++;
                    }
                }

                $told['off']++;

                continue;
            }

            [$bank, $books] = [$this->some($this->bank, 0), $this->some($this->books, 0)];
            $reason = $this->dice->getInt(0, 2) > 0 ? 'Entered twice' : null;

            // Mostly one to one of the same amount, so that enough go through.
            if ($bank !== [] && $this->dice->getInt(0, 2) > 0) {
                $bank = [$bank[0]];
                $books = array_slice(array_values(array_filter($this->books, static fn ($line): bool => $line->amount_minor === $bank[0]->amount_minor)), 0, 2);
                $books = $books === [] ? [] : [$books[$this->dice->getInt(0, count($books) - 1)]];
            }

            // And lines in the books alone are often a pair that adds up to nothing.
            if ($bank === [] && $books !== [] && $this->dice->getInt(0, 1) === 0) {
                $books = [$books[0], ...array_slice(array_values(array_filter($this->books, static fn ($line): bool => $line->amount_minor === -$books[0]->amount_minor)), 0, 1)];
            }

            $form = ['reason' => $reason] + $this->matchForm($bank, $books);
            $stale = $bank !== [] && $this->dice->getInt(0, 9) === 0;

            if ($stale) {
                $form['bank_lines'][0]['attempt']++;
            }

            $names = array_map(self::called(...), [...$bank, ...$books]);
            $may = ! $stale && ($bank !== [] || (count($books) > 1 && $reason !== null)) && array_intersect($names, array_keys($held)) === []
                && array_sum(array_column($bank, 'amount_minor')) === array_sum(array_column($books, 'amount_minor'));

            foreach ($bank as $index => $line) {
                $this->assertSame($attempts[self::called($line)] + ($stale && $index === 0 ? 1 : 0), $form['bank_lines'][$index]['attempt'], 'the attempt counts the matches taken off');
            }

            try {
                $match = $this->makeMatch($form, "{$seed} {$step}");
                $this->assertTrue($may, "step {$step} should be refused");
                $held += array_fill_keys($names, $match->id);
                $told[$bank === [] ? 'alone' : 'made']++;
                $this->assertSame($bank === [] ? $reason : null, $match->reason);
            } catch (Refused $refused) {
                $this->assertFalse($may, "step {$step}: {$refused->getMessage()}");
                $told['refused']++;
            }
        }

        $this->assertGreaterThan(5, min($told['made'], $told['refused'], $told['off']), 'each happens');
        $this->assertGreaterThan(0, $told['alone'], 'and lines in the books alone');
        $this->assertTheRowsHold(count(array_unique($held)));
        $this->assertSame($told['off'], BankMatchRemoval::query()->count());
        $this->assertSame($told['made'] + $told['alone'], BankMatch::query()->count());
    }

    /** Read from the rows, by other queries than the service's and the check's; then by the check. */
    private function assertTheRowsHold(int $matches): void
    {
        $rows = DB::table('bank_match_lines')->whereNotIn('bank_match_id', DB::table('bank_match_removals')->pluck('bank_match_id'))->get();
        $this->assertCount($matches, $rows->groupBy('bank_match_id'));

        foreach ($rows->groupBy('bank_match_id') as $lines) {
            $this->assertSame((int) $lines->whereNotNull('bank_line_id')->sum('amount_minor'), (int) $lines->whereNull('bank_line_id')->sum('amount_minor'));
            $this->assertSame($lines->whereNotNull('bank_line_id')->isEmpty(), DB::table('bank_matches')->where('id', $lines[0]->bank_match_id)->value('reason') !== null, 'a reason goes with lines in the books alone');
        }

        foreach (['bank_line_id', 'ledger_line_id', 'start_item_id'] as $column) {
            $ids = $rows->whereNotNull($column)->pluck($column);
            $this->assertSame($ids->unique()->count(), $ids->count(), $column);
        }

        [$exit, $output] = $this->artisanRun('anvil:ledger:check');
        $this->assertSame(0, $exit, $output);
        $this->assertSame($matches > 0, str_contains($output, 'PASS: '.$matches.' bank match'));
    }

    #[DataProvider('seeds')]
    public function test_what_is_suggested_is_what_trying_everything_gives(int $seed): void
    {
        $this->generate($seed);

        for ($round = 0; $round < 4; $round++) {
            $this->assertSame($this->byTryingEverything(), $this->suggestedPlainly());
            $read = app(BankSuggestions::class)->read($this->accountId('1010'));

            // Match one thing at a time by hand, then look again.
            $line = $read->lines[$this->dice->getInt(0, count($read->lines) - 1)];

            if ($line->answers !== []) {
                $answer = $line->answers[0];
                $this->makeMatch(['account_id' => $this->accountId('1010'), 'bank_lines' => array_map(static fn (int $id): array => ['id' => $id, 'attempt' => 0], $answer->bankLineIds), 'ledger_lines' => $answer->ledgerLineIds, 'start_items' => $answer->startItemIds]);
                $gone = [...array_map(static fn (int $id): string => "BankLine{$id}", $answer->bankLineIds), ...array_map(static fn (int $id): string => "LedgerLine{$id}", $answer->ledgerLineIds), ...array_map(static fn (int $id): string => "BankStartItem{$id}", $answer->startItemIds)];
                $this->bank = array_values(array_filter($this->bank, static fn (BankLine $line): bool => ! in_array(self::called($line), $gone, true)));
                $this->books = array_values(array_filter($this->books, static fn (LedgerLine|BankStartItem $line): bool => ! in_array(self::called($line), $gone, true)));
            }
        }

        $forms = array_map(static fn (array $form, int $key): array => ['fields' => $form, 'request_key' => md5("{$seed} {$key}")], $all = app(BankSuggestions::class)->read($this->accountId('1010'))->toConfirm(), array_keys($all));

        foreach (app(BankMatches::class)->confirm($forms) as $confirmed) {
            $this->assertNull($confirmed->refused, (string) $confirmed->refused?->getMessage());
        }

        $this->assertTheRowsHold(DB::table('bank_matches')->count());
    }

    /** @return list<string> each answer as "bank lines = lines in the books", with " only" after it when it is */
    private function suggestedPlainly(): array
    {
        $told = [];

        foreach (app(BankSuggestions::class)->read($this->accountId('1010'))->lines as $line) {
            foreach ($line->answers as $answer) {
                $told[] = self::plainly(
                    array_map(static fn (int $id): string => "BankLine{$id}", $answer->bankLineIds),
                    [...array_map(static fn (int $id): string => "LedgerLine{$id}", $answer->ledgerLineIds), ...array_map(static fn (int $id): string => "BankStartItem{$id}", $answer->startItemIds)],
                ).($answer->only ? ' only' : '');
            }
        }

        $told = array_values(array_unique($told));
        sort($told);

        return $told;
    }

    /**
     * @param  list<string>  $bank
     * @param  list<string>  $books
     */
    private static function plainly(array $bank, array $books): string
    {
        sort($bank);
        sort($books);

        return implode('+', $bank).' = '.implode('+', $books);
    }

    /** @return list<string> the plan's rules read one by one, with no index and no limit */
    private function byTryingEverything(): array
    {
        $day = fn ($line): int => (int) Carbon::parse($line instanceof BankLine ? $line->line_date : ($line instanceof LedgerLine ? $line->entry_date : $line->ledgerLine?->entry_date))->diffInDays('2027-01-01', true);
        $number = fn ($line): ?string => $this->numbers[self::called($line)] ?? null;
        $ruledOut = static fn ($a, $b): bool => $number($a) !== null && $number($b) !== null && $number($a) !== $number($b);
        $near = static fn ($a, $b): bool => abs($day($a) - $day($b)) <= 7;
        $agree = static fn ($a, $b): bool => $a->amount_minor === $b->amount_minor && ! $ruledOut($a, $b) && ($near($a, $b) || ($number($a) !== null && $number($a) === $number($b)));
        /** @var list<array{list<string>, list<string>}> $answers */
        $answers = [];

        foreach ($this->bank as $line) {
            foreach ($this->books as $item) {
                if ($agree($line, $item)) {
                    $answers[] = [[self::called($line)], [self::called($item)]];
                }
            }
        }

        foreach ([[$this->bank, $this->books, false], [$this->books, $this->bank, true]] as [$ones, $others, $turned]) {
            foreach ($ones as $one) {
                if (array_filter($others, static fn ($other): bool => $agree($one, $other)) !== []) {
                    continue;
                }

                $may = array_values(array_filter($others, static fn ($other): bool => $near($one, $other) && ! $ruledOut($one, $other) && $other->amount_minor * $one->amount_minor > 0 && abs($other->amount_minor) < abs($one->amount_minor)));
                $groups = array_filter($this->groupsOf($may), static fn (array $group): bool => array_sum(array_column($group, 'amount_minor')) === $one->amount_minor);

                if (count($groups) === 1) {
                    $group = array_map(self::called(...), array_values($groups)[0]);
                    $answers[] = $turned ? [$group, [self::called($one)]] : [[self::called($one)], $group];
                }
            }
        }

        foreach ($this->bank as $i => $a) {
            foreach (array_slice($this->bank, $i + 1) as $b) {
                $of = fn ($line): array => array_values(array_map(self::called(...), array_filter($this->books, static fn ($item): bool => $agree($line, $item))));
                $two = array_values(array_filter($this->books, static fn ($item): bool => $agree($a, $item)));

                if ($a->amount_minor === $b->amount_minor && $a->line_date === $b->line_date && count($two) === 2 && $day($two[0]) === $day($two[1]) && $of($a) === $of($b)
                    && count(array_filter($this->bank, static fn ($line): bool => $agree($line, $two[0]) || $agree($line, $two[1]))) === 2) {
                    $answers[] = [[self::called($a), self::called($b)], $of($a)];
                }
            }
        }

        $uses = array_count_values(array_merge(...array_map(static fn (array $answer): array => [...$answer[0], ...$answer[1]], $answers)));
        $told = array_map(static fn (array $answer): string => self::plainly(...$answer).(max(array_intersect_key($uses, array_flip([...$answer[0], ...$answer[1]]))) === 1 ? ' only' : ''), $answers);
        sort($told);

        return $told;
    }

    /**
     * @param  list<BankLine|LedgerLine|BankStartItem>  $lines
     * @return list<list<BankLine|LedgerLine|BankStartItem>> every two, three and four of them
     */
    private function groupsOf(array $lines): array
    {
        $groups = [[]];

        foreach ($lines as $line) {
            foreach ($groups as $group) {
                if (count($group) < 4) {
                    $groups[] = [...$group, $line];
                }
            }
        }

        return array_values(array_filter($groups, static fn (array $group): bool => count($group) > 1));
    }
}
