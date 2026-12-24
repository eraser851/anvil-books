<?php

namespace Tests\Feature\Banking;

use App\Banking\RecordAs;
use App\Banking\ReturnedPayments;
use App\Ledger\Refused;
use App\Models\BankLine;
use App\Models\BankMatch;
use App\Models\CustomerPayment;
use App\Models\Deposit;
use App\Models\Expense;
use App\Models\Transfer;
use Closure;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Random\Engine\Mt19937;
use Random\Randomizer;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\RecordsFromBankLines;
use Tests\TestCase;

/**
 * Generated bank lines, recorded, unmatched, voided and returned in any order,
 * against a record of the test's own. Whatever is tried goes through exactly
 * when a plain reading of the rules says so, and changes nothing when it does
 * not. After each step a line is in one match at most, each document made from
 * a line is of its amount and account, and nothing matched is void unless the
 * bank returned it; at the end the whole check of the books passes.
 */
class BankRecordingsStressTest extends TestCase
{
    use RecordsFromBankLines;
    use RunsOnEngines;

    private Randomizer $dice;

    /** @var array<int, array{line: BankLine, attempt: int, match: int|null}> by bank line id */
    private array $lines = [];

    /**
     * What was recorded: what matches hold it (its own or its deposit's), its void, and where a payment went.
     *
     * @var array<string, array{document: Expense|Transfer|CustomerPayment|Deposit, line: int|null, void: bool, deposit: string|null, returned: bool, payment: string|null}>
     */
    private array $made = [];

    /** @var array<string, int> */
    private array $told = ['recorded' => 0, 'returned' => 0, 'voided' => 0, 'off' => 0, 'refused' => 0];

    /** @return array<string, array{int}> */
    public static function seeds(): array
    {
        return ['1' => [1], '2' => [2], '3' => [3], '4' => [4]];
    }

    /** @template T @param array<array-key, T> $of @return T|null */
    private function one(array $of): mixed
    {
        return $of === [] ? null : array_values($of)[$this->dice->getInt(0, count($of) - 1)];
    }

    /** @param Closure(): mixed $write */
    private function attempt(bool $allowed, Closure $write, string $what): mixed
    {
        $before = $this->digestOfTheBank();

        try {
            $written = $write();
            $this->assertTrue($allowed, "{$what}: went through, and should not have");

            return $written;
        } catch (Refused $refused) {
            $this->assertFalse($allowed, "{$what}: ".$refused->getMessage());
            $this->assertSame($before, $this->digestOfTheBank(), "{$what}: changes nothing");
            $this->told['refused']++;

            return null;
        }
    }

    private function record(): void
    {
        $id = (int) $this->one(array_keys($this->lines));
        ['line' => $line, 'attempt' => $attempt, 'match' => $match] = $this->lines[$id];
        $kind = $line->amount_minor < 0 ? $this->one([RecordAs::Expense, RecordAs::Transfer]) : $this->one([RecordAs::CustomerPayment, RecordAs::CustomerPayment, RecordAs::Deposit, RecordAs::Transfer]);

        if ($match !== null && BankMatch::query()->findOrFail($match)->document_type === $kind->value) {
            return; // The same form again: BankRecordingsTest's.
        }

        // Now and then a form of another attempt, another amount or a later date.
        $wrong = $this->dice->getInt(1, 10);
        $stale = $wrong === 1 && $attempt === 0;
        $fields = $this->fieldsOf($kind, $line->amount_minor);
        $payment = $kind === RecordAs::Deposit ? (int) $fields['payments'][0] : null;
        $fields += match ($wrong) {
            2 => ['amount_minor' => abs($line->amount_minor) + 100],
            3 => [$kind->dateField() => '2027-05-10'],
            4 => [$kind->dateField() => '2027-05-03'],
            default => [],
        };
        $written = $this->attempt($match === null && ! $stale && ! in_array($wrong, [2, 3], true), fn () => $this->recordFrom($line, $kind, $fields, $stale ? 1 : $attempt), "{$kind->value} from line {$id}");

        if ($payment !== null) {
            $this->made["customer_payment {$payment}"] = ['document' => CustomerPayment::query()->findOrFail($payment), 'line' => null, 'void' => false, 'deposit' => null, 'returned' => false, 'payment' => null];
        }

        if ($written !== null) {
            $name = "{$written->document_type} {$written->document_id}";
            $this->made[$name] = ['document' => $this->documentOf($written), 'line' => $id, 'void' => false, 'deposit' => null, 'returned' => false, 'payment' => $payment === null ? null : "customer_payment {$payment}"];
            $this->lines[$id]['match'] = $written->id;
            $this->told['recorded']++;

            if ($payment !== null) {
                $this->made["customer_payment {$payment}"]['deposit'] = $name;
            }
        }
    }

