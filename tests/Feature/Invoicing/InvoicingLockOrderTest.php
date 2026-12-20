<?php

namespace Tests\Feature\Invoicing;

use App\Invoicing\CreditApplications;
use App\Invoicing\CreditNotes;
use App\Invoicing\CustomerPayments;
use App\Invoicing\CustomerRefunds;
use App\Invoicing\DocumentNumbers;
use App\Invoicing\DocumentVoids;
use App\Invoicing\Settlements;
use App\Invoicing\WriteOffs;
use App\Ledger\Sequences;
use App\Models\Invoice;
use Closure;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\ReplaysLarkspurInvoicing;
use Tests\TestCase;

/**
 * The lock order of every invoicing write, as far as one engine can show it:
 * each writer that takes a request key holds the ledger (the journal
 * sequence's row) before it reads the key, so two copies of one form wait
 * for each other and the second finds the first (the invoicing plan's
 * section K). A credit note reads its key once the credit note sequence is
 * held, which every writer of credit_notes takes first, and holds the ledger
 * after it (CreditNotes::issue()). Read from the queries each write sends, so it holds on SQLite
 * too, where the locks themselves are not taken; that two writes at once
 * really wait is SettlementConcurrencyTest's and
 * VoidAndCreditNoteConcurrencyTest's, on MySQL and MariaDB.
 */
class InvoicingLockOrderTest extends TestCase
{
    use ReplaysLarkspurInvoicing;
    use RunsOnEngines;

    private const DATE = '2027-05-03';

    /** The write's queries, in order. @return list<array{0: string, 1: array<int, mixed>}> */
    private function queriesOf(Closure $write): array
    {
        $queries = [];
        DB::listen(static function (QueryExecuted $query) use (&$queries): void {
            $queries[] = [strtolower($query->sql), $query->bindings];
        });

        $write();
        DB::getEventDispatcher()->forget(QueryExecuted::class);

        return $queries;
    }

    /** $held: the sequence whose row serializes this writer (the journal's, the ledger, unless said). */
    private function assertTheKeyIsReadUnderTheLedgersLock(string $what, string $key, Closure $write, string $held = Sequences::JOURNAL): void
    {
        $queries = $this->queriesOf($write);
        $ledger = null;
        $keyRead = null;

        foreach ($queries as $at => [$sql, $bindings]) {
            if ($ledger === null && str_contains($sql, 'sequences') && in_array($held, $bindings, true)) {
                $ledger = $at;
            }

            if ($keyRead === null && in_array($key, $bindings, true)) {
                $keyRead = $at;
            }
        }

        $this->assertNotNull($ledger, "{$what} holds the {$held} sequence");
        $this->assertNotNull($keyRead, "{$what} reads its request key");
        $this->assertGreaterThan($ledger, $keyRead, "{$what} reads its request key only once the {$held} sequence is held");
    }

    public function test_every_writer_reads_its_request_key_only_once_the_ledger_is_held(): void
    {
        $this->replayLarkspurInvoicing();
        $this->travelTo(self::DATE.' 10:00:00');
        $settlements = app(Settlements::class);
        $invoice = Invoice::query()->where('kind', Invoice::KIND_INVOICE)->orderBy('id')->get()
            ->first(static fn (Invoice $invoice): bool => $settlements->lowestOpenBalanceFrom($invoice, self::DATE) >= 1000);
        $this->assertNotNull($invoice, 'the fixture has an invoice open by $10.00 or more on May 3');
        $contact = $invoice->contact_id;
        $bank = (int) DB::table('customer_payments')->orderBy('id')->value('account_id');
        $line = DB::table('invoice_lines')->where('invoice_id', $invoice->id)->orderBy('line_no')->first();

        $this->assertTheKeyIsReadUnderTheLedgersLock('a payment', $key = md5('lock order payment'), fn () => app(CustomerPayments::class)->record(
            ['contact_id' => $contact, 'payment_date' => self::DATE, 'amount_minor' => 5000, 'method' => 'check', 'reference' => null, 'account_id' => $bank, 'memo' => null, 'applications' => [], 'keep_credit' => true], $key,
        ));
        $this->assertTheKeyIsReadUnderTheLedgersLock('applying credit', $key = md5('lock order credit'), fn () => app(CreditApplications::class)->apply(
            $contact, ['applied_date' => self::DATE, 'applications' => [['invoice_id' => $invoice->id, 'amount_minor' => 100]]], $key,
        ));
        $this->assertTheKeyIsReadUnderTheLedgersLock('a refund', $key = md5('lock order refund'), fn () => app(CustomerRefunds::class)->pay(
            $contact, ['refund_date' => self::DATE, 'amount_minor' => 100, 'account_id' => $bank, 'method' => 'check', 'reference' => null, 'memo' => null], $key,
        ));
        $refund = (int) DB::table('customer_refunds')->where('request_key', $key)->value('id');
        $this->assertTheKeyIsReadUnderTheLedgersLock('a credit note', $key = md5('lock order credit note'), fn () => app(CreditNotes::class)->issue(
            $invoice->id, ['credit_date' => self::DATE, 'reason' => 'Lock order', 'lines' => [['item_id' => null, 'description' => 'Credit', 'quantity' => '1', 'unit_price_minor' => 100, 'account_id' => $line->account_id, 'taxable' => false]]], $key,
        ), DocumentNumbers::CREDIT_NOTE);
        $this->assertTheKeyIsReadUnderTheLedgersLock('a write-off', $key = md5('lock order write-off'), fn () => app(WriteOffs::class)->record(
            $invoice->id, ['write_off_date' => self::DATE, 'reason' => 'Cannot be collected'], $key,
        ));
        $this->assertTheKeyIsReadUnderTheLedgersLock('a void', $key = md5('lock order void'), fn () => app(DocumentVoids::class)->voidRefund(
            $refund, self::DATE, 'Entered twice', $key,
        ));
    }
}
