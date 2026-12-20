<?php

namespace Tests\Feature\Invoicing;

use App\Invoicing\CreditNotes;
use App\Invoicing\DocumentVoids;
use App\Invoicing\InvoiceDrafts;
use App\Invoicing\Invoices;
use App\Ledger\Refused;
use App\Models\CreditNote;
use App\Models\DocumentVoid;
use App\Models\Invoice;
use App\Models\InvoiceApplication;
use App\Models\LedgerEntry;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\SetsUpLarkspurInvoicing;
use Tests\TestCase;

/**
 * Two voids, or two credit notes, at once, where the engine allows it (MySQL
 * and MariaDB; SQLite lets one writer in at a time, so every test here is
 * skipped on it), in the style of InvoiceConcurrencyTest: the first runs
 * inside an open transaction on the default connection; a second connection
 * tries at the same time and must wait (its lock wait is cut to one second);
 * once the first commits or rolls back, the second goes ahead and sees what
 * the first did.
 *
 * Covered: the same invoice voided twice at once, by the same form and by two
 * forms (one void, one reversal: the invoice's row lock, then the voids'
 * unique keys); the same credit note sent twice at once (one credit note, one
 * number); two credit notes on one invoice at once, which together would be
 * more than it (the second is refused once the first commits); a credit note
 * rolled back leaves no gap in the CN- numbers.
 */
class VoidAndCreditNoteConcurrencyTest extends TestCase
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
            'lines' => [
                ['item_id' => $this->itemIds['repair-labor'], 'description' => 'Repair labor, sticking keys', 'quantity' => '2.25'],
                ['item_id' => $this->itemIds['parts'], 'description' => 'Damper part', 'quantity' => '1', 'unit_price_minor' => 2380],
            ],
        ]));
        $this->travelTo('2027-03-05 12:00:00');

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

    private function void(string $key): DocumentVoid
    {
        return app(DocumentVoids::class)->voidInvoice($this->invoice->id, '2027-03-05', 'Wrong customer', md5($key));
    }

    /** @param list<array<string, mixed>>|null $lines */
    private function creditNote(string $key, ?array $lines = null): CreditNote
    {
        return app(CreditNotes::class)->issue($this->invoice->id, [
            'credit_date' => '2027-03-05',
            'reason' => 'Damper part returned unused.',
            'lines' => $lines ?? [['item_id' => $this->itemIds['parts'], 'description' => 'Damper part, returned', 'quantity' => '1', 'unit_price_minor' => 2380]],
        ], md5($key));
    }

    public function test_the_same_invoice_voided_twice_at_once_gives_one_void(): void
    {
        $this->books();
        // The sample year has reversals of its own; the void adds one.
        $reversals = LedgerEntry::query()->where('kind', 'reversal')->count();

        DB::beginTransaction();
        $first = $this->void('void');
        $this->assertTheSecondWriterWaits(fn () => $this->void('void'), 'the same form');
        $this->assertTheSecondWriterWaits(fn () => $this->void('another form'), 'a second form');
        DB::commit();

        foreach (['void', 'another form'] as $key) {
            $again = $this->asTheSecondWriter(fn () => $this->void($key));
            $this->assertSame([$first->id, false], [$again->id, $again->wasRecentlyCreated], $key);
        }

        $this->assertSame(1, DocumentVoid::query()->count());
        $this->assertSame($reversals + 1, LedgerEntry::query()->where('kind', 'reversal')->count());
    }

    public function test_the_same_credit_note_sent_twice_at_once_gives_one_credit_note(): void
    {
        $this->books();

        DB::beginTransaction();
        $first = $this->creditNote('cn');
        $this->assertSame('CN-0001', $first->number);
        $this->assertTheSecondWriterWaits(fn () => $this->creditNote('cn'), 'the same form');
        DB::commit();

        $again = $this->asTheSecondWriter(fn () => $this->creditNote('cn'));
        $this->assertSame([$first->id, false], [$again->id, $again->wasRecentlyCreated]);
        $this->assertSame(1, CreditNote::query()->where('kind', 'credit_note')->count());
        $this->assertSame(1, InvoiceApplication::query()->where('from_type', 'credit_note')->count());
        $this->assertSame(2, (int) DB::table('sequences')->where('key', 'credit_note')->value('next_number'), 'no number taken by the second');
    }

    public function test_two_credit_notes_at_once_cannot_together_pass_the_invoice_and_leave_no_gap(): void
    {
        $this->books();
        $labor = [['item_id' => $this->itemIds['repair-labor'], 'description' => 'Repair labor', 'quantity' => '1', 'unit_price_minor' => 20000]];

        // The first rolls back: the second takes CN-0001.
        DB::beginTransaction();
        $this->assertSame('CN-0001', $this->creditNote('labor', $labor)->number);
        $this->assertTheSecondWriterWaits(fn () => $this->creditNote('damper'), 'a second credit note while the first holds the invoice');
        DB::rollBack();

        $damper = $this->asTheSecondWriter(fn () => $this->creditNote('damper'));
        $this->assertSame('CN-0001', $damper->number, 'no gap in the numbers');

        // 200.00 more would pass 220.71 with the 25.70: refused once seen, whichever writer sends it.
        try {
            $this->asTheSecondWriter(fn () => $this->creditNote('labor', $labor));
            $this->fail('the two together are more than the invoice');
        } catch (Refused $refused) {
            $this->assertSame(['credit_note_over_invoice'], $refused->reasons());
        }

        $this->assertSame(2, (int) DB::table('sequences')->where('key', 'credit_note')->value('next_number'));
    }
}
