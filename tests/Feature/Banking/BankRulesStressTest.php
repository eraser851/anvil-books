<?php

namespace Tests\Feature\Banking;

use App\Banking\BankRecordings;
use App\Banking\BankRules;
use App\Banking\RecordAs;
use App\Banking\SuggestedRecording;
use App\Models\BankLine;
use App\Models\BankMatch;
use App\Models\BankRule;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Random\Engine\Mt19937;
use Random\Randomizer;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\MakesBankRules;
use Tests\TestCase;

/**
 * Generated bank lines and rules of few different words and amounts, with the
 * rules made, changed, moved and removed, and what they suggest recorded and
 * undone, in any order. After each step what is suggested is what a plain
 * reading of the rules gives, line by line, and no step moves what was
 * recorded before it but its own.
 */
class BankRulesStressTest extends TestCase
{
    use MakesBankRules;
    use RunsOnEngines;

    private const WORDS = ['ASTER', 'Birch', 'cedar'];

    private Randomizer $dice;

    /** @var array<int, array{line: BankLine, match: int|null, attempt: int, undone: list<int>}> */
    private array $lines = [];

    /** @var array<int, array<string, mixed>> the rules in use, first to last, by id: the test's own record */
    private array $rules = [];

    /** @var array<string, int> */
    private array $told = ['made' => 0, 'changed' => 0, 'moved' => 0, 'removed' => 0, 'recorded' => 0, 'by hand' => 0, 'undone' => 0, 'next rule' => 0];

    /** @return array<string, array{int}> */
    public static function seeds(): array
    {
        return ['1' => [1], '2' => [2], '3' => [3], '4' => [4], '5' => [5]];
    }

    /** @template T @param non-empty-array<array-key, T> $of @return T */
    private function one(array $of): mixed
    {
        return array_values($of)[$this->dice->getInt(0, count($of) - 1)];
    }

    /** @return array<string, mixed> */
    private function anyRule(): array
    {
        $kind = $this->one(['expense', 'expense', 'vendor_refund', 'transfer']);

        return [
            'account_id' => $this->one([null, $this->accountId('1010'), $this->accountId('1010'), $this->accountId('2010')]),
            'how' => $this->one(BankRule::HOW), 'text' => $this->dice->getInt(1, 3) === 1 ? $this->one(self::WORDS).' '.$this->one(self::WORDS) : $this->one(self::WORDS),
            'direction' => ['expense' => 'out', 'vendor_refund' => 'in', 'transfer' => $this->one(BankRule::DIRECTIONS)][$kind],
            'amount_minor' => $this->one([null, null, 700, 1400]), 'kind' => $kind, 'contact_id' => $kind === 'vendor_refund' ? $this->vendor()->id : null,
            'to_account_id' => $this->accountId($kind === 'transfer' ? '1020' : '5010'), 'memo' => $this->one([null, 'A memo', 'Another']),
        ];
    }

    /** What a person reading the rules would say of a line, written apart from the service. @return array{int, int, array<string, mixed>}|null the rule, its place, what it says */
    private function reading(BankLine $line, array $undone): ?array
    {
        $words = strtoupper((string) $line->description);
        $place = 0;

        foreach ($this->rules as $id => $rule) {
            $place++;
            $text = strtoupper((string) $rule['text']);
            $at = strpos($words, $text);

            if (($rule['account_id'] ?? $line->account_id) !== $line->account_id || in_array($id, $undone, true) || $at === false
                || ($rule['how'] !== 'contains' && $at !== 0) || ($rule['how'] === 'exactly' && strlen($words) !== strlen($text))
                || ($rule['direction'] === 'out' && $line->amount_minor > 0) || ($rule['direction'] === 'in' && $line->amount_minor < 0)
                || ! in_array($rule['amount_minor'], [null, $line->amount_minor, -$line->amount_minor], true)) {
                continue;
            }

            return [$id, $place, $rule];
        }

        return null;
    }

    private function assertItIsTheReading(string $after): void
    {
        $expected = [];

        foreach ($this->lines as $id => ['line' => $line, 'match' => $match, 'attempt' => $attempt, 'undone' => $undone]) {
            $says = $match === null ? $this->reading($line, $undone) : null;

            if ($says !== null) {
                $expected[$id] = [$says[0], $says[1], $says[2]['kind'], $attempt, $says[2]['memo'] ?? $line->description, abs($line->amount_minor)];
                $this->told['next rule'] += $undone === [] ? 0 : 1;
            }
        }

        $got = [];

        foreach ($this->byRules()->lines as $line) {
            $got[$line->bankLineId] = [$line->ruleId, $line->place, $line->kind->value, $line->attempt, $line->fields['memo'], $line->fields['amount_minor']];
        }

        ksort($got);
        $this->assertSame($expected, $got, $after);
    }

