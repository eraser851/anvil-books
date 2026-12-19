<?php

namespace App\Invoicing;

use App\Ledger\EntrySources;
use App\Models\CreditNote;
use App\Models\Invoice;
use App\Models\WriteOff;
use Illuminate\Support\Facades\DB;

/**
 * Invoicing's source types in the ledger's registry of entry sources
 * (App\Ledger\EntrySources), so the journal and an entry's page say
 * "Invoice INV-1045", "Payment 3" or "Void of INV-1049". An issued invoice
 * links to its page; a source with no page of its own is named without a link.
 */
final class InvoicingSources
{
    public static function register(EntrySources $sources): void
    {
        $sources->register(
            Invoices::SOURCE_TYPE,
            static fn (array $ids): array => array_map(
                static fn (string $number): array => ['before' => 'Invoice', 'name' => $number],
                Invoice::query()->whereIn('id', $ids)->orderBy('id')->pluck('number', 'id')->all(),
            ),
            'sales.invoice',
            'invoice',
            'by a void or a credit note',
        );

        $sources->register(
            CreditNotes::SOURCE_TYPE,
            static fn (array $ids): array => array_map(
                static fn (string $number): array => ['before' => 'Credit note', 'name' => $number],
                CreditNote::query()->whereIn('id', $ids)->orderBy('id')->pluck('number', 'id')->all(),
            ),
            null,
            'credit note',
            'by a void',
        );

        $sources->register(
            CustomerPayments::SOURCE_TYPE,
            static fn (array $ids): array => self::numbered('customer_payments', $ids, 'Payment'),
            null,
            'payment',
            'by a void',
        );

        $sources->register(
            CustomerRefunds::SOURCE_TYPE,
            static fn (array $ids): array => self::numbered('customer_refunds', $ids, 'Refund'),
            null,
            'refund',
            'by a void',
        );

        $sources->register(
            WriteOffs::SOURCE_TYPE,
            static function (array $ids): array {
                $writeOffs = WriteOff::query()->whereIn('id', $ids)->orderBy('id')->pluck('invoice_id', 'id')->all();
                $numbers = Invoice::query()->whereIn('id', array_values($writeOffs) ?: [0])->orderBy('id')->pluck('number', 'id')->all();

                return array_map(static fn (int $invoiceId): array => ['before' => 'Write-off of', 'name' => (string) ($numbers[$invoiceId] ?? '')], $writeOffs);
            },
            null,
            'write-off',
            'by undoing it',
            'Undoing of the write-off of',
        );
    }

    /**
     * "Payment 3": a document known by its id.
     *
     * @param  list<int>  $ids
     * @return array<int, array{before: string, name: string}>
     */
    private static function numbered(string $table, array $ids, string $word): array
    {
        $names = [];

        foreach (DB::table($table)->whereIn('id', $ids)->orderBy('id')->pluck('id') as $id) {
            $names[(int) $id] = ['before' => '', 'name' => "{$word} {$id}"];
        }

        return $names;
    }
}
