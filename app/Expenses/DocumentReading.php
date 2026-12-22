<?php

namespace App\Expenses;

use Anvil\Core\Money;
use App\Ledger\Dates;
use App\Models\DocumentVoid;
use App\Models\Expense;
use App\Models\LedgerEntry;
use App\Models\Receipt;
use App\Models\Transfer;

/**
 * One document read whole, for its own page (the expenses plan's section J):
 * an expense, a vendor refund or a sales tax payment, or a transfer. Its
 * amounts are as it was recorded: a refund's is not turned around here.
 *
 * A void document is read like any other, with its void beside it. What it
 * names, and what names it, are given with their own voids: a void refund is
 * still listed under the expense it named, but gives nothing back, so it does
 * not lower what is left to refund.
 */
final class DocumentReading
{
    public function __construct(private readonly VendorRefunds $refunds) {}

    /**
     *  - document: the row, with its vendor, bank or card account, lines and
     *    their accounts;
     *  - entry: the ledger entry it posted;
     *  - receipts: those kept now; receipts_taken_off: the others, each with
     *    its removal;
     *  - refunds: the vendor refunds that name it, in the order recorded;
     *  - left_to_refund: its amount less those that stand; null where no
     *    refund may name it (it is void, or is not an expense);
     *  - refunded: the expense a refund names;
     *  - copied_from: the voided expense it corrects; copies: the expenses
     *    that correct it.
     *
     * @return array{
     *     document: Expense, entry: LedgerEntry, void: array{date: string, reason: string, entry: LedgerEntry, row: DocumentVoid}|null,
     *     receipts: list<Receipt>, receipts_taken_off: list<Receipt>,
     *     refunds: list<array{document: Expense, date: string, void_date: string|null}>, left_to_refund: Money|null,
     *     refunded: array{document: Expense, date: string, void_date: string|null}|null,
     *     copied_from: array{document: Expense, date: string, void_date: string|null}|null,
     *     copies: list<array{document: Expense, date: string, void_date: string|null}>,
     * }
     */
    public function expense(Expense|int $document): array
    {
        $expense = Expense::query()->with(['lines.account', 'contact', 'account', 'entry', 'refunds', 'refundedExpense', 'copiedFrom'])->findOrFail($document instanceof Expense ? $document->id : $document);
        $void = self::void($expense);
        $copies = Expense::query()->where('copied_from_expense_id', $expense->id)->orderBy('id')->get();

        return [
            'document' => $expense,
            'entry' => $expense->entry,
            'void' => $void,
            ...self::receipts($expense),
            'refunds' => array_values($expense->refunds->map(self::linked(...))->all()),
            'left_to_refund' => $expense->kind === Expense::KIND_EXPENSE && $void === null ? Money::ofMinor($this->refunds->leftToRefund($expense)) : null,
            'refunded' => self::linked($expense->refundedExpense),
            'copied_from' => self::linked($expense->copiedFrom),
            'copies' => array_values($copies->map(self::linked(...))->all()),
        ];
    }

    /**
     * @return array{
     *     document: Transfer, entry: LedgerEntry, void: array{date: string, reason: string, entry: LedgerEntry, row: DocumentVoid}|null,
     *     receipts: list<Receipt>, receipts_taken_off: list<Receipt>,
     * }
     */
    public function transfer(Transfer|int $document): array
    {
        $transfer = Transfer::query()->with(['fromAccount', 'toAccount', 'entry'])->findOrFail($document instanceof Transfer ? $document->id : $document);

        return ['document' => $transfer, 'entry' => $transfer->entry, 'void' => self::void($transfer), ...self::receipts($transfer)];
    }

    /** @return array{date: string, reason: string, entry: LedgerEntry, row: DocumentVoid}|null */
    private static function void(Expense|Transfer $document): ?array
    {
        $void = DocumentVoid::query()->with('reversal')->where('document_type', $document::DOCUMENT_TYPE)->where('document_id', $document->id)->first();

        return $void === null ? null : ['date' => Dates::plain((string) $void->void_date), 'reason' => $void->reason, 'entry' => $void->reversal, 'row' => $void];
    }

    /** @return array{receipts: list<Receipt>, receipts_taken_off: list<Receipt>} in the order they were added */
    private static function receipts(Expense|Transfer $document): array
    {
        [$takenOff, $standing] = Receipt::query()->with('removal')->where('document_type', $document::DOCUMENT_TYPE)->where('document_id', $document->id)->orderBy('id')->get()
            ->partition(static fn (Receipt $receipt): bool => $receipt->removal !== null);

        return ['receipts' => array_values($standing->all()), 'receipts_taken_off' => array_values($takenOff->all())];
    }

    /** @return ($document is null ? null : array{document: Expense, date: string, void_date: string|null}) */
    private static function linked(?Expense $document): ?array
    {
        return $document === null ? null : ['document' => $document, 'date' => Dates::plain((string) $document->expense_date), 'void_date' => self::void($document)['date'] ?? null];
    }
}
