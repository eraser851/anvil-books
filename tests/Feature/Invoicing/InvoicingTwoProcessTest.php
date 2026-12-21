<?php

namespace Tests\Feature\Invoicing;

use App\Invoicing\DocumentVoids;
use App\Invoicing\InvoiceDrafts;
use App\Invoicing\Invoices;
use App\Models\DocumentVoid;
use App\Models\Invoice;
use App\Models\LedgerEntry;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\SetsUpLarkspurInvoicing;
use Tests\Support\StartsASecondWriter;
use Tests\TestCase;

/**
 * Invoicing with two writers that are two processes (see
 * Tests\Support\StartsASecondWriter and LedgerTwoProcessTest), on MySQL and
 * MariaDB: the second, a PHP process of its own, waits for the first's open
 * transaction and goes on when it commits, where
 * VoidAndCreditNoteConcurrencyTest's second connection can only give up.
 *
 * Covered: a void behind another customer's invoice being issued (the void
 * holds its customer and its invoice, then waits for the ledger, whose row
 * the first has changed by the time it gets it); and the same void from both
 * (one void, one reversal).
 */
class InvoicingTwoProcessTest extends TestCase
{
    use RunsOnEngines;
    use SetsUpLarkspurInvoicing;
    use StartsASecondWriter;

    private Invoice $invoice;

    protected function tearDown(): void
    {
        while (DB::transactionLevel() > 0) {
            DB::rollBack();
        }

        parent::tearDown();
    }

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
    }

    /** @return array<string, mixed> */
    private function voidOrder(string $key): array
    {
        return ['do' => 'void_invoice', 'invoice' => $this->invoice->id, 'date' => '2027-03-05', 'reason' => 'Wrong customer', 'key' => md5($key)];
    }

    public function test_a_void_from_a_second_process_goes_through_after_another_invoice_is_issued(): void
    {
        $this->books();
        $reversals = LedgerEntry::query()->where('kind', 'reversal')->count();

        // The first writer issues an invoice to another customer and holds the ledger.
        DB::beginTransaction();
        $other = app(Invoices::class)->issue(app(InvoiceDrafts::class)->create([
            'contact_id' => $this->customerIds['westbrook'],
            'lines' => [['item_id' => $this->itemIds['tuning'], 'quantity' => '2']],
        ]));

        $answer = $this->answerAfterCommitting($this->voidOrder('void'));

        $void = $this->assertTheSecondWriterWentThrough($answer, 'a void behind an invoice being issued');
        $this->assertTrue($void['created']);
        $this->assertSame(1, DocumentVoid::query()->count());
        $this->assertSame($void['id'], (int) DocumentVoid::query()->value('id'));
        $this->assertSame($reversals + 1, LedgerEntry::query()->where('kind', 'reversal')->count());
        $this->assertNotNull(Invoice::query()->whereKey($other->id)->value('number'));
    }

    public function test_the_same_void_from_two_processes_is_made_once(): void
    {
        $this->books();
        $reversals = LedgerEntry::query()->where('kind', 'reversal')->count();

        DB::beginTransaction();
        $first = app(DocumentVoids::class)->voidInvoice($this->invoice->id, '2027-03-05', 'Wrong customer', md5('void'));

        $answer = $this->answerAfterCommitting($this->voidOrder('void'));

        $again = $this->assertTheSecondWriterWentThrough($answer, 'the same void');
        $this->assertSame([$first->id, false], [$again['id'], $again['created']]);
        $this->assertSame(1, DocumentVoid::query()->count());
        $this->assertSame($reversals + 1, LedgerEntry::query()->where('kind', 'reversal')->count());
    }
}
