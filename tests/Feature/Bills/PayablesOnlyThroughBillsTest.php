<?php

namespace Tests\Feature\Bills;

use App\Bills\PayablesSettings;
use App\Invoicing\InvoicingSettings;
use App\Journal\JournalDrafts;
use App\Ledger\EntryInput;
use App\Ledger\LineInput;
use App\Ledger\Posting;
use App\Ledger\Reasons;
use App\Ledger\Reversal;
use App\Ledger\Source;
use App\Models\JournalDraft;
use App\Models\LedgerEntry;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\RecordsExpenses;
use Tests\TestCase;

/**
 * From the payables start date payables move only through the documents of
 * bills (App\Bills\PayablesOnlyThroughBills): a journal entry, an expense, a
 * vendor refund and a sales tax payment with a line there are refused, each
 * told what to do instead; a document of bills, a reversal and anything dated
 * before the start date go through; and until a start date is set everything
 * posts as it did.
 */
class PayablesOnlyThroughBillsTest extends TestCase
{
    use RecordsExpenses;
    use RunsOnEngines;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startExpenseBooks();
    }

    /** $50.00 owed to Keyline ($amount below zero: taken off what is owed), as a journal entry's draft. */
    private function journal(string $date, int $amount = 5000): JournalDraft
    {
        return app(JournalDrafts::class)->create($date, 'A bill the old way', [
            ['account_id' => $this->accountId('5010'), 'amount_minor' => $amount, 'contact_id' => $this->vendor()->id],
            ['account_id' => $this->accountId('2100'), 'amount_minor' => -$amount, 'contact_id' => $this->vendor()->id],
        ]);
    }

    private function start(?string $date = '2027-05-01'): void
    {
        app(PayablesSettings::class)->setStartDate($date);
    }

    public function test_a_journal_entry_is_refused_from_the_day_itself_and_told_what_to_do(): void
    {
        $this->start();

        foreach (['2027-05-01', '2027-05-05'] as $date) {
            $draft = $this->journal($date);
            $refused = $this->assertRefusedFor([Reasons::PAYABLES_ONLY_THROUGH_BILLS], fn () => app(JournalDrafts::class)->post($draft), $date);
        }

        $this->assertSame(
            'Payables move only through bills, bill payments, vendor credits and their refunds. From May 1, 2027 a journal entry can\'t post to 2100 Accounts payable: record a bill of Keyline Parts Supply instead.',
            $refused->getMessage(),
        );
        $this->assertSame(2, $refused->refusals()[0]->line, 'the entry\'s own line');

        // One that takes payables down is told of the two that do.
        $down = $this->journal('2027-05-05', -5000);
        $refused = $this->assertRefusedFor([Reasons::PAYABLES_ONLY_THROUGH_BILLS], fn () => app(JournalDrafts::class)->post($down));
        $this->assertStringEndsWith(': record a bill payment or a vendor credit of Keyline Parts Supply instead.', $refused->getMessage());

        // One that leaves payables alone still posts.
        $plain = app(JournalDrafts::class)->create('2027-05-05', 'Moving cash', [['account_id' => $this->accountId('1010'), 'amount_minor' => 500], ['account_id' => $this->accountId('4010'), 'amount_minor' => -500]]);
        $this->assertSame('journal', app(JournalDrafts::class)->post($plain)->kind);
    }

    public function test_an_expense_a_vendor_refund_and_a_tax_payment_are_refused_on_their_own_line(): void
    {
        $this->collectTax(50400, '2027-02-10', 1);
        $this->start();

        $refused = $this->assertRefusedFor([Reasons::PAYABLES_ONLY_THROUGH_BILLS], fn () => $this->recordExpense($this->expenseForm([], [['5010', 1000], ['2100', 4000]]), 'expense'), 'an expense');
        $this->assertStringEndsWith('From May 1, 2027 an expense can\'t post to 2100 Accounts payable: record a payment of a bill of Keyline Parts Supply instead.', $refused->getMessage());
        $this->assertSame(2, $refused->refusals()[0]->line, 'the form\'s line, not the entry\'s');

        $refused = $this->assertRefusedFor([Reasons::PAYABLES_ONLY_THROUGH_BILLS], fn () => $this->recordRefund($this->expenseForm([], [['2100', 5000]]), 'refund'), 'a vendor refund');
        $this->assertStringEndsWith('a vendor refund can\'t post to 2100 Accounts payable: record a refund of a vendor credit of Keyline Parts Supply instead.', $refused->getMessage());
        $this->assertSame(1, $refused->refusals()[0]->line);

        $refused = $this->assertRefusedFor([Reasons::PAYABLES_ONLY_THROUGH_BILLS], fn () => $this->recordTaxPayment($this->taxForm([], [['6010', 100], ['2100', 200]]), 'tax'), 'a sales tax payment');
        $this->assertSame(2, $refused->refusals()[0]->line, 'of the other lines');

        // Each posts with its line elsewhere, and dated before the start date.
        $this->recordExpense($this->expenseForm(), 'elsewhere');
        $this->recordExpense($this->expenseForm(['expense_date' => '2027-04-30'], [['2100', 5000]]), 'before');
        $this->recordRefund($this->expenseForm(['expense_date' => '2027-04-30'], [['2100', 5000]]), 'refund before');
    }

    public function test_until_a_start_date_is_set_a_bill_is_kept_and_paid_the_old_way(): void
    {
        $owed = app(JournalDrafts::class)->post($this->journal('2027-05-05'));
        $paid = $this->recordExpense($this->expenseForm([], [['2100', 5000]]), 'paid');

        $this->assertSame(['2100', -5000], array_slice($this->postedLines($owed->id)[1], 0, 2));
        $this->assertSame(['2100', 5000], array_slice($this->postedLines($paid->entry_id)[1], 0, 2));

        // And again once it is taken away.
        $this->start('2027-05-11');
        $this->start(null);
        $this->assertSame('journal', app(JournalDrafts::class)->post($this->journal('2027-05-11'))->kind);
    }

    public function test_an_entry_from_before_is_reversed_after_the_start_date_and_so_is_an_expenses(): void
    {
        $owed = app(JournalDrafts::class)->post($this->journal('2027-04-10'));
        $paid = $this->recordExpense($this->expenseForm(['expense_date' => '2027-04-20'], [['2100', 5000]]), 'paid');
        $this->start();

        $reversal = app(Reversal::class)->reverse($owed->id, '2027-05-05', 'Entered by mistake');
        $this->assertSame([['5010', -5000], ['2100', 5000]], array_map(static fn (array $line): array => array_slice($line, 0, 2), $this->postedLines($reversal->id)));
        $this->assertSame('2027-05-06', $this->voidOf($paid, '2027-05-06')->void_date);
    }

    /** @return array<string, array{string, string}> source type and event of each document of bills (the bills plan's section H) */
    public static function documents(): array
    {
        return ['a bill' => ['vendor_bill', 'recorded'], 'a vendor credit' => ['vendor_credit', 'recorded'], 'a bill payment' => ['bill_payment', 'paid'], 'a refund of a credit' => ['vendor_credit_refund', 'refunded']];
    }

    #[DataProvider('documents')]
    public function test_a_document_of_bills_posts_to_payables_from_the_start_date(string $type, string $event): void
    {
        $this->start();
        $entry = $this->postAs($type, $event);
        $this->assertSame([$type, $event, $type], [$entry->source_type, $entry->source_event, $entry->kind]);

        // A bill's entry is reversed only by the bill's void, which BillVoidsTest shows going through; payables have nothing against it.
        if ($type === 'vendor_bill') {
            $this->assertRefusedFor([Reasons::ENTRY_FROM_DOCUMENT], static fn () => app(Reversal::class)->reverse($entry->id, '2027-05-06', 'Void'));

            return;
        }

        // Its void is a reversal, which goes through too.
        $this->assertSame('reversal', app(Reversal::class)->reverse($entry->id, '2027-05-06', 'Void')->kind);
    }

    public function test_an_entry_of_any_other_source_is_refused(): void
    {
        $this->start();
        $this->assertRefusedFor([Reasons::PAYABLES_ONLY_THROUGH_BILLS], fn () => $this->postAs('for_the_tests', 'posted'));
    }

    private function postAs(string $type, string $event): LedgerEntry
    {
        return app(Posting::class)->post(new EntryInput(new Source($type, 1, $event), '2027-05-05', 'For the tests', $type, [
            new LineInput($this->accountId('2100'), -5000, $this->vendor()->id), new LineInput($this->accountId('5010'), 5000, $this->vendor()->id),
        ]));
    }

    public function test_both_start_dates_are_asked_at_once(): void
    {
        $this->start();
        app(InvoicingSettings::class)->change(['start_date' => '2027-05-01']);
        $draft = app(JournalDrafts::class)->create('2027-05-05', 'Set off', [
            ['account_id' => $this->accountId('2100'), 'amount_minor' => 5000, 'contact_id' => $this->vendor()->id],
            ['account_id' => $this->accountId('1200'), 'amount_minor' => -5000, 'contact_id' => $this->customerOnly()->id],
        ]);

        $this->assertRefusedFor([Reasons::JOURNAL_TO_RECEIVABLES, Reasons::PAYABLES_ONLY_THROUGH_BILLS], fn () => app(JournalDrafts::class)->post($draft));
    }
}