    private function giveBack(): void
    {
        $name = $this->one(array_keys(array_filter($this->made, static fn (array $made): bool => $made['document'] instanceof CustomerPayment)));

        if ($name === null) {
            return;
        }

        $made = $this->made[$name];
        /** @var CustomerPayment $payment */
        $payment = $made['document'];
        [$line] = $this->bankLines([['2027-05-09', -$payment->amount_minor, 'RETURNED CHECK '.count($this->lines)]]);
        $this->lines[$line->id] = ['line' => $line, 'attempt' => 0, 'match' => null];
        $match = $this->attempt(! $made['void'] && ($payment->account_id === $line->account_id || $made['deposit'] !== null), static fn () => app(ReturnedPayments::class)->record($line, $payment, 0), "the return of {$name}");

        if ($match !== null) {
            $this->made[$name] = ['void' => true, 'returned' => true] + $made;
            $this->lines[$line->id]['match'] = $match->id;
            $this->told['returned']++;
        }
    }

    private function undo(): void
    {
        $name = $this->one(array_keys(array_filter($this->made, static fn (array $made): bool => ! $made['void'])));

        if ($name === null) {
            return;
        }

        $made = $this->made[$name];
        $returned = $made['payment'] !== null && $this->made[$made['payment']]['returned'];
        $allowed = $made['line'] === null && $made['deposit'] === null && ! $returned;

        if ($this->attempt($allowed, fn () => $this->voidAny($made['document'], '2027-05-09'), "the void of {$name}") !== null) {
            $this->made[$name]['void'] = true;
            $this->told['voided']++;

            if ($made['payment'] !== null) {
                $this->made[$made['payment']]['deposit'] = null;
            }
        }
    }

    private function unmatch(): void
    {
        $id = $this->one(array_keys(array_filter($this->lines, static fn (array $line): bool => $line['match'] !== null)));

        if ($id === null) {
            return;
        }

        $this->takeOff(BankMatch::query()->findOrFail($this->lines[$id]['match']));
        $this->lines[$id] = ['match' => null, 'attempt' => $this->lines[$id]['attempt'] + 1] + $this->lines[$id];
        $this->told['off']++;

        foreach ($this->made as $name => $made) {
            $this->made[$name]['line'] = $made['line'] === $id ? null : $made['line'];
        }
    }

    private function assertItHolds(string $after): void
    {
        $held = DB::table('bank_match_lines')->whereNotNull('bank_line_id')->whereNotIn('bank_match_id', DB::table('bank_match_removals')->select('bank_match_id'))->orderBy('bank_line_id')->pluck('bank_match_id', 'bank_line_id')->all();
        $expected = array_filter(array_map(static fn (array $line): ?int => $line['match'], $this->lines));
        ksort($expected);
        $this->assertSame($expected, array_map('intval', $held), "{$after}: each line is in the one match the test knows");
        $this->assertCount(count($this->made), array_filter($this->made, function (array $made): bool {
            $line = $made['line'] === null ? null : $this->lines[$made['line']]['line'];

            return $line === null || ($this->lineOn($made['document']->entry_id)->amount_minor === $line->amount_minor && (! $made['void'] || $made['returned']));
        }), "{$after}: what is matched is the line's amount, and not void unless returned");
    }

    #[DataProvider('seeds')]
    public function test_whatever_is_tried_goes_through_exactly_when_it_may(int $seed): void
    {
        $this->startDepositBooks();
        $this->giveStart($this->startForm());
        $this->dice = new Randomizer(new Mt19937($seed));
        $rows = [];

        for ($i = 0; $i < 16; $i++) {
            $rows[] = [sprintf('2027-05-%02d', $this->dice->getInt(3, 8)), $this->dice->getInt(1, 9) * ($this->dice->getInt(0, 2) === 0 ? -700 : 700), "LINE {$i}"];
        }

        foreach ($this->bankLines($rows) as $line) {
            $this->lines[$line->id] = ['line' => $line, 'attempt' => 0, 'match' => null];
        }

        for ($step = 0; $step < 90; $step++) {
            $roll = $this->dice->getInt(1, 100);
            match (true) {
                $step < 10 || $roll <= 45 => $this->record(),
                $roll <= 60 => $this->giveBack(),
                $roll <= 82 => $this->undo(),
                default => $this->unmatch(),
            };
            $this->assertItHolds("seed {$seed}, step {$step}");
        }

        foreach ($this->told as $what => $times) {
            $this->assertGreaterThan(1, $times, "the seed tried enough: {$what}");
        }

        $this->assertTheBooksHold();
    }
}
