<?php

namespace Tests\Feature\Invoicing;

use App\Invoicing\CarriedIn;
use App\Invoicing\CreditApplications;
use App\Invoicing\CustomerPayments;
use App\Invoicing\CustomerRefunds;
use App\Invoicing\InvoiceDrafts;
use App\Invoicing\Invoices;
use App\Invoicing\Settlements;
use App\Invoicing\WriteOffs;
use App\Ledger\Refused;
use App\Models\CustomerPayment;
use App\Models\Invoice;
use App\Models\InvoiceApplication;
use App\Models\LedgerEntry;
use App\Models\WriteOff;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\SetsUpLarkspurInvoicing;
use Tests\TestCase;

/**
 * Payments, refunds and applied credit at once, where the engine allows it
 * (MySQL and MariaDB; SQLite lets one writer in at a time, so every test here
 * is skipped on it), in the style of InvoiceConcurrencyTest: the first runs
 * inside an open transaction on the default connection; a second connection
 * tries at the same time and must wait (its lock wait is cut to one second);
 * once the first commits, the second goes ahead and sees what the first did.
 *
 * Covered: the same payment form sent twice at once (one payment, one entry);
 * two payments to the same invoice at once (the second waits on the
 * customer's row, then sees the first's application and is refused, never
 * applying more than is open); a refund and an application of the same
 * credit at once (the second waits, then is refused: the credit is never
 * spent twice); the same write-off sent twice at once (one write-off, one
 * entry); a write-off and a payment of the same invoice at once, either
 * first (the second waits on the customer's row, then is refused: never
 * both); two carried-in credits at once (the second waits on the credit note
 * sequence, then takes the next number).
 */
class SettlementConcurrencyTest extends TestCase
{
    use RunsOnEngines;
    use SetsUpLarkspurInvoicing;

    private const SECOND = 'second_writer';

    private Invoice $invoice;

    private function books(): void
    {
        $this->requireMysqlFamily();
        $this->setUpLarkspurInvoicing(withCarriedIn: true);
        $this->travelTo('2027-02-12 12:00:00');
        $this->invoice = app(Invoices::class)->issue(app(InvoiceDrafts::class)->create([
            'contact_id' => $this->customerIds['okafor'],
            'lines' => [['item_id' => $this->itemIds['repair-labor'], 'description' => 'Repair labor', 'quantity' => '1']],
        ]));
        $this->travelTo('2027-02-16 12:00:00');

        $default = DB::getDefaultConnection();
        config(['database.connections.'.self::SECOND => config("database.connections.{$default}")]);
        DB::purge(self::SECOND);
        DB::connection(self::SECOND)->statement('SET SESSION innodb_lock_wait_timeout = 1');
    }

    protected function tearDown(): void
    {
        while (DB::transactionLevel() > 0) {
            DB::rollBack();
        }

        DB::purge(self::SECOND);
        parent::tearDown();
    }

    private function asTheSecondWriter(\Closure $do): mixed
    {
        $default = DB::getDefaultConnection();
        DB::setDefaultConnection(self::SECOND);

        try {
            return $do();
        } finally {
            DB::setDefaultConnection($default);
        }
    }

    private function assertTheSecondWriterWaits(\Closure $do, string $what): void
    {
        try {
            $this->asTheSecondWriter($do);
            $this->fail("{$what}: the second writer must wait for the first.");
        } catch (QueryException $waited) {
            $this->assertStringContainsStringIgnoringCase('lock wait timeout', $waited->getMessage(), $what);
        }

        $this->assertSame(0, DB::connection(self::SECOND)->transactionLevel(), "{$what}: the second writer's transaction was rolled back");
    }

    /** @param list<array{0: int, 1: int}> $applications */
    private function pay(string $key, int $amount, array $applications, bool $keep = false): CustomerPayment
    {
        return app(CustomerPayments::class)->record([
            'contact_id' => $this->customerIds['okafor'], 'payment_date' => '2027-02-16', 'amount_minor' => $amount, 'method' => 'check', 'reference' => null,
            'account_id' => $this->accountId('1010'),
            'applications' => array_map(static fn (array $row): array => ['invoice_id' => $row[0], 'amount_minor' => $row[1]], $applications),
            'keep_credit' => $keep,
        ], md5($key));
    }

    public function test_the_same_payment_form_sent_twice_at_once_gives_one_payment(): void
    {
        $this->books();

        DB::beginTransaction();
        $first = $this->pay('form', 8667, [[$this->invoice->id, 8667]]);
        $this->assertTheSecondWriterWaits(fn () => $this->pay('form', 8667, [[$this->invoice->id, 8667]]), 'the same form');
        DB::commit();

        $again = $this->asTheSecondWriter(fn () => $this->pay('form', 8667, [[$this->invoice->id, 8667]]));
        $this->assertSame([$first->id, false], [$again->id, $again->wasRecentlyCreated]);
        $this->assertSame(1, CustomerPayment::query()->count());
        $this->assertSame(1, LedgerEntry::query()->where('kind', 'customer_payment')->count());
        $this->assertSame(1, InvoiceApplication::query()->count());
    }

