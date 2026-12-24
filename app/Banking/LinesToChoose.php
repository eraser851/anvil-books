<?php

namespace App\Banking;

use App\Models\BankLine;
use App\Models\BankStart;
use App\Models\BankStartItem;
use App\Models\LedgerLine;
use Illuminate\Database\Eloquent\Builder;

/**
 * What a match may be made of, for the page where it is chosen by hand: an
 * account's bank lines and its lines in the books that no standing match
 * holds, of some days, and whatever is chosen already, whenever it is dated.
 * What the bank start left outstanding is always there. It only reads,
 * plainly; BankMatches judges what is chosen.
 */
final class LinesToChoose
{
    /** The most of one side that is listed. */
    public const SHOWN = 200;

    public function __construct(
        private readonly BankStartReading $starts,
        private readonly BankLineReading $lines,
        private readonly BankMatchReading $matches,
    ) {}

    /**
     * @param  list<int>  $chosen  ids that are listed whatever their date
     * @return array{rows: list<BankLine>, more: bool}
     */
    public function bank(BankStart $start, string $from, string $to, array $chosen): array
    {
        $rows = $this->matches->unmatched($this->lines->counting($start), BankMatchReading::BANK_LINE)
            ->where(static fn (Builder $query): Builder => $query->whereBetween('line_date', [$from, $to])->orWhereIn('id', $chosen))
            ->orderBy('line_date')->orderBy('id')->limit(self::SHOWN + count($chosen) + 1)->get();

        return self::shown(array_values($rows->all()), static fn (BankLine $line): bool => in_array($line->id, $chosen, true));
    }

    /**
     * @param  list<int>  $chosenLines  ids of ledger lines that are listed whatever their date
     * @param  list<int>  $chosenItems  ids of the start's items, the same
     * @return array{rows: list<MoneyItem>, more: bool} in date order, the start's items first
     */
    public function books(BankStart $start, string $from, string $to, array $chosenLines, array $chosenItems): array
    {
        $items = $this->matches->unmatched(BankStartItem::query()->where('bank_start_items.bank_start_id', $start->id), BankMatchReading::START_ITEM)
            ->with('ledgerLine.entry')->orderBy('id')->get()->map(static fn (BankStartItem $item): MoneyItem => MoneyItem::ofStartItem($item))->all();
        usort($items, static fn (MoneyItem $a, MoneyItem $b): int => strcmp($a->date, $b->date));
        $lines = $this->matches->unmatched($this->starts->openLines($start), BankMatchReading::MONEY_LINE)
            ->where(static fn (Builder $query): Builder => $query->whereBetween('ledger_lines.entry_date', [$from, $to])->orWhereIn('ledger_lines.id', $chosenLines))
            ->with('entry')->orderBy('ledger_lines.entry_date')->orderBy('ledger_lines.id')->limit(self::SHOWN + count($chosenLines) + 1)->get();

        return self::shown(
            [...$items, ...array_values($lines->map(static fn (LedgerLine $line): MoneyItem => MoneyItem::ofLine($line))->all())],
            static fn (MoneyItem $item): bool => $item->isStartItem() ? in_array($item->startItemId, $chosenItems, true) : in_array($item->ledgerLineId, $chosenLines, true),
        );
    }

    /**
     * What an answer names in the books, each by its token (BankSuggestions gives ids alone).
     *
     * @param  list<int>  $lines
     * @param  list<int>  $items
     * @return array{lines: array<int, MoneyItem>, items: array<int, MoneyItem>}
     */
    public function named(array $lines, array $items): array
    {
        $found = ['lines' => [], 'items' => []];

        foreach (array_chunk($lines, 500) as $some) {
            $found['lines'] += LedgerLine::query()->with('entry')->whereIn('id', $some)->get()->mapWithKeys(static fn (LedgerLine $line): array => [$line->id => MoneyItem::ofLine($line)])->all();
        }

        foreach (array_chunk($items, 500) as $some) {
            $found['items'] += BankStartItem::query()->with('ledgerLine.entry')->whereIn('id', $some)->get()->mapWithKeys(static fn (BankStartItem $item): array => [$item->id => MoneyItem::ofStartItem($item)])->all();
        }

        return $found;
    }

    /**
     * @template T of object
     *
     * @param  list<T>  $rows
     * @param  \Closure(T): bool  $chosen
     * @return array{rows: list<T>, more: bool}
     */
    private static function shown(array $rows, \Closure $chosen): array
    {
        $listed = [];
        $left = self::SHOWN;

        foreach ($rows as $row) {
            if ($chosen($row) || $left-- > 0) {
                $listed[] = $row;
            }
        }

        return ['rows' => $listed, 'more' => count($listed) < count($rows)];
    }
}
