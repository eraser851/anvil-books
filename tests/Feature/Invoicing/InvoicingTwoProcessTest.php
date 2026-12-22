<?php

namespace Tests\Feature\Invoicing;

use App\Invoicing\CarriedIn;
use App\Invoicing\CreditNotes;
use App\Invoicing\CustomerPayments;
use App\Invoicing\CustomerRefunds;
use App\Invoicing\DocumentVoids;
use App\Invoicing\InvoiceDrafts;
use App\Invoicing\Invoices;
use App\Invoicing\WriteOffs;
use App\Ledger\Lock;
use App\Ledger\Numbering;
use App\Ledger\Reasons;
use App\Ledger\Refused;
use App\Models\CustomerPayment;
use App\Models\CustomerRefund;
use App\Models\DocumentVoid;
use App\Models\Invoice;
use App\Models\InvoiceDraft;
use App\Models\LedgerEntry;
use Closure;
use Illuminate\Database\Eloquent\Model;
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
 *
 * And two writers that could each wait for the other: the second holds the
 * last row of a document table (it voids that document, or pays that invoice)
 * and waits for the ledger, while the first, which holds the ledger, chooses
 * the id of the table's next row. Every writer that chooses one under the
 * ledger's lock has a test: both must go through (DocumentIds::next()). The
 * two are always different customers' documents.
 *
 * And the same where the first should have asked for a row before the ledger,
 * or not at all: an invoice beside a payment from the same customer, an old
 * number beside a payment of its invoice, "Void and copy" sent again beside
 * the issue of its copy, the settings' next numbers beside an issue, and a
 * close beside a credit note.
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

    private function draftForWestbrook(): InvoiceDraft
    {
        return app(InvoiceDrafts::class)->create([
            'contact_id' => $this->customerIds['westbrook'],
            'lines' => [['item_id' => $this->itemIds['tuning'], 'quantity' => '2']],
        ]);
    }

    /** @return array<string, mixed> a payment of $50.00, kept as credit unless it is applied to an invoice */
    private function paymentFields(string $customer, ?int $invoice = null): array
    {
        return [
            'contact_id' => $this->customerIds[$customer], 'payment_date' => '2027-03-05', 'amount_minor' => 5000, 'method' => 'check', 'reference' => null,
            'account_id' => $this->accountId('1010'), 'applications' => $invoice === null ? [] : [['invoice_id' => $invoice, 'amount_minor' => 5000]], 'keep_credit' => $invoice === null,
        ];
    }

    private function pay(string $customer): CustomerPayment
    {
        return app(CustomerPayments::class)->record($this->paymentFields($customer), md5("payment {$customer}"));
    }

    private function refund(string $customer): CustomerRefund
    {
        return app(CustomerRefunds::class)->pay($this->customerIds[$customer], [
            'refund_date' => '2027-03-05', 'amount_minor' => 5000, 'account_id' => $this->accountId('1010'), 'method' => 'check', 'reference' => null,
        ], md5("refund {$customer}"));
    }

    /** @return array<string, mixed> */
    private function documentVoid(string $do, int $document): array
    {
        return ['do' => $do, 'document' => $document, 'date' => '2027-03-05', 'reason' => 'Entered twice', 'key' => md5('second')];
    }

    /**
     * The second writer locks $last, the last row of its table, and waits for
     * the ledger; the first, which holds the ledger, then writes the table's
     * next row. Both go through, and the ledger holds.
     *
     * @param  array<string, mixed>  $order
     * @param  Closure(): Model  $write
     */
    private function assertBothGoThrough(string $what, Model $last, array $order, Closure $write): void
    {
        $this->assertSame($last->getKey(), (int) $last->newQuery()->max('id'), "{$what}: the second writer's row is the table's last");

        DB::beginTransaction();
        app(Numbering::class)->holdLedger();
        [$first, $answer] = $this->answerAfterWriting($order, $write, $what);

        $this->assertTrue($this->assertTheSecondWriterWentThrough($answer, $what)['created']);
        $this->assertTrue($first->wasRecentlyCreated);
        $this->assertSame($last->getKey() + 1, $first->getKey(), "{$what}: the next id");

        [$exit, $output] = $this->artisanRun('anvil:ledger:check');
        $this->assertSame(0, $exit, $output);
    }

    public function test_an_invoice_being_issued_and_a_void_of_the_last_invoice_both_go_through(): void
    {
        $this->books();
        $draft = $this->draftForWestbrook();

        $this->assertBothGoThrough('an invoice and a void of the last one', $this->invoice, $this->voidOrder('second'), fn () => app(Invoices::class)->issue($draft->id, 1));
    }

    public function test_an_invoice_being_issued_and_a_payment_of_the_last_invoice_both_go_through(): void
    {
        $this->books();
        $draft = $this->draftForWestbrook();
        $order = ['do' => 'payment', 'fields' => $this->paymentFields('okafor', $this->invoice->id), 'key' => md5('second')];

        $this->assertBothGoThrough('an invoice and a payment of the last one', $this->invoice, $order, fn () => app(Invoices::class)->issue($draft->id, 1));
    }

    public function test_a_carried_in_invoice_and_a_void_of_the_last_invoice_both_go_through(): void
    {
        $this->books();

        $this->assertBothGoThrough('a carried-in invoice and a void of the last invoice', $this->invoice, $this->voidOrder('second'), fn () => app(CarriedIn::class)->invoice([
            'contact_id' => $this->customerIds['westbrook'], 'old_number' => '1099', 'issue_date' => '2027-01-15', 'due_date' => '2027-02-14', 'amount_minor' => 1000,
        ]));
    }

    public function test_a_carried_in_credit_and_a_void_of_the_last_credit_note_both_go_through(): void
    {
        $this->books();
        $note = app(CreditNotes::class)->issue($this->invoice->id, ['credit_date' => '2027-03-05', 'reason' => 'Part returned', 'lines' => [
            ['item_id' => null, 'description' => 'Damper part', 'quantity' => '1', 'unit_price_minor' => 1000, 'account_id' => $this->accountId('4010'), 'taxable' => false],
        ]], md5('credit note'));

        $this->assertBothGoThrough('a carried-in credit and a void of the last credit note', $note, $this->documentVoid('void_credit_note', $note->id), fn () => app(CarriedIn::class)->credit([
            'contact_id' => $this->customerIds['westbrook'], 'credit_date' => '2027-01-15', 'amount_minor' => 1000,
        ], md5('carried-in credit')));
    }

    public function test_a_payment_and_a_void_of_the_last_payment_both_go_through(): void
    {
        $this->books();
        $last = $this->pay('okafor');

        $this->assertBothGoThrough('a payment and a void of the last one', $last, $this->documentVoid('void_payment', $last->id), fn () => $this->pay('westbrook'));
    }

    public function test_a_refund_and_a_void_of_the_last_refund_both_go_through(): void
    {
        $this->books();
        $this->pay('okafor');
        $this->pay('westbrook');
        $last = $this->refund('okafor');

        $this->assertBothGoThrough('a refund and a void of the last one', $last, $this->documentVoid('void_refund', $last->id), fn () => $this->refund('westbrook'));
    }

    public function test_a_write_off_and_the_undoing_of_the_last_one_both_go_through(): void
    {
        $this->books();
        $writeOff = fn (int $invoice) => app(WriteOffs::class)->record($invoice, ['write_off_date' => '2027-03-05', 'reason' => 'Cannot be collected'], md5("write-off {$invoice}"));
        $last = $writeOff($this->invoice->id);

        $this->assertBothGoThrough('a write-off and the undoing of the last one', $last, $this->documentVoid('void_write_off', $last->id), fn () => $writeOff($this->carriedInIds['ci-1041']));
    }

    /**
     * The first writer has the ledger when the second starts, takes what it
     * can and waits; both go through, and the ledger holds.
     *
     * @template T
     *
     * @param  array<string, mixed>  $order
     * @param  Closure(): T  $write
     * @return T
     */
    private function assertBothGoThroughFromTheLedger(string $what, array $order, Closure $write): mixed
    {
        [$first, $answer] = $this->answerAtTheLedger($order, $write, $what);
        $this->assertTrue($this->assertTheSecondWriterWentThrough($answer, $what)['created']);
        [$exit, $output] = $this->artisanRun('anvil:ledger:check');
        $this->assertSame(0, $exit, $output);

        return $first;
    }

    public function test_an_invoice_being_issued_and_a_payment_from_the_same_customer_both_go_through(): void
    {
        $this->books();
        $draft = $this->draftForWestbrook();
        $order = ['do' => 'payment', 'fields' => $this->paymentFields('westbrook'), 'key' => md5('second')];

        $invoice = $this->assertBothGoThroughFromTheLedger('an invoice and a payment from its customer', $order, fn () => app(Invoices::class)->issue($draft->id, 1));
        $this->assertTrue($invoice->wasRecentlyCreated);
    }

    public function test_an_old_number_used_already_is_refused_beside_a_payment_of_the_invoice_that_has_it(): void
    {
        $this->books();
        $order = ['do' => 'payment', 'fields' => $this->paymentFields('westbrook', $this->carriedInIds['ci-1041']), 'key' => md5('second')];

        $reasons = $this->assertBothGoThroughFromTheLedger('an old number and a payment of its invoice', $order, function (): array {
            try {
                app(CarriedIn::class)->invoice(['contact_id' => $this->customerIds['okafor'], 'old_number' => '1041', 'issue_date' => '2027-01-15', 'due_date' => '2027-02-14', 'amount_minor' => 1000]);
            } catch (Refused $refused) {
                return $refused->reasons();
            }

            return [];
        });
        $this->assertSame([Reasons::OLD_NUMBER_USED], $reasons);
    }

    public function test_void_and_copy_sent_again_and_the_issue_of_its_copy_both_go_through(): void
    {
        $this->books();
        $again = fn () => app(DocumentVoids::class)->voidAndCopy($this->invoice->id, '2027-03-05', 'Wrong lines', md5('void and copy'));
        $draft = $again()->draft;

        $made = $this->assertBothGoThroughFromTheLedger('void and copy sent again, and the issue of its copy', ['do' => 'issue_invoice', 'draft' => $draft->id], $again);
        $this->assertSame($draft->id, $made->draft->id);
        $this->assertSame(1, DocumentVoid::query()->count());
    }

    public function test_the_invoicing_settings_and_an_invoice_being_issued_both_go_through(): void
    {
        $this->books();
        $draft = $this->draftForWestbrook();
        $this->withoutExceptionHandling();

        $this->assertBothGoThroughFromTheLedger('the invoicing settings and an invoice', ['do' => 'issue_invoice', 'draft' => $draft->id], fn () => $this->post(
            route('invoicing-settings.update'), ['terms_days' => '14', 'note' => 'Thanks!', 'invoice_next' => '1100', 'credit_next' => '1', 'carried_in_next' => '2'],
        )->assertRedirect(route('invoicing-settings.edit')));
        $this->assertSame('INV-1100', Invoice::query()->orderByDesc('id')->value('number'));
    }

    public function test_a_close_and_a_credit_note_both_go_through(): void
    {
        $this->books();
        $order = ['do' => 'credit_note', 'invoice' => $this->invoice->id, 'key' => md5('second'), 'fields' => ['credit_date' => '2027-03-05', 'reason' => 'Part returned', 'lines' => [
            ['item_id' => null, 'description' => 'Damper part', 'quantity' => '1', 'unit_price_minor' => 1000, 'account_id' => $this->accountId('4010'), 'taxable' => false],
        ]]];

        // The credit note must not read the lock date before it waits: the close writes the row after the one it would read.
        $this->assertBothGoThroughFromTheLedger('a close and a credit note', $order, fn () => app(Lock::class)->close('2027-01-31'));
        $this->assertSame('2027-01-31', app(Lock::class)->closedThrough());
    }
}