    public function test_two_payments_to_one_invoice_at_once_never_apply_more_than_is_open(): void
    {
        $this->books();

        DB::beginTransaction();
        $this->pay('first', 8667, [[$this->invoice->id, 8667]]);
        $this->assertTheSecondWriterWaits(fn () => $this->pay('second', 5000, [[$this->invoice->id, 5000]]), 'a second payment to the same invoice');
        DB::commit();

        try {
            $this->asTheSecondWriter(fn () => $this->pay('second', 5000, [[$this->invoice->id, 5000]]));
            $this->fail('the second payment sees the first and is refused');
        } catch (Refused $refused) {
            $this->assertSame(['application_over_open_balance'], $refused->reasons());
        }

        $this->assertSame(0, app(Settlements::class)->openBalance($this->invoice, '2027-02-16'));
        $this->assertSame(1, CustomerPayment::query()->count());
    }

    public function test_a_refund_and_an_application_of_the_same_credit_at_once_never_spend_it_twice(): void
    {
        $this->books();
        $this->pay('ahead', 8667, [], keep: true);
        $refund = fn () => app(CustomerRefunds::class)->pay($this->customerIds['okafor'], [
            'refund_date' => '2027-02-16', 'amount_minor' => 8667, 'account_id' => $this->accountId('1010'), 'method' => 'check', 'reference' => null,
        ], md5('refund'));

        DB::beginTransaction();
        app(CreditApplications::class)->apply($this->customerIds['okafor'], ['applied_date' => '2027-02-16', 'applications' => [['invoice_id' => $this->invoice->id, 'amount_minor' => 8667]]], md5('apply'));
        $this->assertTheSecondWriterWaits($refund, 'a refund of the credit being applied');
        DB::commit();

        try {
            $this->asTheSecondWriter($refund);
            $this->fail('the refund sees the application and is refused');
        } catch (Refused $refused) {
            $this->assertSame(['refund_over_credit'], $refused->reasons());
        }

        $this->assertSame(0, app(Settlements::class)->creditOn($this->customerIds['okafor'], '2027-02-16'));
        $this->assertSame(0, DB::table('customer_refunds')->count());
    }

    private function writeOff(string $key): WriteOff
    {
        return app(WriteOffs::class)->record($this->invoice->id, ['write_off_date' => '2027-02-16', 'reason' => 'Moved away'], md5($key));
    }

    public function test_the_same_write_off_sent_twice_at_once_writes_off_once(): void
    {
        $this->books();

        DB::beginTransaction();
        $first = $this->writeOff('form');
        $this->assertTheSecondWriterWaits(fn () => $this->writeOff('form'), 'the same write-off');
        DB::commit();

        $again = $this->asTheSecondWriter(fn () => $this->writeOff('form'));
        $this->assertSame([$first->id, false], [$again->id, $again->wasRecentlyCreated]);
        $this->assertSame(1, WriteOff::query()->count());
        $this->assertSame(1, LedgerEntry::query()->where('kind', 'write_off')->count());
        $this->assertSame(1, InvoiceApplication::query()->count());
    }

    public function test_a_write_off_and_a_payment_of_one_invoice_at_once_never_both_go_through(): void
    {
        $this->books();

        // The write-off first: the payment waits, then sees the write-off standing.
        DB::beginTransaction();
        $this->writeOff('write-off');
        $this->assertTheSecondWriterWaits(fn () => $this->pay('payment', 8667, [[$this->invoice->id, 8667]]), 'a payment of the invoice being written off');
        DB::commit();

        try {
            $this->asTheSecondWriter(fn () => $this->pay('payment', 8667, [[$this->invoice->id, 8667]]));
            $this->fail('the payment sees the write-off and is refused');
        } catch (Refused $refused) {
            $this->assertContains('write_off_stands', $refused->reasons());
        }

        $this->assertSame([1, 0], [WriteOff::query()->count(), CustomerPayment::query()->count()]);
    }

    public function test_a_payment_and_a_write_off_of_one_invoice_at_once_never_both_go_through(): void
    {
        $this->books();

        // The payment first: the write-off waits, then finds nothing left to write off.
        DB::beginTransaction();
        $this->pay('payment', 8667, [[$this->invoice->id, 8667]]);
        $this->assertTheSecondWriterWaits(fn () => $this->writeOff('write-off'), 'a write-off of the invoice being paid');
        DB::commit();

        try {
            $this->asTheSecondWriter(fn () => $this->writeOff('write-off'));
            $this->fail('the write-off sees the payment and is refused');
        } catch (Refused $refused) {
            $this->assertSame(['nothing_to_write_off'], $refused->reasons());
        }

        $this->assertSame([0, 1], [WriteOff::query()->count(), CustomerPayment::query()->count()]);
    }

    public function test_two_carried_in_credits_at_once_take_two_numbers(): void
    {
        $this->books();
        $this->travelTo('2027-01-20 12:00:00');
        $credit = fn (string $key) => app(CarriedIn::class)->credit(['contact_id' => $this->customerIds['okafor'], 'credit_date' => '2027-01-15', 'amount_minor' => 1000], md5($key));

        DB::beginTransaction();
        $first = $credit('first');
        $this->assertTheSecondWriterWaits(fn () => $credit('second'), 'a second carried-in credit');
        DB::commit();

        $second = $this->asTheSecondWriter(fn () => $credit('second'));
        $this->assertSame(['CI-0002', 'CI-0003'], [$first->number, $second->number]);
        $this->assertSame($first->id + 1, $second->id);
    }
}
