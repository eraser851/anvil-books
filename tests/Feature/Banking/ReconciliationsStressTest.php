<?php

namespace Tests\Feature\Banking;

use App\Banking\BankCheck;
use App\Banking\BankMatches;
use App\Banking\Reconciliations;
use App\Banking\StatementReading;
use App\Ledger\Refused;
use App\Ledger\Reversal;
use App\Models\BankLine;
use App\Models\BankMatch;
use App\Models\LedgerLine;
use App\Models\Reconciliation;
use Closure;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Random\Engine\Mt19937;
use Random\Randomizer;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\MatchesBankLines;
use Tests\TestCase;

/**
 * Generated lines, matches across the days, groups, reversals, late entries,
 * statements and undos, in any order. Whatever happens: a statement is
 * finished exactly when it ends late enough, every bank line up to its end is
 * matched and the closing balance is what the bank's lines come to; its
 * figures are what a plain reading of ruling R1 gives, line by line; a match
 * comes off and an entry is reversed exactly when no statement holds it; every
 * standing statement's report still says what it said; and the check finds
 * nothing.
 */
class ReconciliationsStressTest extends TestCase
{
    use MatchesBankLines;
    use RunsOnEngines;

    private const STARTED = '2027-04-30';

    private Randomizer $dice;

    /** @var array<int, string> each standing statement => its report as it was when it was finished */
    private array $reports = [];

    /** @var array<string, int> what happened => how often, so that a run that did nothing is seen */
    private array $happened = [];

    /** @return array<string, array{int}> */
    public static function seeds(): array
    {
        return ['1' => [1], '2' => [2], '3' => [3], '4' => [4], '5' => [5], '6' => [6]];
    }

    private function day(int $from = 1, int $to = 9): string
    {
        return sprintf('2027-05-%02d', $this->dice->getInt($from, $to));
    }

    /**
     * @template T
     *
     * @param  list<T>  $of
     * @return T
     */
    private function one(array $of): mixed
    {
        return $of[$this->dice->getInt(0, count($of) - 1)];
    }

    #[DataProvider('seeds')]
    public function test_whatever_happens_the_statements_hold(int $seed): void
    {
        $this->dice = new Randomizer(new Mt19937($seed));
        $this->startExpenseBooks();
        $ticked = [$this->moneyLine('2027-04-27', -300), $this->moneyLine('2027-04-29', 200)];
        $this->giveStart($this->startForm(['outstanding' => array_column($ticked, 'id'), 'old_items' => [['date' => '2025-12-22', 'amount_minor' => -100]]]));

        for ($step = 0; $step < 140; $step++) {
            match ($this->dice->getInt(0, 12)) {
                0 => $this->twoMore($step),
                1 => $this->moneyLine($this->day(), $this->amount()),
                2, 3, 10, 11, 12 => $this->matchSome(),
                4 => $this->group(),
                5 => $this->takeOneOff(),
                6 => $this->reverseOne(),
                7, 8 => $this->finishOne(),
                9 => $this->undoOne(),
            };
        }

        // The rest is explained, and the last day finished whatever came before.
        $this->undoAll();
        $this->finishStatement('1010', '2027-05-05');
        $this->finishStatement('1010', '2027-05-10');
        $this->assertSame([], app(BankCheck::class)->run());
        $this->assertGreaterThan(0, $this->happened['finished'] ?? 0, 'the run finished none');
    }

    /** Two more of the bank's lines, on days no statement has: the import leaves the others out. */
    private function twoMore(int $step): void
    {
        $from = (int) substr((string) (Reconciliation::query()->whereDoesntHave('undo')->max('end_date') ?? '2027-05-00'), 8, 2) + 1;

        if ($from <= 10) {
            $this->bankLines([[$this->day($from, 10), $this->amount(), "LINE {$step} A"], [$this->day($from, 10), $this->amount(), "LINE {$step} B"]]);
        }
    }

    private function amount(): int
    {
        return $this->one([-300, -200, -100, 100, 200, 300]);
    }

    /** @return list<int> the ids of one side's lines that no standing match holds */
    private function open(string $column): array
    {
        $held = DB::table('bank_match_lines')->whereNotNull($column)->whereNotIn('bank_match_id', DB::table('bank_match_removals')->select('bank_match_id'))->pluck($column)->all();
        $ticked = DB::table('bank_start_items')->whereNotNull('ledger_line_id')->pluck('ledger_line_id')->all();
        $all = $column === 'bank_line_id' ? DB::table('bank_lines')->pluck('id')->all()
            : DB::table('ledger_lines')->where('account_id', $this->accountId('1010'))->where('entry_date', '>', self::STARTED)->whereNotIn('id', $ticked)->pluck('id')->all();

        return array_values(array_diff(array_map(intval(...), $all), array_map(intval(...), $held)));
    }

