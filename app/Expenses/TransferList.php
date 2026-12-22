<?php

namespace App\Expenses;

use Anvil\Core\Money;
use App\Ledger\Dates;
use App\Models\LedgerAccount;
use App\Models\Transfer;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The transfers list (the expenses plan's section J): money moved between the
 * business's own accounts, by the transfer's own date, newest first, PER_PAGE
 * to a page. A void one is left out, whatever the date of its void, unless
 * voids are shown; then it has its void's date. There is no total: a transfer
 * is not money out, and money moved there and back would count twice.
 */
final class TransferList
{
    public const PER_PAGE = 50;

    /**
     * $voids is how many void ones the dates hold, shown or left out.
     *
     * @return array{
     *     rows: list<array{id: int, label: string, date: string, from: LedgerAccount, to: LedgerAccount, amount: Money, reference: string|null, memo: string|null, receipts: int, void_date: string|null}>,
     *     count: int, voids: int, page: int, last_page: int,
     * }
     *
     * @throws InvalidArgumentException a date that is not one, or a range that ends before it starts
     */
    public function read(?string $from = null, ?string $to = null, bool $showVoids = false, int $page = 1): array
    {
        $dates = new ExpenseFilter($from, $to);
        $matching = static fn (): Builder => DB::table('transfers')
            ->leftJoin('voids', static function ($join): void {
                $join->on('voids.document_id', '=', 'transfers.id')->where('voids.document_type', '=', Transfer::DOCUMENT_TYPE);
            })
            ->when($dates->from !== null, static fn (Builder $query) => $query->where('transfers.transfer_date', '>=', $dates->from))
            ->when($dates->to !== null, static fn (Builder $query) => $query->where('transfers.transfer_date', '<=', $dates->to));
        $listed = static fn (): Builder => $matching()->when(! $showVoids, static fn (Builder $query) => $query->whereNull('voids.id'));

        $count = $listed()->count();
        $lastPage = max(1, (int) ceil($count / self::PER_PAGE));
        $page = min(max(1, $page), $lastPage);
        $voidDates = $listed()->orderByDesc('transfers.transfer_date')->orderByDesc('transfers.id')->offset(($page - 1) * self::PER_PAGE)->limit(self::PER_PAGE)->pluck('voids.void_date', 'transfers.id')->all();
        $transfers = Transfer::query()->with(['fromAccount', 'toAccount'])->whereIn('id', array_keys($voidDates))->get()->keyBy('id');
        $receipts = ExpenseRows::standingReceipts(Transfer::DOCUMENT_TYPE)->whereIn('receipts.document_id', array_keys($voidDates))->groupBy('receipts.document_id')
            ->select('receipts.document_id', DB::raw('COUNT(*) AS receipts'))->pluck('receipts', 'document_id')->all();
        $rows = [];

        foreach ($voidDates as $id => $voidDate) {
            $transfer = $transfers[$id];
            $rows[] = [
                'id' => $transfer->id,
                'label' => $transfer->label(),
                'date' => Dates::plain((string) $transfer->transfer_date),
                'from' => $transfer->fromAccount,
                'to' => $transfer->toAccount,
                'amount' => $transfer->amount(),
                'reference' => $transfer->reference,
                'memo' => $transfer->memo,
                'receipts' => (int) ($receipts[$id] ?? 0),
                'void_date' => $voidDate === null ? null : Dates::plain((string) $voidDate),
            ];
        }

        return ['rows' => $rows, 'count' => $count, 'voids' => $matching()->whereNotNull('voids.id')->count(), 'page' => $page, 'last_page' => $lastPage];
    }
}
