<?php

namespace App\Expenses;

use App\Ledger\EntrySources;
use App\Models\Expense;
use App\Models\Transfer;

/**
 * Expenses' source types in the ledger's registry of entry sources
 * (App\Ledger\EntrySources), so the journal and an entry's page say "Expense
 * 14", "Refund 7", "Tax payment 21" or "Transfer 3". The first three open the
 * document's page; a transfer has none yet, so its words are not a link.
 *
 * Each entry is reversed only by its document's own void, made by ExpenseVoids:
 * the ledger refuses every other reversal of it.
 */
final class ExpenseSources
{
    public static function register(EntrySources $sources): void
    {
        $voiding = static fn (int $entryId): bool => ExpenseVoids::isVoiding($entryId);
        $expenses = static fn (array $ids): array => Expense::query()->whereIn('id', $ids)->orderBy('id')->get(['id', 'kind'])
            ->mapWithKeys(static fn (Expense $document): array => [$document->id => ['before' => '', 'name' => $document->label()]])->all();
        $transfers = static fn (array $ids): array => Transfer::query()->whereIn('id', $ids)->orderBy('id')->get(['id'])
            ->mapWithKeys(static fn (Transfer $transfer): array => [$transfer->id => ['before' => '', 'name' => $transfer->label()]])->all();

        $sources->register(Expenses::SOURCE_TYPE, $expenses, 'expenses.show', 'expense', 'by a void', 'Void of', $voiding);
        $sources->register(VendorRefunds::SOURCE_TYPE, $expenses, 'expenses.show', 'vendor refund', 'by a void', 'Void of', $voiding);
        $sources->register(SalesTaxPayments::SOURCE_TYPE, $expenses, 'expenses.show', 'sales tax payment', 'by a void', 'Void of', $voiding);
        $sources->register(Transfers::SOURCE_TYPE, $transfers, null, 'transfer', 'by a void', 'Void of', $voiding);
    }
}