    /** Match one or two bank lines, on any days no statement has, with a line that is there or one or two posted for them on any days. */
    private function matchSome(): void
    {
        $open = $this->open('bank_line_id');

        if ($open === []) {
            return;
        }

        $ids = array_values(array_unique([$this->one($open), ...($this->dice->getInt(0, 2) === 0 ? [$this->one($open)] : [])]));
        $bank = array_values(BankLine::query()->whereIn('id', $ids)->orderBy('id')->get()->all());
        $sum = array_sum(array_column($bank, 'amount_minor'));
        $there = LedgerLine::query()->whereIn('id', $this->open('ledger_line_id'))->where('amount_minor', $sum)->first();
        $books = match (true) {
            $there !== null && $this->dice->getInt(0, 1) === 0 => [$there],
            $sum === 0 => [],
            default => [$this->moneyLine($this->day(), $sum - 50), $this->moneyLine($this->day(), 50)],
        };

        $this->makeMatch($this->matchForm($bank, $books));
        $this->noted('matched');
    }

    private function group(): void
    {
        $amount = $this->amount();
        $this->makeMatch(['reason' => 'Twice'] + $this->matchForm([], [$this->moneyLine($this->day(), $amount), $this->moneyLine($this->day(), -$amount)]));
        $this->noted('grouped');
    }

    private function takeOneOff(): void
    {
        $standing = BankMatch::query()->with(['lines.bankLine', 'lines.ledgerLine'])->whereDoesntHave('removal')->get()->all();

        if ($standing === []) {
            return;
        }

        $match = $this->one($standing);
        $held = $this->holds($match) !== null;
        $this->assertSame($held ? ['match_reconciled'] : [], $this->reasonsOf(fn () => app(BankMatches::class)->takeOff($match, 'Wrong')));
        $this->noted($held ? 'match held' : 'taken off');
    }

    private function reverseOne(): void
    {
        $lines = LedgerLine::query()->with('entry')->where('account_id', $this->accountId('1010'))->where('entry_date', '>', self::STARTED)->whereHas('entry', static fn ($entry) => $entry->whereNull('reverses_entry_id')->whereDoesntHave('reversedBy'))->get()->all();

        if ($lines === []) {
            return;
        }

        $line = $this->one($lines);
        $match = BankMatch::query()->with(['lines.bankLine', 'lines.ledgerLine'])->whereDoesntHave('removal')->whereHas('lines', static fn ($row) => $row->where('ledger_line_id', $line->id))->first();
        $expected = $match === null ? [] : [$this->holds($match) === null ? 'entry_matched' : 'entry_reconciled'];
        $date = max(substr($line->entry_date, 0, 10), $this->day());
        $this->assertSame($expected, $this->reasonsOf(fn () => app(Reversal::class)->reverse($line->entry_id, $date, 'Wrong')));
        $this->noted($expected === [] ? 'reversed' : 'reversal refused');
    }

    /** The first standing statement a match is on, by the rule in words (T17, R13a). */
    private function holds(BankMatch $match): ?Reconciliation
    {
        $bank = $match->lines->pluck('bankLine.line_date')->filter();
        $books = $match->lines->pluck('ledgerLine.entry_date')->filter();

        return Reconciliation::query()->whereDoesntHave('undo')->orderBy('end_date')->get()->first(static fn (Reconciliation $statement): bool => $bank->isNotEmpty()
            ? substr((string) $bank->min(), 0, 10) <= substr($statement->end_date, 0, 10)
            : substr((string) $books->max(), 0, 10) <= substr($statement->end_date, 0, 10) && $match->id <= $statement->last_match_id);
    }

