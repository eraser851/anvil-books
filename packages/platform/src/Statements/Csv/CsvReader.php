<?php

namespace Anvil\Platform\Statements\Csv;

use Anvil\Core\Currency;
use Anvil\Platform\Statements\AccountStatement;
use Anvil\Platform\Statements\ReadLimits;
use Anvil\Platform\Statements\StatementAmount;
use Anvil\Platform\Statements\StatementFile;
use Anvil\Platform\Statements\StatementLine;
use Anvil\Platform\Statements\StatementRefusal;
use Anvil\Platform\Statements\StatementRefused;

/**
 * Reads the statement in a CSV file, or any text with its cells parted by
 * semicolons, tabs or vertical bars.
 *
 * With one amount column, the amount is as written. With money out and money in
 * apart, money out is minus and money in is plus; a minus in the money out
 * column is money that came back, unless every amount there has one, which is
 * then only how the bank marks the column.
 *
 * @internal
 */
final class CsvReader
{
    /** Rows allowed above the lines: the headings, and what a bank prints over them. */
    private const ROWS_ABOVE = 50;

    /**
     * @param  string  $text  UTF-8, with LF line ends
     *
     * @throws StatementRefused
     */
    public function read(string $text, string $encoding, ReadLimits $limits, Currency $currency, ?CsvAnswers $answers): StatementFile
    {
        $delimiter = CsvSplitter::delimiter($text);
        [$rows, $more] = CsvSplitter::split($text, $delimiter, $limits->maxLines + self::ROWS_ABOVE);

        if ($more) {
            throw StatementRefused::because(StatementRefusal::TOO_MANY_LINES, limit: $limits->maxLines);
        }

        $sheet = CsvSheet::of($rows, $currency) ?? throw StatementRefused::because(StatementRefusal::NOT_A_STATEMENT);

        if (count($sheet->rows) > $limits->maxLines) {
            throw StatementRefused::because(StatementRefusal::TOO_MANY_LINES, limit: $limits->maxLines);
        }

        if ($sheet->rows === []) {
            throw StatementRefused::because(CsvGuesser::namesColumns($sheet->headings) ? StatementRefusal::NO_LINES : StatementRefusal::NOT_A_STATEMENT);
        }

        $reading = $this->reading($sheet, $delimiter, $currency, $answers);

        if ($reading->asks !== []) {
            return new StatementFile(StatementFile::CSV, $encoding, [], csv: $reading);
        }

        try {
            return $this->statement($sheet, $reading, $encoding, $currency);
        } catch (StatementRefused $refused) {
            // A person may see from the columns that another one was meant.
            throw new StatementRefused($refused->refusal->withCsv($reading));
        }
    }

    private function reading(CsvSheet $sheet, string $delimiter, Currency $currency, ?CsvAnswers $answers): CsvReading
    {
        $firstRows = array_slice($sheet->rows, 0, 5, true);

        if ($answers !== null && $answers->isComplete() && $answers->fits($sheet->headings, $sheet->headingLine !== null)) {
            return new CsvReading($delimiter, $sheet->headingLine, $sheet->linesAbove, $firstRows, $answers->under($sheet->headings), true);
        }

        [$guess, $asks, $formats, $proof] = CsvGuesser::guess($sheet, $currency);

        // No dates and no amounts anywhere: a table of something else, or no table.
        if (in_array(CsvReading::DATE_COLUMN, $asks, true) && in_array(CsvReading::AMOUNT_COLUMN, $asks, true)) {
            throw StatementRefused::because(StatementRefusal::NOT_A_STATEMENT);
        }

        return new CsvReading($delimiter, $sheet->headingLine, $sheet->linesAbove, $firstRows, $guess, false, $asks, $formats, $proof);
    }

