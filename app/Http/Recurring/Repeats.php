<?php

namespace App\Http\Recurring;

use App\Models\DocumentVoid;
use App\Models\Expense;
use App\Models\Invoice;
use App\Models\Schedule;
use App\Models\VendorBill;
use Illuminate\Database\Eloquent\Model;

/**
 * "Repeat this" on a bill's, an expense's or an invoice's page
 * (mockups/books-0.12, repeat-this): a new schedule's form filled from it. How
 * often, from when and the name are asked for. It reads the document and
 * changes nothing of it; a void one, and one carried in, which has no lines,
 * are not repeated.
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
            default => null,
        };

        if ($document === null || self::isVoid($kind, $id)) {
            return null;
        }

        $values = ['contact_id' => $document->contact_id, 'account_id' => $document->account_id ?? null, 'method' => $document->method ?? null, 'memo' => $document->memo];
        $lines = $document->lines->map(static fn (Model $line): array => array_intersect_key($line->attributesToArray(), array_flip(
            $kind === Schedule::KIND_INVOICE ? ['item_id', 'description', 'quantity', 'unit_price_minor', 'account_id', 'taxable'] : ['account_id', 'amount_minor', 'memo'],
        )))->values()->all();

        return [
            'form' => ScheduleForm::filledFrom($kind, $values, $lines, $today, $id),
            'label' => $document instanceof Invoice ? $document->number : $document->label(),
            'url' => route(['bill' => 'expenses.bills.show', 'expense' => 'expenses.show', 'invoice' => 'sales.invoice'][$kind], $id),
        ];
    }

    private static function isVoid(string $kind, int $id): bool
    {
        $type = ['bill' => VendorBill::DOCUMENT_TYPE, 'expense' => Expense::DOCUMENT_TYPE, 'invoice' => 'invoice'][$kind];

        return DocumentVoid::query()->where('document_type', $type)->where('document_id', $id)->exists();
    }
}
