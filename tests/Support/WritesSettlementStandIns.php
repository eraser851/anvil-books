<?php

namespace Tests\Support;

use App\Invoicing\DocumentVoids;
use App\Ledger\EntryInput;
use App\Ledger\LineInput;
use App\Ledger\Posting;
use App\Ledger\Source;
use App\Models\LedgerEntry;
use Illuminate\Support\Facades\DB;

/**
 * Documents written straight into their tables, without their services:
 * payments, refunds and applications made without the checks of
 * CustomerPayments, CustomerRefunds and CreditApplications (their voids are
 * DocumentVoids' own, since only a document's void reverses its entry), for
 * tests that need the rows those leave behind and not the services themselves
 * (CreditNotesAndVoidsTest; one of its applications is one no service makes,
 * a customer's credit applied to another customer's invoice). Each posts its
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

    /**
     * A void of a payment, refund or write-off, made by DocumentVoids: the ledger reverses an entry a
     * document posted only through its document's own void (App\Ledger\Checks\EntriesCorrectedFromTheirDocument).
     */
    protected function voidStandIn(string $documentType, int $documentId, string $date, string $reason, ?string $requestKey = null): LedgerEntry
    {
        $key = $requestKey ?? md5("void {$documentType} {$documentId}");
        $void = match ($documentType) {
            'customer_payment' => app(DocumentVoids::class)->voidPayment($documentId, $date, $reason, $key),
            'customer_refund' => app(DocumentVoids::class)->voidRefund($documentId, $date, $reason, $key),
            'write_off' => app(DocumentVoids::class)->voidWriteOff($documentId, $date, $reason, $key),
        };

        return LedgerEntry::query()->findOrFail($void->reversal_entry_id);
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