    private function step(): void
    {
        $service = app(BankRules::class);
        $roll = $this->dice->getInt(1, 100);
        $ids = array_keys($this->rules);

        if ($roll <= 25 || $ids === []) {
            $fields = $this->anyRule();
            $rule = $service->make($fields);
            $this->told['made'] += $rule->wasRecentlyCreated ? 1 : 0;
            $this->rules[$rule->id] ??= $fields;
        } elseif ($roll <= 35) {
            $id = $this->one($ids);
            $fields = $this->anyRule();

            if (! $service->has($fields)) {
                $service->change($id, $fields);
                $this->rules[$id] = $fields;
                $this->told['changed']++;
            }
        } elseif ($roll <= 48) {
            $wanted = $this->dice->shuffleArray($ids);
            $service->reorder($wanted, $ids);
            $this->rules = array_combine($wanted, array_map(fn (int $id): array => $this->rules[$id], $wanted));
            $this->told['moved']++;
        } elseif ($roll <= 55) {
            $id = $this->one($ids);
            $service->remove($id);
            unset($this->rules[$id]);
            $this->told['removed']++;
        } elseif ($roll <= 72) {
            $forms = array_map(static fn (SuggestedRecording $line): array => $line->form(), $this->byRules()->lines);
            $some = array_slice($this->dice->shuffleArray($forms), 0, 3);

            foreach (app(BankRecordings::class)->recordEach($some) as $at => $of) {
                $this->assertSame($some[$at]['rule'], $of->match?->rule_id, (string) $of->refused?->getMessage());
                $this->lines[$some[$at]['bank_line']]['match'] = $of->match?->id;
                $this->told['recorded']++;
            }
        } elseif ($roll <= 78) {
            $open = array_filter($this->lines, static fn (array $line): bool => $line['match'] === null);

            if ($open !== []) {
                ['line' => $line, 'attempt' => $attempt] = $this->one($open);
                $this->lines[$line->id]['match'] = $this->recordFrom($line, RecordAs::Transfer, attempt: $attempt)->id;
                $this->told['by hand']++;
            }
        } else {
            $held = array_filter($this->lines, static fn (array $line): bool => $line['match'] !== null);

            if ($held !== []) {
                ['line' => $line, 'match' => $id, 'attempt' => $attempt, 'undone' => $undone] = $this->one($held);
                $match = BankMatch::query()->findOrFail($id);
                $this->takeOff($match);
                $this->voidAny($this->documentOf($match));
                $this->lines[$line->id] = ['line' => $line, 'match' => null, 'attempt' => $attempt + 1, 'undone' => $match->rule_id === null ? $undone : [...$undone, $match->rule_id]];
                $this->told['undone']++;
            }
        }
    }

    #[DataProvider('seeds')]
    public function test_what_is_suggested_is_what_a_plain_reading_gives(int $seed): void
    {
        $this->startDepositBooks();
        $this->giveStart($this->startForm());
        $this->dice = new Randomizer(new Mt19937($seed));
        $rows = [];

        for ($i = 0; $i < 18; $i++) {
            $rows[] = [sprintf('2027-05-%02d', $this->dice->getInt(3, 8)), $this->one([-700, -1400, -2100, 700, 1400]), implode(' ', array_map(fn (): string => $this->one(self::WORDS), range(1, $this->dice->getInt(1, 3))))];
        }

        foreach ($this->bankLines($rows) as $line) {
            $this->lines[$line->id] = ['line' => $line, 'match' => null, 'attempt' => 0, 'undone' => []];
        }

        for ($step = 0; $step < 80; $step++) {
            $kept = DB::table('bank_matches')->orderBy('id')->get()->all();
            $this->step();
            $this->assertEquals($kept, array_slice(DB::table('bank_matches')->orderBy('id')->get()->all(), 0, count($kept)), 'what was recorded stays as it was');
            $this->assertItIsTheReading("seed {$seed}, step {$step}");
        }

        foreach ($this->told as $what => $times) {
            $this->assertGreaterThan(0, $times, "the seed tried enough: {$what}");
        }

        $this->assertTheBooksHold();
    }
}
