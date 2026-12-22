<?php

namespace Tests\Feature\Invoicing;

use App\Invoicing\CarriedIn;
use App\Invoicing\CreditApplications;
use App\Invoicing\CreditNotes;
use App\Invoicing\CustomerPayments;
use App\Invoicing\CustomerRefunds;
use App\Invoicing\DocumentNumbers;
use App\Invoicing\DocumentVoids;
use App\Invoicing\InvoiceDrafts;
use App\Invoicing\Invoices;
use App\Invoicing\Settlements;
use App\Invoicing\WriteOffs;
use App\Ledger\Refused;
use App\Ledger\Sequences;
use App\Models\Invoice;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\ReplaysLarkspurInvoicing;
use Tests\Support\ShowsLocksInQueries;
use Tests\TestCase;

/**
 * The lock order of every invoicing write, as far as one engine can show it:
 * each writer that takes a request key holds the ledger (the journal
 * sequence's row) before it reads the key, so two copies of one form wait
 * for each other and the second finds the first (the invoicing plan's
 * section K). Read from the queries each write sends, so it holds on SQLite
 * too, where the locks themselves are not taken; that two writes at once
 * really wait is SettlementConcurrencyTest's and
 * VoidAndCreditNoteConcurrencyTest's, on MySQL and MariaDB.
 *
 * And how each writer of a document table chooses its new row's id: with the
 * ledger held, by a plain read, since a locking one asks for the table's last
 * row, which a void may hold while it waits for the ledger
 * (DocumentIds::next()); and nothing is read plainly in the transaction before
 * the lock that has the table's writers take turns, or the plain read could
 * miss a row written while this one waited. That the two really do not stop
 * each other is InvoicingTwoProcessTest's.
 *
 * And what a writer must not leave until it holds the ledger, or must not ask
 * for once it does: its customer's row, a document sequence's row, the lock
 * date, and a row another request may hold while it waits for the ledger.
 */
class InvoicingLockOrderTest extends TestCase
{
    use ReplaysLarkspurInvoicing;
    use RunsOnEngines;
    use ShowsLocksInQueries;

    private const DATE = '2027-05-03';

    /** The write's queries, in order, each with the transaction level it ran at. @return list<array{0: string, 1: array<int, mixed>, 2: int}> */
    private function queriesOf(Closure $write): array
    {
        $queries = [];
        DB::listen(static function (QueryExecuted $query) use (&$queries): void {
            $queries[] = [strtolower($query->sql), $query->bindings, $query->connection->transactionLevel()];
        });

        $write();
        DB::getEventDispatcher()->forget(QueryExecuted::class);

        return $queries;
    }

