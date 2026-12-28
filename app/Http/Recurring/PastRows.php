<?php

namespace App\Http\Recurring;

use Anvil\Core\Clock;
use App\Invoicing\InvoiceArithmetic;
use App\Ledger\Dates;
use App\Models\DocumentVoid;
use App\Models\Expense;
use App\Models\InvoiceDraft;
use App\Models\JournalDraft;
use App\Models\LedgerEntry;
use App\Models\LockChange;
use App\Models\Schedule;
use App\Models\VendorBill;
use App\Recurring\PastAnswer;
use App\Recurring\ScheduleHistory;

/**
 * A schedule's past dates as its page draws them (mockups/books-0.12:
 * schedule-rent, schedule-reversed, schedule-retired): a row for each answer,
 * with where its document is, what became of it, its own date when that is not
 * the date due, and its amount. It only reads.
 */
final class PastRows
{
    public function __construct(private readonly ScheduleHistory $history) {}

    /**
     * @return list<array{date: string, again: bool, answer: PastAnswer, on: string, url: string|null, dated: string|null, closed: bool, amount: int|null, void: array{date: string, entry: LedgerEntry|null}|null, reversedBy: LedgerEntry|null}>
     */
    public function of(Schedule $schedule): array
    {
        $rows = [];
        $locks = LockChange::query()->orderBy('changed_at')->orderBy('id')->get();

        foreach ($this->history->of($schedule) as $past) {
            foreach ($past->answers as $place => $answer) {
                $row = $answer->occurrence;
                $dated = self::dated($answer);
                $through = $locks->filter(static fn (LockChange $change): bool => $change->changed_at->lessThanOrEqualTo($row->recorded_at))->last()?->closed_through;
                $rows[] = [
                    'date' => $past->dueDate,
                    'again' => $place > 0,
                    'answer' => $answer,
                    'on' => Clock::local($row->recorded_at)->format('Y-m-d'),
                    'url' => self::url($answer),
                    'dated' => $dated === $past->dueDate ? null : $dated,
                    'closed' => $through !== null && $past->dueDate <= Dates::plain((string) $through),
                    'amount' => self::amount($answer),
                    'void' => $answer->state === PastAnswer::VOID ? self::void($answer) : null,
                    'reversedBy' => $answer->document instanceof JournalDraft ? $answer->document->postedEntry?->reversedBy : null,
                ];
            }
        }

        return $rows;
    }

    /** Where the page of what an answer names is, or null for a skip and a draft that is gone. */
    public static function url(PastAnswer $answer): ?string
    {
        $document = $answer->document;

        return match (true) {
            $document instanceof VendorBill => route('expenses.bills.show', $document),
            $document instanceof Expense => route('expenses.show', $document),
            $document instanceof InvoiceDraft => $document->issued_invoice_id === null ? route('sales.drafts.edit', $document) : route('sales.invoice', $document->issued_invoice_id),
            $document instanceof JournalDraft => $document->posted_entry_id === null ? route('journal.edit', $document) : route('journal.entry', $document->posted_entry_id),
            default => null,
        };
    }

    private static function dated(PastAnswer $answer): ?string
    {
        $document = $answer->document;
        $date = match (true) {
            $document instanceof VendorBill => $document->bill_date,
            $document instanceof Expense => $document->expense_date,
            $document instanceof InvoiceDraft => $document->issuedInvoice->issue_date ?? $document->issue_date,
            $document instanceof JournalDraft => $document->postedEntry->entry_date ?? $document->entry_date,
            default => null,
        };

        return $date === null ? null : Dates::plain((string) $date);
    }

    /** In cents: an invoice's before sales tax, as the schedule's is, and an entry's the total of its debits; null when there is none, or not all of it. */
    private static function amount(PastAnswer $answer): ?int
    {
        $document = $answer->document;

        if ($document instanceof InvoiceDraft) {
            return $document->issuedInvoice->subtotal_minor ?? self::ofADraft($document);
        }

        if ($document instanceof JournalDraft) {
            return (int) ($document->postedEntry ?? $document)->lines()->where('amount_minor', '>', 0)->sum('amount_minor');
        }

        return $document instanceof VendorBill ? $document->total_minor : $document?->amount_minor;
    }

    private static function ofADraft(InvoiceDraft $draft): ?int
    {
        $figures = InvoiceArithmetic::figures(array_values($draft->lines()->orderBy('line_no')->get()->map(static fn ($line): array => [
            'quantity' => $line->quantity, 'unit_price_minor' => $line->unit_price_minor, 'taxable' => $line->taxable, 'account_id' => $line->account_id,
        ])->all()), false, null);

        return $figures->complete && ! $figures->tooLarge ? $figures->subtotalMinor : null;
    }

    /** @return array{date: string, entry: LedgerEntry|null} */
    private static function void(PastAnswer $answer): array
    {
        $row = $answer->occurrence;
        $document = $answer->document;
        [$type, $id] = $document instanceof InvoiceDraft ? ['invoice', $document->issued_invoice_id] : [(string) $row->document_type, $row->document_id];
        $void = DocumentVoid::query()->with('reversal')->where('document_type', $type)->where('document_id', $id)->firstOrFail();

        return ['date' => Dates::plain((string) $void->void_date), 'entry' => $void->reversal];
    }
}
