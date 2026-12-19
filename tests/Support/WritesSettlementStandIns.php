<?php

namespace Tests\Support;

use App\Ledger\EntryInput;
use App\Ledger\LineInput;
use App\Ledger\Posting;
use App\Ledger\Reversal;
use App\Ledger\Source;
use App\Models\LedgerEntry;
use Illuminate\Support\Facades\DB;

/**
 * Documents written straight into their tables, without their services:
 * the write-off, whose service is step 10's, and payments, refunds, their
 * voids and applications made without the checks of CustomerPayments,
 * CustomerRefunds, CreditApplications and DocumentVoids, for tests that need
 * the rows those leave behind and not the services themselves. Each posts its
 * entry through the ledger's Posting, as section G says, and writes its row
 * and its applications shaped as section K says. A refund written here draws
 * on no credit (no row of refund_draws).
 */
trait WritesSettlementStandIns
{
    /**
     * A customer payment into 1010, with its applications.
     *
     * @param  list<array{0: int, 1: int}>  $applications  [invoice id, amount]
     * @return int the payment's id
     */
    protected function paymentStandIn(int $contactId, string $date, int $amount, array $applications = [], ?string $memo = null, string $method = 'check', ?string $reference = null): int
    {
        $id = (int) DB::table('customer_payments')->max('id') + 1;
        $entry = app(Posting::class)->post(new EntryInput(
            new Source('customer_payment', $id, 'received'), $date, $memo ?? "Payment {$id}", 'customer_payment',
            [new LineInput('1010', $amount), new LineInput('1200', -$amount, $contactId)],
        ));
        $key = md5("payment {$id}");

        DB::table('customer_payments')->insert([
            'id' => $id, 'contact_id' => $contactId, 'payment_date' => $date, 'amount_minor' => $amount, 'method' => $method, 'reference' => $reference,
            'account_id' => (int) DB::table('ledger_accounts')->where('code', '1010')->value('id'), 'memo' => null, 'entry_id' => $entry->id,
            'request_key' => $key, 'recorded_at' => $date.' 12:00:00', 'recorded_by' => 1,
        ]);

        foreach ($applications as [$invoiceId, $applied]) {
            $this->applicationStandIn($invoiceId, 'payment', $id, $applied, $date, $key);
        }

        return $id;
    }

    /** A refund to a customer out of 1010. @return int the refund's id */
    protected function refundStandIn(int $contactId, string $date, int $amount, ?string $memo = null, string $method = 'check', ?string $reference = null): int
    {
        $id = (int) DB::table('customer_refunds')->max('id') + 1;
        $entry = app(Posting::class)->post(new EntryInput(
            new Source('customer_refund', $id, 'paid'), $date, $memo ?? "Refund {$id}", 'customer_refund',
            [new LineInput('1200', $amount, $contactId), new LineInput('1010', -$amount)],
        ));

        DB::table('customer_refunds')->insert([
            'id' => $id, 'contact_id' => $contactId, 'refund_date' => $date, 'amount_minor' => $amount, 'account_id' => (int) DB::table('ledger_accounts')->where('code', '1010')->value('id'),
            'method' => $method, 'reference' => $reference, 'memo' => null, 'entry_id' => $entry->id, 'request_key' => md5("refund {$id}"), 'recorded_at' => $date.' 12:00:00', 'recorded_by' => 1,
        ]);

        return $id;
    }

    /** A write-off of an invoice's open balance to 6090, with its application. @return int the write-off's id */
    protected function writeOffStandIn(int $invoiceId, string $date, int $amount, string $reason = 'Written off', ?string $memo = null): int
    {
        $id = (int) DB::table('write_offs')->max('id') + 1;
        $contactId = (int) DB::table('invoices')->where('id', $invoiceId)->value('contact_id');
        $entry = app(Posting::class)->post(new EntryInput(
            new Source('write_off', $id, 'written_off'), $date, $memo ?? "Write-off {$id}", 'write_off',
            [new LineInput('6090', $amount), new LineInput('1200', -$amount, $contactId)],
        ));
        $key = md5("write-off {$id}");

        DB::table('write_offs')->insert([
            'id' => $id, 'invoice_id' => $invoiceId, 'write_off_date' => $date, 'amount_minor' => $amount, 'account_id' => (int) DB::table('ledger_accounts')->where('code', '6090')->value('id'),
            'reason' => $reason, 'entry_id' => $entry->id, 'request_key' => $key, 'recorded_at' => $date.' 12:00:00', 'recorded_by' => 1,
        ]);
        $this->applicationStandIn($invoiceId, 'write_off', $id, $amount, $date, $key);

        return $id;
    }

    /** A void of a payment, refund or write-off: the framework's Reversal of its entry and a row of voids (no releases). */
    protected function voidStandIn(string $documentType, int $documentId, string $date, string $reason, string $memo, ?string $requestKey = null): LedgerEntry
    {
        $table = ['customer_payment' => 'customer_payments', 'customer_refund' => 'customer_refunds', 'write_off' => 'write_offs'][$documentType];
        $reversal = app(Reversal::class)->reverse((int) DB::table($table)->where('id', $documentId)->value('entry_id'), $date, $memo);

        DB::table('voids')->insert([
            'document_type' => $documentType, 'document_id' => $documentId, 'void_date' => $date, 'reason' => $reason, 'reversal_entry_id' => $reversal->id,
            'request_key' => $requestKey ?? md5("void {$documentType} {$documentId}"), 'voided_at' => $date.' 12:00:00', 'voided_by' => 1,
        ]);

        return $reversal;
    }

    /** One application row, as applying credit will write it. @return int its id */
    protected function applicationStandIn(int $invoiceId, string $fromType, int $fromId, int $amount, string $date, ?string $key = null): int
    {
        return (int) DB::table('applications')->insertGetId([
            'invoice_id' => $invoiceId, 'from_type' => $fromType, 'from_id' => $fromId, 'amount_minor' => $amount, 'applied_date' => $date,
            'reason' => null, 'releases_application_id' => null, 'request_key' => $key, 'recorded_at' => $date.' 12:00:00', 'recorded_by' => 1,
        ]);
    }
}