    private function assertTheKeyIsReadUnderTheLedgersLock(string $what, string $key, Closure $write): void
    {
        $queries = $this->queriesOf($write);
        $ledger = null;
        $keyRead = null;

        foreach ($queries as $at => [$sql, $bindings]) {
            if ($ledger === null && str_contains($sql, 'sequences') && in_array(Sequences::JOURNAL, $bindings, true)) {
                $ledger = $at;
            }

            if ($keyRead === null && in_array($key, $bindings, true)) {
                $keyRead = $at;
            }
        }

        $this->assertNotNull($ledger, "{$what} holds the ledger");
        $this->assertNotNull($keyRead, "{$what} reads its request key");
        $this->assertGreaterThan($ledger, $keyRead, "{$what} reads its request key only once the ledger is held");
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
        ));
        $this->assertTheKeyIsReadUnderTheLedgersLock('a write-off', $key = md5('lock order write-off'), fn () => app(WriteOffs::class)->record(
            $invoice->id, ['write_off_date' => self::DATE, 'reason' => 'Cannot be collected'], $key,
        ));
        $this->assertTheKeyIsReadUnderTheLedgersLock('a void', $key = md5('lock order void'), fn () => app(DocumentVoids::class)->voidRefund(
            $refund, self::DATE, 'Entered twice', $key,
        ));
    }

    /**
     * The write chooses its new row's id once, as the next after the table's
     * largest, by a plain read with the ledger held.
     * Every read in the transaction before $turns, the sequence whose row has
     * the table's writers take turns, asks for a lock.
     *
     * @param  Closure(): Model  $write
     */
    private function assertItsIdIsChosenSafely(string $what, string $table, Closure $write, string $turns = Sequences::JOURNAL): void
    {
        $last = (int) DB::table($table)->max('id');
        $row = null;
        $queries = $this->queriesOf(static function () use ($write, &$row): void {
            $row = $write();
        });
        $this->assertInstanceOf(Model::class, $row);
        $this->assertTrue($row->wasRecentlyCreated, "{$what} is a new row");
        $this->assertSame($last + 1, $row->getKey(), "{$what} takes the next id after the largest");

        $turnsAt = null;
        $ledgerAt = null;
        $chosen = [];

        foreach ($queries as $at => [$sql, $bindings, $level]) {
            if ($level === 0) {
                continue;
            }

            if ($turnsAt === null && str_starts_with($sql, 'select')) {
                $this->assertMatchesRegularExpression(self::LOCKS, $sql, "{$what} reads nothing plainly before the {$turns} sequence is held");
            }

            if (str_contains($sql, 'sequences') && preg_match(self::LOCKS, $sql) === 1) {
                $turnsAt ??= in_array($turns, $bindings, true) ? $at : null;
                $ledgerAt ??= in_array(Sequences::JOURNAL, $bindings, true) ? $at : null;
            }

            if (preg_match('/^select max\([`"]id[`"]\) as [`"]?aggregate[`"]? from [`"]'.$table.'[`"]/', $sql) === 1) {
                $chosen[] = [$at, preg_match(self::LOCKS, $sql) === 1];
            }
        }

        $this->assertNotNull($turnsAt, "{$what} holds the {$turns} sequence");
        $this->assertNotNull($ledgerAt, "{$what} holds the ledger");
        $this->assertCount(1, $chosen, "{$what} chooses its id once");
        [$chosenAt, $locking] = $chosen[0];
        $this->assertGreaterThan($turnsAt, $chosenAt, "{$what} chooses its id once the {$turns} sequence is held");

        $this->assertGreaterThan($ledgerAt, $chosenAt, "{$what} chooses its id with the ledger held");
        $this->assertFalse($locking, "{$what} does not ask for the table's last row, which a void waiting for the ledger may hold");
    }

    public function test_every_writer_chooses_its_id_without_waiting_for_a_void_that_waits_for_the_ledger(): void
    {
        $this->setUpLarkspurInvoicing(withCarriedIn: true);
        $this->travelTo('2027-03-05 10:00:00');
        $this->showLocksInQueries();
        $contact = $this->customerIds['westbrook'];
        $bank = $this->accountId('1010');
        $draft = app(InvoiceDrafts::class)->create(['contact_id' => $contact, 'lines' => [['item_id' => $this->itemIds['tuning'], 'quantity' => '2']]]);

        $this->assertItsIdIsChosenSafely('an invoice', 'invoices', fn () => app(Invoices::class)->issue($draft->id, 1), DocumentNumbers::INVOICE);
        $this->assertItsIdIsChosenSafely('a carried-in invoice', 'invoices', fn () => app(CarriedIn::class)->invoice(
            ['contact_id' => $contact, 'old_number' => '1099', 'issue_date' => '2027-01-15', 'due_date' => '2027-02-14', 'amount_minor' => 1000],
        ), DocumentNumbers::INVOICE);
        $this->assertItsIdIsChosenSafely('a carried-in credit', 'credit_notes', fn () => app(CarriedIn::class)->credit(
            ['contact_id' => $contact, 'credit_date' => '2027-01-15', 'amount_minor' => 1000], md5('id carried-in credit'),
        ), DocumentNumbers::CREDIT_NOTE);
        $this->assertItsIdIsChosenSafely('a payment', 'customer_payments', fn () => app(CustomerPayments::class)->record(
            ['contact_id' => $contact, 'payment_date' => '2027-03-05', 'amount_minor' => 5000, 'method' => 'check', 'reference' => null, 'account_id' => $bank, 'applications' => [], 'keep_credit' => true], md5('id payment'),
        ));
        $this->assertItsIdIsChosenSafely('a refund', 'customer_refunds', fn () => app(CustomerRefunds::class)->pay(
            $contact, ['refund_date' => '2027-03-05', 'amount_minor' => 1000, 'account_id' => $bank, 'method' => 'check', 'reference' => null], md5('id refund'),
        ));
        $this->assertItsIdIsChosenSafely('a write-off', 'write_offs', fn () => app(WriteOffs::class)->record(
            $this->carriedInIds['ci-1041'], ['write_off_date' => '2027-03-05', 'reason' => 'Cannot be collected'], md5('id write-off'),
        ));

        $invoice = (int) Invoice::query()->where('kind', Invoice::KIND_INVOICE)->value('id');
        $this->assertItsIdIsChosenSafely('a credit note', 'credit_notes', fn () => app(CreditNotes::class)->issue(
            $invoice, ['credit_date' => '2027-03-05', 'reason' => 'Id', 'lines' => [['item_id' => null, 'description' => 'Credit', 'quantity' => '1', 'unit_price_minor' => 100, 'account_id' => $this->accountId('4010'), 'taxable' => false]]], md5('id credit note'),
        ), DocumentNumbers::CREDIT_NOTE);
    }

    public function test_the_customer_comes_before_the_ledger_and_the_lock_date_after_it(): void
    {
        $this->setUpLarkspurInvoicing(withCarriedIn: true);
        $this->travelTo('2027-03-05 10:00:00');
        $this->showLocksInQueries();
        $contact = $this->customerIds['westbrook'];
        $draft = app(InvoiceDrafts::class)->create(['contact_id' => $contact, 'lines' => [['item_id' => $this->itemIds['tuning'], 'quantity' => '2']]]);

        $this->assertTheContactsAreHeldBeforeTheLedger('an invoice', [$contact], fn () => app(Invoices::class)->issue($draft->id, 1));
        $invoice = (int) Invoice::query()->where('kind', Invoice::KIND_INVOICE)->value('id');
        $this->assertTheContactsAreHeldBeforeTheLedger('a credit note', [$contact], fn () => app(CreditNotes::class)->issue(
            $invoice, ['credit_date' => '2027-03-05', 'reason' => 'Order', 'lines' => [['item_id' => null, 'description' => 'Credit', 'quantity' => '1', 'unit_price_minor' => 100, 'account_id' => $this->accountId('4010'), 'taxable' => false]]], md5('order credit note'),
        ));
    }

    public function test_the_settings_take_the_document_sequences_before_the_ledger(): void
    {
        $this->setUpLarkspurInvoicing(withCarriedIn: true);
        $this->showLocksInQueries();

        $sequences = [];
        foreach ($this->locksOf(fn () => $this->post(route('invoicing-settings.update'), ['terms_days' => '14', 'note' => 'Thanks!', 'invoice_next' => '1100', 'credit_next' => '1', 'carried_in_next' => '2'])->assertRedirect()) as [$table, $key]) {
            if ($table === 'sequences') {
                $sequences[] = $key;
            }
        }

        $this->assertSame([DocumentNumbers::INVOICE, DocumentNumbers::CREDIT_NOTE, DocumentNumbers::CARRIED_IN_CREDIT, Sequences::JOURNAL], array_values(array_unique($sequences)));
    }

    public function test_a_row_that_may_wait_for_the_ledger_is_read_without_asking_for_it(): void
    {
        $this->setUpLarkspurInvoicing(withCarriedIn: true);
        $this->travelTo('2027-03-05 10:00:00');
        $draft = app(InvoiceDrafts::class)->create(['contact_id' => $this->customerIds['westbrook'], 'lines' => [['item_id' => $this->itemIds['tuning'], 'quantity' => '2']]]);
        $invoice = app(Invoices::class)->issue($draft->id, 1)->id;
        $again = fn () => app(DocumentVoids::class)->voidAndCopy($invoice, '2027-03-05', 'Wrong lines', md5('order copy'));
        $copy = $again()->draft->id;
        $this->showLocksInQueries();

        $oldNumber = $this->locksOf(fn () => $this->assertThrows(fn () => app(CarriedIn::class)->invoice(
            ['contact_id' => $this->customerIds['okafor'], 'old_number' => '1041', 'issue_date' => '2027-01-15', 'due_date' => '2027-02-14', 'amount_minor' => 1000],
        ), Refused::class));
        $this->assertContains('sequences', array_column($oldNumber, 0));
        $this->assertNotContains('invoices', array_column($oldNumber, 0), 'an old number is looked for without asking for its invoice');

        $resent = $this->locksOf(fn () => $this->assertSame($copy, $again()->draft->id));
        $this->assertContains('invoices', array_column($resent, 0));
        $this->assertNotContains('invoice_drafts', array_column($resent, 0), 'the copy made the first time is read without asking for it');
    }
}
