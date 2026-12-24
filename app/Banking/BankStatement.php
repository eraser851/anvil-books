<?php

namespace App\Banking;

use Anvil\Core\Money;
use App\Csv\CsvWriter;
use App\Ledger\Dates;
use App\Models\BankStart;
use App\Models\LedgerAccount;
use App\Models\Reconciliation;

/**
 * A statement of a bank or card account, worked out from the rows by
 * StatementReading (the bank import plan's section I): one being worked on, or
 * a finished one's report. Every amount is in whole cents with the ledger's
 * sign, so what a card is owed is a minus (BankBalance::words() says it).
 *
 * Two sums hold whatever is matched and whatever is not:
 *
 *   the bank's lines come to = opening + the lines on this statement
 *   the bank's lines come to = books - outstanding + straddling + not matched
 *
 * When every line is matched and the lines come to the closing balance, the
 * second is the plan's own: closing = books - outstanding + straddling (R1).
 */
final readonly class BankStatement
{
    /**
     * @param  string|null  $previousEnd  where the finished statement before this one ends, or null for the first after the bank start
     * @param  int  $opening  the bank's balance where this statement begins: the start's and every line up to $previousEnd
     * @param  int|null  $closing  the closing balance given, null while there is none
     * @param  int  $comesTo  the start's balance and every bank line after it up to the end date (condition 2 is worked from the start, R3)
     * @param  int  $books  the books' balance on the end date
     * @param  int  $bankLineCount  every bank line after the start up to the end date
     * @param  list<StatementLine>  $lines  the bank lines on this statement: after $previousEnd, up to the end date
     * @param  list<MoneyItem>  $outstanding  in the books by the end date and not on a statement of the bank's by then
     * @param  list<MoneyItem>  $undone  what was left out of them: an entry and its reversal, neither shown by the bank, which are nothing together
     * @param  list<StraddlingMatch>  $straddling
     * @param  array<string, int>  $bankSays  day => the balance a file of the bank's gives for it
     * @param  Reconciliation|null  $finished  the finished statement this is the report of
     * @param  list<MoneyItem>  $recordedSince  what was posted after it was finished with a date up to its end
     */
    public function __construct(
        public LedgerAccount $account,
        public BankStart $start,
        public ?string $previousEnd,
        public string $endDate,
        public int $opening,
        public ?int $closing,
        public int $comesTo,
        public int $books,
        public int $bankLineCount,
        public array $lines,
        public array $outstanding,
        public array $undone,
        public array $straddling,
        public array $bankSays,
        public int $lastEntryId,
        public int $lastMatchId,
        public ?Reconciliation $finished,
        public array $recordedSince,
    ) {}

    /** The day whose balance it opens with. */
    public function openingDate(): string
    {
        return $this->previousEnd ?? Dates::plain($this->start->start_date);
    }

    /** What came in on this statement, by the bank's lines. */
    public function moneyIn(): int
    {
        return self::sum(array_filter($this->lines, static fn (StatementLine $line): bool => $line->amountMinor > 0));
    }

    /** What went out on it, a minus. */
    public function moneyOut(): int
    {
        return self::sum(array_filter($this->lines, static fn (StatementLine $line): bool => $line->amountMinor < 0));
    }

    public function outstandingTotal(): int
    {
        return self::sum($this->outstanding);
    }

    public function straddlingTotal(): int
    {
        return self::sum($this->straddling);
    }

    /** @return list<StatementLine> the bank lines nobody has matched yet; none on a finished statement */
    public function unmatched(): array
    {
        return array_values(array_filter($this->lines, static fn (StatementLine $line): bool => $line->matchId === null));
    }

    public function unmatchedTotal(): int
    {
        return self::sum($this->unmatched());
    }

    /** What the bank's lines come to less the closing balance: 0 when they agree, null while none is given. */
    public function difference(): ?int
    {
        return $this->closing === null ? null : $this->comesTo - $this->closing;
    }

    /** Both conditions of section I: every bank line matched, and the closing balance agreeing to the cent. */
    public function canBeFinished(): bool
    {
        return $this->unmatched() === [] && $this->difference() === 0;
    }

    /** The books' balance and what explains it come to the closing balance, as a finished statement's row says. */
    public function addsUp(): bool
    {
        return $this->closing === $this->books - $this->outstandingTotal() + $this->straddlingTotal();
    }

    /**
     * The balance at the end of each day with a line, and of each a file of the bank's gives a balance for, beside it.
     * A file gives one day's at most, so 'bank' is mostly null.
     *
     * @return list<array{date: string, balance: int, bank: int|null, apart: int|null}>
     */
    public function days(): array
    {
        $balances = [];

        foreach ($this->lines as $line) {
            $balances[$line->date] = $line->balance;
        }

        $dates = array_unique([...array_keys($balances), ...array_keys($this->bankSays)]);
        sort($dates);
        $days = [];
        $balance = $this->opening;

        foreach ($dates as $date) {
            $balance = $balances[$date] ?? $balance;
            $bank = $this->bankSays[$date] ?? null;
            $days[] = ['date' => $date, 'balance' => $balance, 'bank' => $bank, 'apart' => $bank === null ? null : $balance - $bank];
        }

        return $days;
    }

    /**
     * The report as a CSV file: from the books' balance to the closing one, what was outstanding and what straddles, then
     * the bank's lines with what each is in the books and the balance after it. A finished statement's says the same
     * whenever it is asked for, so what was recorded since is not in it. Amounts have the ledger's sign.
     */
    public function csv(): string
    {
        $end = $this->endDate;
        $csv = new CsvWriter(['Part', 'Date', 'The bank\'s line', 'Check number', 'In the books', 'Amount', 'Balance']);
        $total = static fn (string $part, int $minor): array => [$part, $end, null, null, null, Money::ofMinor($minor), null];
        $csv->row($total('The books\' balance', $this->books));
        $csv->row($total('Add back what is outstanding', -$this->outstandingTotal()));

        if ($this->straddling !== []) {
            $csv->row($total('On the other side of the end date', $this->straddlingTotal()));
        }

        if ($this->unmatched() !== []) {
            $csv->row($total('The bank\'s lines not matched yet', $this->unmatchedTotal()));
        }

        if ($this->closing === $this->comesTo) {
            $csv->row($total('The statement\'s closing balance', $this->comesTo));
        } else {
            $csv->row($total('What the bank\'s lines come to', $this->comesTo));
        }

        foreach ($this->outstanding as $item) {
            $csv->row(['Outstanding', $item->date, null, null, $item->words(), Money::ofMinor($item->amountMinor), null]);
        }

        foreach ($this->straddling as $match) {
            foreach ($match->bankLines as $line) {
                $csv->row(['Other side of the end date', Dates::plain($line->line_date), BankWords::shown($line->description), $line->check_number, null, $line->amount(), null]);
            }

            foreach ($match->books as $item) {
                $csv->row(['Other side of the end date', $item->date, null, null, $item->words(), Money::ofMinor($item->amountMinor), null]);
            }
        }

        $csv->row(['Bank line', $this->openingDate(), 'The bank\'s balance where this statement begins', null, null, null, Money::ofMinor($this->opening)]);

        foreach ($this->lines as $line) {
            $csv->row([
                'Bank line', $line->date, BankWords::shown($line->description), $line->checkNumber,
                $line->matchId === null ? 'Not matched yet' : implode('; ', array_map(static fn (MoneyItem $item): string => $item->words(), $line->books)),
                Money::ofMinor($line->amountMinor), Money::ofMinor($line->balance),
            ]);
        }

        return $csv->contents();
    }

    /** @param array<array-key, StatementLine|MoneyItem|StraddlingMatch> $of */
    private static function sum(array $of): int
    {
        return Money::sum(array_map(static fn (StatementLine|MoneyItem|StraddlingMatch $one): Money => Money::ofMinor($one->amountMinor), $of))->minor();
    }
}