    private function statement(CsvSheet $sheet, CsvReading $reading, string $encoding, Currency $currency): StatementFile
    {
        $columns = $reading->columns;
        $index = array_flip($sheet->headings);
        $width = count($sheet->headings);
        $mark = (string) $columns->decimalMark;
        $outIsMarked = $columns->out !== null && $this->everyAmountIsMinus($sheet->column($columns->out), $mark, $currency);
        $lines = [];
        $unreadBalances = 0;

        foreach ($sheet->rows as $fileLine => $cells) {
            if (count($cells) > $width && count(CsvSheet::trimmed($cells)) > $width) {
                throw StatementRefused::because(StatementRefusal::TOO_MANY_CELLS, $fileLine);
            }

            $cell = static fn (?string $column): string => $column === null ? '' : ($cells[$index[$column]] ?? '');
            $orNull = static fn (?string $column): ?string => $cell($column) === '' ? null : $cell($column);
            $date = $columns->dateFormat?->read($cell($columns->date))
                ?? throw StatementRefused::because(StatementRefusal::DATE_NOT_READ, $fileLine, text: $cell($columns->date));
            $amount = $columns->amount !== null
                ? $this->amount($cell($columns->amount), $mark, $currency, $fileLine)
                : $this->amountOfTwo($cell($columns->out), $cell($columns->in), $outIsMarked, $mark, $currency, $fileLine);
            $description = $cell($columns->description);
            $memo = $orNull($columns->memo);

            if ($description === '') {
                [$description, $memo] = [$memo ?? '', null];
            }

            $balance = $cell($columns->balance) === '' ? null : StatementAmount::inTable($cell($columns->balance), $mark, $currency);
            $unreadBalances += $balance === null && $cell($columns->balance) !== '' ? 1 : 0;
            $lines[] = new StatementLine(count($lines) + 1, $fileLine, $date, $amount, $description, $memo, $orNull($columns->checkNumber), balanceMinor: $balance);
        }

        $last = $this->lastByDate($lines);

        return new StatementFile(
            StatementFile::CSV,
            $encoding,
            [new AccountStatement(null, null, null, null, null, $last?->balanceMinor, $last?->balanceMinor === null ? null : $last->date, false, $lines)],
            leftOut: array_filter([StatementFile::BALANCES_NOT_READ => $unreadBalances]),
            csv: $reading,
        );
    }

    private function amount(string $text, string $mark, Currency $currency, int $fileLine): int
    {
        return StatementAmount::inTable($text, $mark, $currency)
            ?? throw StatementRefused::because(StatementRefusal::AMOUNT_NOT_READ, $fileLine, text: $text);
    }

    private function amountOfTwo(string $out, string $in, bool $outIsMarked, string $mark, Currency $currency, int $fileLine): int
    {
        $outMinor = $out === '' ? null : $this->amount($out, $mark, $currency, $fileLine);
        $inMinor = $in === '' ? null : $this->amount($in, $mark, $currency, $fileLine);

        // Neither column filled, or both: which way the money went is not known. Some banks fill the other with 0.00.
        if (($outMinor === null && $inMinor === null) || ($outMinor ?? 0) !== 0 && ($inMinor ?? 0) !== 0) {
            throw StatementRefused::because(StatementRefusal::AMOUNT_NOT_READ, $fileLine, text: trim("{$out} {$in}"));
        }

        return ($outMinor ?? 0) !== 0 ? ($outIsMarked ? $outMinor : -$outMinor) : ($inMinor ?? 0);
    }

    /** @param  array<int, string>  $cells */
    private function everyAmountIsMinus(array $cells, string $mark, Currency $currency): bool
    {
        $some = false;

        foreach ($cells as $cell) {
            $amount = $cell === '' ? 0 : (StatementAmount::inTable($cell, $mark, $currency) ?? 0);

            if ($amount > 0) {
                return false;
            }

            $some = $some || $amount < 0;
        }

        return $some;
    }

    /**
     * The last line by date, whose balance is the statement's. Banks write
     * their files oldest first or newest first; where the dates do not say
     * which, because all are one day, the running balance does. Null when
     * neither can.
     *
     * @param  non-empty-list<StatementLine>  $lines
     */
    private function lastByDate(array $lines): ?StatementLine
    {
        $first = $lines[0];
        $last = $lines[count($lines) - 1];

        if ($first === $last) {
            return $first;
        }

        $newestFirst = $first->date > $last->date;

        if ($first->date === $last->date) {
            $second = $lines[1];

            if ($first->balanceMinor === null || $second->balanceMinor === null) {
                return null;
            }

            $risesDown = $second->balanceMinor === $first->balanceMinor + $second->amountMinor;
            $risesUp = $first->balanceMinor === $second->balanceMinor + $first->amountMinor;

            if ($risesDown === $risesUp) {
                return null;
            }

            $newestFirst = $risesUp;
        }

        $latest = null;

        foreach ($lines as $line) {
            if ($latest === null || $line->date > $latest->date || ($line->date === $latest->date && ! $newestFirst)) {
                $latest = $line;
            }
        }

        return $latest;
    }
}
