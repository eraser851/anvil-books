<?php

namespace App\Http\Recurring;

use App\Models\DocumentVoid;
use App\Models\Expense;
use App\Models\Invoice;
use App\Models\JournalDraft;
use App\Models\LedgerEntry;
use App\Models\Schedule;
use App\Models\VendorBill;
use Illuminate\Database\Eloquent\Model;

/**
 * "Repeat this" on a bill's, an expense's, an invoice's or a journal entry's page
 * (mockups/books-0.12, repeat-this): a new schedule's form filled from it. How
 * often, from when and the name are asked for. It reads the document and
 * changes nothing of it; a void one, and one carried in, which has no lines,
 * are not repeated. Nor is an entry that another document owns (a bill's, a
 * void's, the opening one), a reversal, or an entry reversed by hand, which is
 * a mistake put right as a void is. One posted with "Reverse on" is repeated:
 * it was to be reversed from the start.
 */
final class Repeats
{
    /**
     * @return array{form: ScheduleForm, label: string, url: string}|null null when there is no such document to repeat
     */
    public static function of(string $kind, int $id, string $today): ?array
    {
        $document = match ($kind) {
            Schedule::KIND_BILL => VendorBill::query()->where('kind', VendorBill::KIND_BILL)->with('lines')->find($id),
            Schedule::KIND_EXPENSE => Expense::query()->where('kind', Expense::KIND_EXPENSE)->with('lines')->find($id),
            Schedule::KIND_INVOICE => Invoice::query()->where('kind', 'invoice')->with('lines')->find($id),
            Schedule::KIND_JOURNAL => LedgerEntry::query()->with('lines')->find($id),
            default => null,
        };

        if ($document === null || ($document instanceof LedgerEntry ? ! self::entryAsks($document) : self::isVoid($kind, $id))) {
            return null;
        }

        $values = ['contact_id' => $document->contact_id, 'account_id' => $document->account_id ?? null, 'method' => $document->method ?? null, 'memo' => $document->memo];
        $lines = $document->lines->map(static fn (Model $line): array => array_intersect_key($line->attributesToArray(), array_flip(
            match ($kind) {
                Schedule::KIND_INVOICE => ['item_id', 'description', 'quantity', 'unit_price_minor', 'account_id', 'taxable'],
                Schedule::KIND_JOURNAL => ['account_id', 'amount_minor', 'contact_id', 'memo'],
                default => ['account_id', 'amount_minor', 'memo'],
            },
        )))->values()->all();

        return [
            'form' => ScheduleForm::filledFrom($kind, $values, $lines, $today, $id),
            'label' => $document instanceof Invoice || $document instanceof LedgerEntry ? $document->number : $document->label(),
            'url' => route(['bill' => 'expenses.bills.show', 'expense' => 'expenses.show', 'invoice' => 'sales.invoice', 'journal' => 'journal.entry'][$kind], $id),
        ];
    }

    /** Whether a posted entry's page offers "Repeat this". */
    public static function entryAsks(LedgerEntry $entry): bool
    {
        if ($entry->source_type !== 'journal_draft') {
            return false;
        }

        return ! $entry->reversedBy()->exists() || JournalDraft::query()->whereKey($entry->source_id)->whereNotNull('reverse_on')->exists();
    }

    private static function isVoid(string $kind, int $id): bool
    {
        $type = ['bill' => VendorBill::DOCUMENT_TYPE, 'expense' => Expense::DOCUMENT_TYPE, 'invoice' => 'invoice'][$kind];

        return DocumentVoid::query()->where('document_type', $type)->where('document_id', $id)->exists();
    }
}
