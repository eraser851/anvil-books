<?php

namespace Tests\Feature\Bills;

use App\Bills\BillsCheck;
use App\Bills\BillSources;
use App\Bills\PayablesSettings;
use App\Journal\JournalDrafts;
use App\Ledger\EntryInput;
use App\Ledger\EntrySources;
use App\Ledger\LineInput;
use App\Ledger\Posting;
use App\Ledger\Reasons;
use App\Ledger\Refused;
use App\Ledger\Reversal;
use App\Ledger\Source;
use App\Models\BillApplication;
use App\Models\BillPayment;
use App\Models\Contact;
use App\Models\CustomerPayment;
use App\Models\DocumentVoid;
use App\Models\Expense;
use App\Models\LedgerEntry;
use App\Models\VendorBill;
use App\Models\VendorBillLine;
use App\Models\VendorCredit;
use App\Models\VendorCreditDraw;
use App\Models\VendorCreditLine;
use App\Models\VendorCreditRefund;
use Closure;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\ReplaysTheLarkspurYear;
use Tests\Support\StagesLarkspurBank;
use Tests\TestCase;

/**
 * The bills' check and the payables rule on the fixtures. The four earlier
 * ones, replayed through the services, know nothing of bills: the documents
 * check says of each what it said before, and passes. Then the bills
 * fixture's two months (tests/Support/LarkspurBills) are put on them from its
 * expected rows, not through the services, which BillsFixtureReplayTest
 * does for those there are (the customer's payment,
 * the expense and the journal entry go through theirs): each entry through
 * Posting, with the numbers the fixture gives, and each row into its table as
 * the fixture says it. Every row fits its table, the check passes with nothing
 * to note, and the three attempts to move payables the old way and the
 * attempt to change the start date are refused as the fixture says.
 */
class BillsCheckFixturesTest extends TestCase
{
    use ReplaysTheLarkspurYear;
    use RunsOnEngines;
    use StagesLarkspurBank;

    private function assertNothingIsSaidOfBills(string $after): void
    {
        $check = app(BillsCheck::class);
        $this->assertSame([[], false, []], [$check->run(), $check->covers(), $check->notes()], $after);
        [$exit, $output] = $this->artisanRun('anvil:documents:check');
        $this->assertSame(0, $exit, "{$after}: {$output}");
        $this->assertStringNotContainsString('bill', $output, $after);
    }

    public function test_the_year_replayed_passes_as_before(): void
    {
        $this->replayTheLarkspurYear();
        $this->assertNothingIsSaidOfBills('the year');
    }

    public function test_the_other_three_replayed_pass_as_before_and_the_bills_fixtures_rows_fit_and_pass(): void
    {
        $this->readTheBankFixture();
        $this->replayLarkspurInvoicing();
        $this->assertNothingIsSaidOfBills('invoicing');
        $this->refreshTheBooks();

        $this->replayLarkspurExpenses();
        $this->assertNothingIsSaidOfBills('expenses, on invoicing');

        $this->replayTheBank(null, end($this->bank['events'])['key']);
        $this->assertNothingIsSaidOfBills('the bank, on expenses');

        $this->putTheBillsFixtureOnThem();
    }

    /** Empty books again, for a replay that starts from the beginning. */
    private function refreshTheBooks(): void
    {
        $this->travelBack();
        $this->migrateFreshOnTheSelectedEngine();
    }

