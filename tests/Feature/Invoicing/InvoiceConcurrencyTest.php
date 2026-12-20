<?php

namespace Tests\Feature\Invoicing;

use App\Invoicing\InvoiceDrafts;
use App\Invoicing\Invoices;
use App\Models\Invoice;
use App\Models\InvoiceDraft;
use App\Models\LedgerEntry;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\SetsUpLarkspurInvoicing;
use Tests\TestCase;

/**
 * Two issues at once, where the engine allows it (MySQL and MariaDB; SQLite
 * lets one writer in at a time, so every test here is skipped on it), in the
 * style of LedgerConcurrencyTest: the first issue runs inside an open
 * transaction on the default connection; a second connection, as a second
 * request would have, tries at the same time and must wait (its lock wait is
 * cut to one second); once the first commits or rolls back, the second goes
 * ahead and sees what the first did.
 *
 * Covered: the same draft issued twice at once (one invoice, one entry, one
 * number: the draft's row lock, then its unique key); two drafts issued at
 * once (the invoice sequence's lock: no gap when the first rolls back, no
 * repeat when it commits, and the invoice ids follow).
 */
class InvoiceConcurrencyTest extends TestCase
{
    use RunsOnEngines;
    use SetsUpLarkspurInvoicing;

    private const SECOND = 'second_writer';

    private function books(): void
    {
        $this->requireMysqlFamily();
        $this->setUpLarkspurInvoicing(withCarriedIn: true);
        $this->travelTo('2027-02-03 12:00:00');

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

    private function draft(): InvoiceDraft
    {
        return app(InvoiceDrafts::class)->create([
            'contact_id' => $this->customerIds['westbrook'],
            'lines' => [['item_id' => $this->itemIds['tuning'], 'quantity' => '2']],
        ]);
    }

    public function test_the_same_draft_issued_twice_at_once_gives_one_invoice(): void
    {
        $this->books();
        $draft = $this->draft();

        DB::beginTransaction();
        $first = app(Invoices::class)->issue($draft->id, 1);
        $this->assertSame('INV-1045', $first->number);
        $this->assertTheSecondWriterWaits(fn () => app(Invoices::class)->issue($draft->id, 1), 'the same draft');
        DB::commit();

        $again = $this->asTheSecondWriter(fn () => app(Invoices::class)->issue($draft->id, 1));
        $this->assertSame($first->id, $again->id);
        $this->assertFalse($again->wasRecentlyCreated);
        $this->assertSame(1, Invoice::query()->where('kind', 'invoice')->count());
        $this->assertSame(1, LedgerEntry::query()->where('source_type', 'invoice')->count());
        $this->assertSame(1046, (int) DB::table('sequences')->where('key', 'invoice')->value('next_number'), 'no number taken by the second');
    }

    public function test_two_drafts_issued_at_once_take_the_next_numbers_with_no_gap(): void
    {
        $this->books();
        $one = $this->draft();
        $two = $this->draft();

        // The first rolls back: the second takes the number it would have had.
        DB::beginTransaction();
        $this->assertSame('INV-1045', app(Invoices::class)->issue($one)->number);
        $this->assertTheSecondWriterWaits(fn () => app(Invoices::class)->issue($two->id), 'a second draft while the first holds the number');
        DB::rollBack();

        // No gap in the numbers. The row's id is not promised: MySQL and MariaDB do not give
        // back an id a rolled-back insert took, so only its order is checked.
        $second = $this->asTheSecondWriter(fn () => app(Invoices::class)->issue($two->id));
        $this->assertSame('INV-1045', $second->number, 'no gap in the numbers');

        // The first commits: the second takes the next number.
        $three = $this->draft();
        DB::beginTransaction();
        $this->assertSame('INV-1046', app(Invoices::class)->issue($one)->number);
        $this->assertTheSecondWriterWaits(fn () => app(Invoices::class)->issue($three->id), 'a third draft while the first holds the number');
        DB::commit();

        $third = $this->asTheSecondWriter(fn () => app(Invoices::class)->issue($three->id));
        $this->assertSame('INV-1047', $third->number);
        $this->assertSame(['INV-1045', 'INV-1046', 'INV-1047'], Invoice::query()->where('kind', 'invoice')->where('id', '>=', $second->id)->orderBy('id')->pluck('number')->all(), 'the ids rise with the numbers');
        $this->assertSame(['J-0112', 'J-0113', 'J-0114'], LedgerEntry::query()->where('source_type', 'invoice')->orderBy('id')->pluck('number')->all());
    }
}
