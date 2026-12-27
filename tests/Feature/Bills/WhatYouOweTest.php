<?php

namespace Tests\Feature\Bills;

use App\Bills\BillFilter;
use App\Bills\BillList;
use App\Bills\BillsHome;
use App\Bills\CarriedInCheck;
use App\Bills\Payables;
use App\Bills\PayablesSettings;
use App\Bills\PaymentsByVendor;
use App\Bills\VendorPage;
use App\Bills\WhatYouOweReport;
use App\Contacts\Contacts;
use App\Csv\CsvWriter;
use App\Models\Contact;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\RecordsBills;
use Tests\TestCase;

/**
 * What you owe (App\Bills\Payables, WhatYouOweReport) and Home's figures of
 * bills (BillsHome), on small books: the ages at their edges, a date in the
 * past, credits, what is carried in, voids in a later month, and what a
 * difference from the ledger comes from. The fixture's figures are compared in
 * BillsFixtureReplayTest.
 */
class WhatYouOweTest extends TestCase
{
    use RecordsBills;
    use RunsOnEngines;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startBillBooks();
    }

    /** The vendor of these tests is one that payables owed nothing before May 1, so its row is of the bills here alone. */
    protected function vendor(string $name = 'Corliss Fuel and Auto'): Contact
    {
        return Contact::query()->where('name', $name)->firstOrFail();
    }

    private function owe(string $date = '2027-05-10'): WhatYouOweReport
    {
        return app(Payables::class)->owedOn($date);
    }

    /** What was owed by journal entry before May 1, carried in vendor by vendor, so what you owe and payables agree. */
    private function carryInTheRest(): void
    {
        foreach (app(CarriedInCheck::class)->byVendor() as $contact => $row) {
            $row['difference'] === 0 ?: $this->carryInABill(['contact_id' => $contact, 'number' => null, 'total_minor' => $row['difference']], "rest {$contact}");
        }
    }

    /** @return array<string, mixed>|null the vendor's row, without its name */
    private function rowOf(WhatYouOweReport $report): ?array
    {
        $row = array_column($report->vendors, null, 'contact_id')[$this->vendor()->id] ?? null;

        return $row === null ? null : array_diff_key($row, ['contact_id' => 0, 'vendor' => 0]);
    }

    /** @param array<string, int> $buckets @return array<string, mixed> a row that is what payables hold */
    private static function row(array $buckets, int $credit, int $total): array
    {
        return ['buckets' => $buckets, 'credit_minor' => $credit, 'total_minor' => $total, 'payables_minor' => $total, 'difference_minor' => 0];
    }

    /** @return list<list<string>> a CSV's rows, its byte-order mark taken off */
    private static function rows(string $csv): array
    {
        self::assertStringStartsWith(CsvWriter::BOM, $csv);

        return array_map(static fn (string $line): array => array_map(strval(...), str_getcsv($line, ',', '"', '')), explode("\r\n", rtrim(substr($csv, 3), "\r\n")));
    }

    public function test_a_bill_is_in_the_age_of_its_days_late_and_due_today_is_not_late(): void
    {
        $this->recordBill($this->billForm(['bill_date' => '2027-05-02', 'due_date' => '2027-05-10']), 'bill');

        foreach ([
            '2027-05-02' => ['not-due', 0, 'open'], '2027-05-10' => ['not-due', 0, 'open'], '2027-05-11' => ['1-30', 1, 'overdue'], '2027-06-09' => ['1-30', 30, 'overdue'], '2027-06-10' => ['31-60', 31, 'overdue'],
            '2027-07-09' => ['31-60', 60, 'overdue'], '2027-07-10' => ['61-90', 61, 'overdue'], '2027-08-08' => ['61-90', 90, 'overdue'], '2027-08-09' => ['over-90', 91, 'overdue'],
        ] as $date => [$bucket, $days, $status]) {
            $report = $this->owe($date);
            $bill = array_column($report->bills, null, 'label')['Bill 1'];
            $this->assertSame([$bucket, $days, $status], [$bill['bucket'], $bill['days_late'], $bill['status']], $date);
            $this->assertSame([5000], array_values(array_filter($this->rowOf($report)['buckets'])), $date);
            $this->assertSame(5000, $this->rowOf($report)['buckets'][$bucket], $date);
            $this->assertSame($days > 0 ? [5000, 1] : [0, 0], [$report->overdueMinor, $report->overdueCount], $date);
        }

        $this->assertNull($this->rowOf($this->owe('2027-05-01')), 'not yet a bill');
        $this->assertSame(['not-due', '1-30', '31-60', '61-90', 'over-90'], array_column($this->owe()->buckets, 'key'));
    }

    public function test_a_past_date_is_read_as_it_stood_with_what_was_paid_credited_and_voided_by_then(): void
    {
        $this->carryInTheRest();
        $none = array_fill_keys(array_column(Payables::BUCKETS, 'key'), 0);
        $first = $this->recordBill($this->billForm(['bill_date' => '2027-05-01', 'due_date' => '2027-05-04']), 'first');
        $second = $this->recordBill($this->billForm(['bill_date' => '2027-05-02', 'total_minor' => 7000]), 'second');
        // $90.00 paid on May 5: the first bill whole, $10.00 of the second, and $30.00 left over.
        $payment = $this->payBills($this->billPaymentForm(['payment_date' => '2027-05-05', 'amount_minor' => 9000, 'keep_credit' => true], [[$first, 5000], [$second, 1000]]), 'pay');
        $this->useOn($payment, $second, 500, 'use', '2027-05-07');
        $this->voidIt($payment, '2027-05-09');
        $this->voidIt($second, '2027-05-10');

        foreach ([
            '2027-05-01' => [['not-due' => 5000], 0, 5000],
            '2027-05-04' => [['not-due' => 12000], 0, 12000],
            '2027-05-05' => [['not-due' => 6000], -3000, 3000],
            '2027-05-07' => [['not-due' => 5500], -2500, 3000],
            '2027-05-09' => [['not-due' => 7000, '1-30' => 5000], 0, 12000],
            '2027-05-10' => [['1-30' => 5000], 0, 5000],
        ] as $date => [$buckets, $credit, $total]) {
            $report = $this->owe($date);
            $this->assertSame(self::row(array_replace($none, $buckets), $credit, $total), $this->rowOf($report), $date);
            $this->assertSame([true, null, [], 0], [$report->matchesTheLedger(), $report->from, $report->apart(), $report->differenceMinor], $date);
        }

        // The status of each on those days, and in what order: by due date.
        $status = static fn (string $date): array => array_column(app(Payables::class)->billsOn($date, $first->contact_id), 'status', 'label');
        [$one, $two] = [$first->label(), $second->label()];
        $this->assertSame([$one => 'open', $two => 'open'], $status('2027-05-04'));
        $this->assertSame([$one => 'paid', $two => 'part_paid'], $status('2027-05-05'));
        $this->assertSame([$one => 'overdue', $two => 'open'], $status('2027-05-09'));
        $this->assertSame([$one => 'overdue', $two => 'void'], $status('2027-05-10'));
    }

    public function test_a_void_in_a_later_month_leaves_the_month_before_as_it_was(): void
    {
        $this->carryInTheRest();
        $bill = $this->recordBill($this->billForm(['bill_date' => '2027-05-03', 'due_date' => '2027-05-03']), 'bill');
        $this->travelTo('2027-06-04 12:00:00');
        $this->voidIt($bill, '2027-06-02');

        $this->assertSame([5000, '1-30'], [$this->rowOf($this->owe('2027-05-31'))['total_minor'], array_column($this->owe('2027-05-31')->bills, 'bucket', 'label')[$bill->label()]]);
        $this->assertSame(5000, $this->rowOf($this->owe('2027-06-01'))['total_minor']);
        $this->assertNull($this->rowOf($this->owe('2027-06-02')));
        $this->assertTrue($this->owe('2027-05-31')->matchesTheLedger() && $this->owe('2027-06-02')->matchesTheLedger());
    }

    public function test_a_vendor_with_only_a_credit_has_a_row_below_zero(): void
    {
        $this->carryInTheRest();
        $total = $this->owe()->owedMinor();
        $credit = $this->recordCredit($this->creditForm(), 'credit');
        $report = $this->owe();

        $this->assertSame([-2000, -2000, 0], [$this->rowOf($report)['credit_minor'], $this->rowOf($report)['total_minor'], array_sum($this->rowOf($report)['buckets'])]);
        $this->assertSame([$total - 2000, 2000, true], [$report->owedMinor(), $report->creditsMinor(), $report->matchesTheLedger()]);
        $this->assertNotContains($this->vendor()->id, array_column($report->bills, 'contact_id'));

        // Once it is refunded there is no row.
        $this->refundCredit($this->creditRefundForm([[$credit, 2000]]), 'refund');
        $this->assertNull($this->rowOf($this->owe()));
        $this->assertTrue($this->owe()->matchesTheLedger());
    }

    public function test_a_credit_equal_to_what_is_owed_still_shows_the_vendor(): void
    {
        $this->carryInTheRest();
        $this->recordBill($this->billForm(['total_minor' => 2000]), 'bill');
        $this->recordCredit($this->creditForm(), 'credit');

        $row = $this->rowOf($this->owe());
        $this->assertSame([2000, -2000, 0], [$row['buckets']['not-due'], $row['credit_minor'], $row['total_minor']]);
    }

    public function test_what_was_carried_in_ages_by_its_own_dates_and_a_day_before_the_start_says_why_it_differs(): void
    {
        $this->assertSame(WhatYouOweReport::CARRIED_IN, $this->owe('2027-05-01')->from, 'nothing is carried in yet');
        $this->assertGreaterThan(0, count($this->owe('2027-05-01')->apart()));
        $this->carryInTheRest();
        $this->assertTrue($this->owe('2027-05-01')->matchesTheLedger());

        // $80.00 of April 20, due 30 days later, that payables never held.
        $this->carryInABill();
        $report = $this->owe('2027-05-21');
        $bill = array_column($report->bills, null, 'contact_id')[$this->vendor()->id];
        $this->assertSame([true, 'K-1', '2027-05-20', 1, '1-30', 8000], [$bill['carried_in'], $bill['number'], $bill['due_date'], $bill['days_late'], $bill['bucket'], $bill['owed_minor']]);
        $this->assertSame([WhatYouOweReport::CARRIED_IN, 8000, false], [$report->from, $report->differenceMinor, $report->matchesTheLedger()]);
        $this->assertSame([$this->vendor()->id], array_column($report->apart(), 'contact_id'));

        // Before the start date the ledger alone is the record.
        $this->assertSame(WhatYouOweReport::BEFORE_THE_START, $this->owe('2027-04-30')->from);
        $this->assertSame(0, $this->owe('2027-04-01')->overdueCount);
    }

    public function test_documents_and_ledger_apart_behind_the_apps_back_are_told_from_what_was_carried_in(): void
    {
        $this->carryInTheRest();
        $bill = $this->recordBill($this->billForm(), 'bill');
        DB::table('vendor_bills')->where('id', $bill->id)->update(['total_minor' => 5100]);

        $report = $this->owe();
        $this->assertSame([WhatYouOweReport::IN_THE_DOCUMENTS, 100], [$report->from, $report->differenceMinor]);
        // Two that cancel out are named too.
        DB::table('vendor_bills')->where('contact_id', $this->vendor('Cedar Lane Properties')->id)->decrement('total_minor', 100);
        $report = $this->owe();
        $this->assertSame([0, false, 2], [$report->differenceMinor, $report->matchesTheLedger(), count($report->apart())]);
    }

    public function test_with_no_start_date_nothing_is_listed_and_what_payables_hold_is_said(): void
    {
        app(PayablesSettings::class)->setStartDate(null);
        $held = -(int) DB::table('ledger_lines')->where('account_id', $this->accountId('2100'))->where('entry_date', '<=', '2027-05-10')->sum('amount_minor');
        $report = $this->owe();

        $this->assertSame([[], [], 0, 0, true], [$report->vendors, $report->bills, $report->owedMinor(), $report->overdueCount, $report->isEmpty()]);
        $this->assertSame([$held, -$held], [$report->payablesMinor, $report->differenceMinor]);
        $this->assertSame($held === 0 ? null : WhatYouOweReport::NOT_STARTED, $report->from);

        // Every other reading of bills is empty.
        $this->assertNull(app(BillsHome::class)->on('2027-05-10'));
        $list = app(BillList::class)->read(new BillFilter, '2027-05-10');
        $this->assertSame([[], 0, 0, 0, 1], [$list->rows, $list->count, $list->totalMinor, $list->owedMinor, $list->lastPage]);
        $this->assertSame([], app(PaymentsByVendor::class)->between('2027-01-01', '2027-12-31')['rows']);
        $this->assertCount(1, self::rows(app(PaymentsByVendor::class)->csv('2027-01-01', '2027-12-31')));
        $this->assertCount(1, self::rows(app(BillList::class)->csv(new BillFilter, '2027-05-10')));
        $page = app(VendorPage::class)->on($this->vendor(), '2027-01-01', '2027-12-31', '2027-05-10');
        $this->assertSame([0, 0, 0, [], [], [], []], [$page['owed_minor'], $page['held_minor'], $page['total_minor'], $page['open_bills'], $page['held'], $page['documents'], $page['by_account']]);
    }

    public function test_the_csv_has_a_row_for_each_vendor_the_totals_and_the_account(): void
    {
        $this->carryInTheRest();
        $this->recordBill($this->billForm(['bill_date' => '2027-05-01', 'due_date' => '2027-05-09']), 'late');
        $this->recordBill($this->billForm(['total_minor' => 1250]), 'open');
        $this->recordCredit($this->creditForm(), 'credit');
        app(Contacts::class)->change($this->vendor(), ['name' => '=Corliss']);
        $report = $this->owe();
        $rows = self::rows($report->csv());

        $this->assertSame(['Vendor', 'Not due', '1 to 30 days', '31 to 60', '61 to 90', 'Over 90', 'Credit', 'Total'], $rows[0]);
        $this->assertSame(["'=Corliss", '12.50', '50.00', '0.00', '0.00', '0.00', '-20.00', '42.50'], $rows[1]);
        $this->assertSame(count($report->vendors) + 3, count($rows));
        $total = number_format($report->owedMinor() / 100, 2, '.', '');
        $this->assertSame(['Totals', $total], [$rows[count($rows) - 2][0], $rows[count($rows) - 2][7]]);
        $this->assertSame(['2100 Accounts payable on May 10, 2027', '', '', '', '', '', '', $total], $rows[count($rows) - 1]);
    }

    public function test_home_counts_what_is_late_and_what_is_due_from_today_to_seven_days_on(): void
    {
        $this->carryInTheRest();
        $before = app(BillsHome::class)->on('2027-05-10');

        foreach (['2027-05-09' => 100, '2027-05-10' => 200, '2027-05-17' => 400, '2027-05-18' => 800] as $due => $amount) {
            $this->recordBill($this->billForm(['bill_date' => '2027-05-02', 'due_date' => $due, 'total_minor' => $amount]), "due {$due}");
        }

        $this->recordCredit($this->creditForm(), 'credit');
        $home = app(BillsHome::class)->on('2027-05-10');
        $this->assertSame([100, 1], [$home['overdue_minor'] - $before['overdue_minor'], $home['overdue_count'] - $before['overdue_count']]);
        $this->assertSame([600, 2], [$home['due_soon_minor'] - $before['due_soon_minor'], $home['due_soon_count'] - $before['due_soon_count']]);
        $this->assertSame(['2027-05-17', 2000, 0, -500], [$home['due_soon_through'], $home['credits_minor'], $home['difference_minor'], $home['owed_minor'] - $before['owed_minor']]);
        $this->assertSame($home['owed_minor'], $home['payables_minor']);
    }
}