    private function putTheBillsFixtureOnThem(): void
    {
        $expected = json_decode((string) file_get_contents(base_path('tests/Support/LarkspurBills/expected.json')), true, 512, JSON_THROW_ON_ERROR);
        $fixture = json_decode((string) file_get_contents(base_path('tests/Support/LarkspurBills/bills.json')), true, 512, JSON_THROW_ON_ERROR);
        $events = array_column($fixture['events'], null, 'key');
        [$ids, $drafts] = [[], []];

        // Only a document's own void reverses its entry (BillVoidsTest, SettlementVoidsTest). The rows here are written by hand, so that rule is set aside while they are.
        foreach ([VendorBill::DOCUMENT_TYPE, BillPayment::DOCUMENT_TYPE] as $type) {
            app(EntrySources::class)->register($type, static fn (array $ids): array => [], null, 'document', 'by a void', 'Void of', static fn (int $entryId): bool => true);
        }

        foreach ($expected['entries'] as $entry) {
            // The start date comes after the entry of October 1 that kept September's bill the old way.
            if ($entry['date'] >= $expected['payables_settings']['start_date'] && app(PayablesSettings::class)->startDate() === null) {
                $this->travelTo($expected['payables_settings']['start_date'].' 12:00:00');
                app(PayablesSettings::class)->setStartDate($expected['payables_settings']['start_date']);
            }

            $this->travelTo("{$entry['posted_on']} 12:00:00");
            $lines = array_map(fn (array $line): array => ['account_id' => $this->accountId($line['account']), 'amount_minor' => $line['debit'] - $line['credit'], 'contact_id' => $this->contactNamed($line['contact']), 'memo' => $line['memo']], $entry['lines']);
            $posted = match ($entry['kind']) {
                'reversal' => app(Reversal::class)->reverse($ids[$entry['reverses']], $entry['date'], $entry['memo']),
                'journal' => app(JournalDrafts::class)->post(app(JournalDrafts::class)->create($entry['date'], $entry['memo'], $lines)),
                'customer_payment' => $this->entryOf(CustomerPayment::class, fn () => $this->replayEvent($events[$entry['key']], $drafts)),
                'expense' => $this->entryOf(Expense::class, fn () => $this->recordFromTheFixture('expense', $events[$entry['key']], $entry['key'])),
                default => app(Posting::class)->post(new EntryInput(new Source($entry['source']['type'], $entry['source']['id'], $entry['source']['event']), $entry['date'], $entry['memo'], $entry['kind'],
                    array_map(static fn (array $line): LineInput => new LineInput($line['account_id'], $line['amount_minor'], $line['contact_id'], $line['memo']), $lines))),
            };
            $this->assertSame([$entry['number'], $entry['id'], $entry['source']['id']], [$posted->number, $posted->id, $posted->source_id]);
            $ids[$entry['number']] = $posted->id;
        }

        BillSources::register(app(EntrySources::class));
        $this->writeTheRows($expected, $ids);
        $check = app(BillsCheck::class);
        $this->assertSame([], $check->run());
        $this->assertSame([[], 9 + 2 + 8 + 1], [$check->notes(), $check->count()], 'the bill carried in is what payables held on October 1');
        [$exit, $output] = $this->artisanRun('anvil:documents:check');
        $this->assertSame(0, $exit, $output);

        $this->assertTheAttemptsAreRefused(array_column($fixture['not_posted'], null, 'key'));
    }

    /**
     * The entry of the document a service records.
     *
     * @param  class-string<CustomerPayment|Expense>  $model
     */
    private function entryOf(string $model, Closure $record): LedgerEntry
    {
        $record();

        return LedgerEntry::query()->findOrFail($model::query()->orderByDesc('id')->firstOrFail()->entry_id);
    }