    private function finishOne(): void
    {
        $end = $this->day(2, 10);
        $off = $this->one([0, 0, 0, 1, -100]);
        $latest = Reconciliation::query()->whereDoesntHave('undo')->max('end_date');
        $left = count(array_filter($this->open('bank_line_id'), static fn (int $id): bool => substr(BankLine::query()->findOrFail($id)->line_date, 0, 10) <= $end));
        $expected = $latest !== null && $end <= substr($latest, 0, 10) ? ['end_date_not_later'] : [...($left > 0 ? ['bank_line_unmatched'] : []), ...($off !== 0 ? ['closing_balance_differs'] : [])];

        $before = $this->digestOfTheBank();
        $statement = null;
        $form = $this->statementForm($end, ['closing_minor' => $this->bankOn('1010', $end) + $off]);
        $this->assertSame($expected, $this->reasonsOf(function () use ($form, &$statement): void {
            $statement = app(Reconciliations::class)->finish($form, bin2hex(random_bytes(16)));
        }), "to {$end}, {$off} off, {$left} left");

        if ($statement === null) {
            $this->assertSame($before, $this->digestOfTheBank());
            $this->noted('refused');
        } else {
            $this->assertItIsWhatThePlainReadingGives($statement);
            $this->reports[$statement->id] = (string) app(StatementReading::class)->report($statement)?->csv();
            $this->noted('finished');
        }

        $this->assertTheReportsStand();
    }

    /** R1 and R13a said once more, a line at a time. */
    private function assertItIsWhatThePlainReadingGives(Reconciliation $statement): void
    {
        $end = substr($statement->end_date, 0, 10);
        $matches = BankMatch::query()->with(['lines.bankLine', 'lines.ledgerLine', 'lines.startItem.ledgerLine'])->whereDoesntHave('removal')->get();
        $explained = [];
        $straddling = $straddles = 0;

        foreach ($matches as $match) {
            $rows = $match->lines->map(static fn ($line): array => [$line->bank_line_id !== null, substr((string) ($line->bankLine->line_date ?? $line->ledgerLine->entry_date ?? $line->startItem->old_date ?? $line->startItem->ledgerLine->entry_date), 0, 10), $line->amount_minor, $line->ledger_line_id]);
            $bank = $rows->where(0, true);

            if ($bank->isEmpty() ? $rows->every(static fn (array $row): bool => $row[1] <= $end) : $bank->contains(static fn (array $row): bool => $row[1] <= $end)) {
                array_push($explained, ...$rows->pluck(3)->filter()->all());
                $apart = $bank->isEmpty() ? 0 : $rows->filter(static fn (array $row): bool => $row[1] <= $end)->sum(static fn (array $row): int => $row[0] ? $row[2] : -$row[2]);
                $straddling += $apart;
                $straddles += $apart === 0 ? 0 : 1;
            }
        }

        // The start's three items are never matched here: they stay on the list, 300 and 100 out and 200 in.
        $open = LedgerLine::query()->with('entry')->where('account_id', $statement->account_id)->whereBetween('entry_date', ['2027-05-01', "{$end} 23:59:59"])->whereNotIn('id', $explained)->get()->keyBy('entry_id');
        $left = $open->reject(static fn (LedgerLine $line): bool => $open->has((int) $line->entry->reverses_entry_id) || $open->contains(static fn (LedgerLine $other): bool => $other->entry->reverses_entry_id === $line->entry_id));

        $this->assertSame(
            [$left->sum('amount_minor') - 200, $left->count() + 3, $straddling, $straddles, $this->booksOn('1010', $end), BankLine::query()->where('line_date', '<=', $end)->count()],
            [$statement->outstanding_minor, $statement->outstanding_count, $statement->straddling_minor, $statement->straddling_count, $statement->book_minor, $statement->bank_line_count],
        );
        $this->assertSame($this->bankOn('1010', $end), $statement->closing_minor);
    }

    private function undoOne(): void
    {
        $standing = Reconciliation::query()->whereDoesntHave('undo')->orderBy('end_date')->get()->all();

        if ($standing === []) {
            return;
        }

        $statement = $this->one($standing);
        $latest = end($standing)->id === $statement->id;
        $this->assertSame($latest ? [] : ['not_the_latest_statement'], $this->reasonsOf(fn () => $this->undoStatement($statement)));

        if ($latest) {
            unset($this->reports[$statement->id]);
        }
    }

    private function undoAll(): void
    {
        foreach (Reconciliation::query()->whereDoesntHave('undo')->orderByDesc('end_date')->get() as $statement) {
            $this->undoStatement($statement);
        }
    }

    private function assertTheReportsStand(): void
    {
        foreach ($this->reports as $id => $report) {
            $this->assertSame($report, app(StatementReading::class)->report(Reconciliation::query()->findOrFail($id))?->csv(), "statement {$id}");
        }

        $this->assertSame([], app(BankCheck::class)->run());
    }

    /** @param Closure(): mixed $write @return list<string> */
    private function reasonsOf(Closure $write): array
    {
        try {
            $write();

            return [];
        } catch (Refused $refused) {
            return $refused->reasons();
        }
    }

    private function noted(string $what): void
    {
        $this->happened[$what] = ($this->happened[$what] ?? 0) + 1;
    }
}