    /**
     * Each expected row into its table, through its model, as the fixture gives it.
     *
     * @param  array<string, mixed>  $expected
     * @param  array<string, int>  $ids  entry number => id
     */
    private function writeTheRows(array $expected, array $ids): void
    {
        $entry = static fn (?string $number): ?int => $number === null ? null : $ids[$number];
        // "Bill payment 6" => 6
        $named = static fn (?string $label): ?int => $label === null ? null : (int) preg_replace('/\D/', '', $label);
        $key = static fn (string $key): string => strlen($key) === 32 ? $key : md5($key);
        $kept = static fn (array $row): array => ['id' => $row['id'], 'request_key' => $key($row['request_key']), 'recorded_at' => ($row['recorded_on'] ?? $row['date']).' 12:00:00', 'recorded_by' => 1];
        $document = fn (array $row): array => ['contact_id' => $this->contactNamed($row['vendor']), 'memo' => $row['memo'], 'entry_id' => $entry($row['entry'])] + $kept($row);
        $line = fn (array $row): array => ['line_no' => $row['line_no'], 'account_id' => $this->accountId($row['account']), 'amount_minor' => $row['amount'], 'memo' => $row['memo']];
        $paid = fn (array $row): array => ['account_id' => $this->accountId($row['account']), 'amount_minor' => $row['amount'], 'method' => $row['method'], 'reference' => $row['reference']];

        foreach ($expected['vendor_bills'] as $row) {
            VendorBill::query()->create($document($row) + ['kind' => $row['kind'], 'number' => $row['number'], 'bill_date' => $row['bill_date'], 'due_date' => $row['due_date'], 'total_minor' => $row['total'], 'copied_from_vendor_bill_id' => $named($row['copied_from'])]);
            array_map(static fn (array $of): VendorBillLine => VendorBillLine::query()->create(['vendor_bill_id' => $row['id']] + $line($of)), $row['lines']);
        }

        foreach ($expected['vendor_credits'] as $row) {
            VendorCredit::query()->create($document($row) + ['kind' => $row['kind'], 'number' => $row['number'], 'credit_date' => $row['credit_date'], 'vendor_bill_id' => $named($row['bill']), 'total_minor' => $row['total']]);
            array_map(static fn (array $of): VendorCreditLine => VendorCreditLine::query()->create(['vendor_credit_id' => $row['id']] + $line($of)), $row['lines']);
        }

        foreach ($expected['bill_payments'] as $row) {
            BillPayment::query()->create($document($row) + $paid($row) + ['payment_date' => $row['payment_date'], 'copied_from_bill_payment_id' => $named($row['copied_from'])]);
        }

        $places = [];

        foreach ($expected['bill_applications'] as $row) {
            BillApplication::query()->create($kept($row) + [
                'vendor_bill_id' => $named($row['bill']), 'from_type' => $row['from'], 'from_id' => $named($row['from_document']), 'amount_minor' => $row['amount'], 'applied_date' => $row['date'],
                'reason' => $row['reason'], 'releases_application_id' => $row['releases'], 'line_no' => $places[$row['request_key']] = ($places[$row['request_key']] ?? 0) + 1,
            ]);
        }

        foreach ($expected['vendor_credit_refunds'] as $row) {
            VendorCreditRefund::query()->create($document($row) + $paid($row) + ['refund_date' => $row['refund_date']]);
        }

        foreach ($expected['vendor_credit_draws'] as $row) {
            VendorCreditDraw::query()->create(['id' => $row['id'], 'refund_id' => $named($row['refund']), 'from_type' => $row['from'], 'from_id' => $named($row['from_document']), 'amount_minor' => $row['amount']]);
        }

        foreach ($expected['voids'] as $row) {
            DocumentVoid::query()->create(['id' => $row['id'], 'document_type' => $row['document_type'], 'document_id' => $named($row['document']), 'void_date' => $row['date'], 'reason' => $row['reason'],
                'reversal_entry_id' => $entry($row['reversal_entry']), 'request_key' => $key($row['key']), 'voided_at' => "{$row['date']} 12:00:00", 'voided_by' => 1]);
        }

        foreach (['vendor_bills', 'vendor_bill_lines', 'vendor_credits', 'vendor_credit_lines', 'bill_payments', 'bill_applications', 'vendor_credit_refunds', 'vendor_credit_draws', 'voids'] as $table) {
            $this->assertSame($expected['last_ids'][$table], (int) DB::table($table)->max('id'), $table);
        }
    }

    /** @param array<string, array<string, mixed>> $attempts */
    private function assertTheAttemptsAreRefused(array $attempts): void
    {
        $line = fn (array $line): array => ['account_id' => $this->accountId($line['account']), 'amount_minor' => $line['amount'], 'memo' => $line['memo']];
        $journal = $attempts['journal-on-payables']['journal'];
        $draft = app(JournalDrafts::class)->create($journal['date'], $journal['memo'], array_map(fn (array $of): array => $line($of) + ['contact_id' => $this->customerIds[$of['contact']]], $journal['lines']));
        $this->assertRefusedAsSaid($attempts['journal-on-payables'], static fn () => app(JournalDrafts::class)->post($draft));

        foreach (['expense-on-payables' => 'expense', 'vendor-refund-on-payables' => 'vendor_refund'] as $key => $kind) {
            $this->assertRefusedAsSaid($attempts[$key], fn () => $this->recordFromTheFixture($kind, $attempts[$key][$kind], $key));
        }

        $this->assertRefusedAsSaid($attempts['second-start-date'], static fn () => app(PayablesSettings::class)->setStartDate($attempts['second-start-date']['payables_start']['start_date']));
    }

    /** @param array<string, mixed> $attempt */
    private function assertRefusedAsSaid(array $attempt, Closure $try): void
    {
        $this->assertContains($attempt['refused_because'], [[Reasons::PAYABLES_ONLY_THROUGH_BILLS], [Reasons::START_DATE_FIXED]]);
        $before = [DB::table('ledger_entries')->count(), DB::table('expenses')->count(), DB::table('activity_history')->count()];

        try {
            $try();
        } catch (Refused $refused) {
            $this->assertSame($attempt['refused_because'], $refused->reasons(), $attempt['key']);
            $this->assertSame($before, [DB::table('ledger_entries')->count(), DB::table('expenses')->count(), DB::table('activity_history')->count()], "{$attempt['key']} wrote something");

            return;
        }

        $this->fail("{$attempt['key']} was not refused.");
    }

    private function contactNamed(?string $name): ?int
    {
        return $name === null ? null : (int) Contact::query()->where('name', $name)->sole()->id;
    }
}
