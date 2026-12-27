<?php

namespace Tests\Feature\Bills;

use App\Bills\BillFilter;
use App\Bills\BillList;
use App\Bills\BillReading;
use App\Bills\Payables;
use App\Csv\CsvWriter;
use App\Ledger\Lock;
use App\Ledger\Reasons;
use App\Ledger\Refusal;
use App\Models\VendorBill;
use App\Models\VendorCredit;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\RecordsBills;
use Tests\TestCase;

/**
 * The bills list with its filters and CSV (App\Bills\BillList), and one bill
 * read whole with what can be done with it (App\Bills\BillReading), on small
 * books.
 */
class BillListTest extends TestCase
{
    use RecordsBills;
    use RunsOnEngines;

    private const TODAY = '2027-05-10';

    protected function setUp(): void
    {
        parent::setUp();
        $this->startBillBooks();
    }

    /** One bill of each status on May 10: 1 paid, 2 overdue, 3 part paid, 4 open and of Cedar Lane, 5 void. */
    private function oneOfEach(): void
    {
        $cedar = $this->vendor('Cedar Lane Properties')->id;
        $paid = $this->recordBill($this->billForm(['bill_date' => '2027-05-01', 'number' => 'A-1']), 'paid');
        $this->recordBill($this->billForm(['bill_date' => '2027-05-02', 'due_date' => '2027-05-09', 'total_minor' => 700], [['5010', 1000, 'Felt'], ['6030', -300]]), 'overdue');
        $part = $this->recordBill($this->billForm(['bill_date' => '2027-05-03', 'total_minor' => 900]), 'part');
        $this->recordBill($this->billForm(['bill_date' => '2027-05-04', 'due_date' => '2027-05-20', 'contact_id' => $cedar, 'total_minor' => 1100]), 'open');
        $void = $this->recordBill($this->billForm(['bill_date' => '2027-05-05', 'total_minor' => 1300]), 'void');
        $this->payBills($this->billPaymentForm(['payment_date' => '2027-05-06', 'amount_minor' => 5400], [[$paid, 5000], [$part, 400]]), 'pay');
        $this->voidIt($void, '2027-05-08');
    }

    /** @return list<string> */
    private function listed(BillFilter $filter, string $date = self::TODAY): array
    {
        return array_column(app(BillList::class)->read($filter, $date)->rows, 'label');
    }

    public function test_the_list_is_newest_first_and_every_filter_works_alone_and_together(): void
    {
        $this->oneOfEach();
        $report = app(BillList::class)->read(new BillFilter, self::TODAY);

        $this->assertSame([['Bill 4', 'open'], ['Bill 3', 'part_paid'], ['Bill 2', 'overdue'], ['Bill 1', 'paid']], array_map(static fn (array $row): array => [$row['label'], $row['status']], $report->rows));
        $this->assertSame([4, 1, 5000 + 700 + 900 + 1100, 700 + 500 + 1100], [$report->count, $report->voids, $report->totalMinor, $report->owedMinor]);
        $this->assertSame(['Cedar Lane Properties', 'Keyline Parts Supply'], [$report->rows[0]['vendor'], $report->rows[1]['vendor']]);
        $this->assertSame([900, 400, 500, 'Part paid'], [$report->rows[1]['total_minor'], $report->rows[1]['settled_minor'], $report->rows[1]['owed_minor'], $report->rows[1]['status_label']]);

        foreach (array_combine(array_keys(Payables::STATUS_LABELS), [['Bill 5'], ['Bill 1'], ['Bill 2'], ['Bill 3'], ['Bill 4']]) as $status => $labels) {
            $this->assertSame($labels, $this->listed(new BillFilter(status: $status)), $status);
        }

        $this->assertSame(['Bill 5', 'Bill 4', 'Bill 3', 'Bill 2', 'Bill 1'], $this->listed(new BillFilter(showVoids: true)));
        $this->assertSame(['Bill 4'], $this->listed(new BillFilter(contactId: $this->vendor('Cedar Lane Properties')->id)));
        $this->assertSame(['Bill 3', 'Bill 2'], $this->listed(new BillFilter('2027-05-02', '2027-05-03')));
        $this->assertSame([], $this->listed(new BillFilter('2027-05-02', '2027-05-03', status: Payables::STATUS_PAID)));
        $void = app(BillList::class)->read(new BillFilter(status: Payables::STATUS_VOID), self::TODAY);
        $this->assertSame([1, 1, 0, 0, '2027-05-08'], [$void->count, $void->voids, $void->totalMinor, $void->owedMinor, $void->rows[0]['void_date']]);
    }

    public function test_a_past_day_has_that_days_statuses_and_a_bill_dated_ahead_is_read_on_its_own_day(): void
    {
        $this->oneOfEach();
        $this->assertSame(['Bill 5' => 'open', 'Bill 4' => 'open', 'Bill 3' => 'open', 'Bill 2' => 'open', 'Bill 1' => 'open'], array_column(app(BillList::class)->read(new BillFilter, '2027-05-05')->rows, 'status', 'label'));

        $ahead = $this->recordBill($this->billForm(['bill_date' => '2027-05-30']), 'ahead');
        $row = app(BillList::class)->read(new BillFilter, self::TODAY)->rows[0];
        $this->assertSame([$ahead->label(), 'open', 5000, 0], [$row['label'], $row['status'], $row['owed_minor'], $row['days_late']]);
        $this->assertNotContains($ahead->label(), array_column(app(Payables::class)->owedOn(self::TODAY)->bills, 'label'), 'it is not owed yet');
    }

    public function test_a_long_list_has_pages_whose_totals_are_of_all_of_it(): void
    {
        for ($n = 1; $n <= BillList::PER_PAGE + 1; $n++) {
            $this->recordBill($this->billForm(['total_minor' => $n]), "bill {$n}");
        }

        $sum = array_sum(range(1, BillList::PER_PAGE + 1));
        [$first, $second, $past] = array_map(static fn (int $page) => app(BillList::class)->read(new BillFilter, self::TODAY, $page), [0, 2, 9]);
        $this->assertSame([1, 2, BillList::PER_PAGE, $sum], [$first->page, $first->lastPage, count($first->rows), $first->owedMinor]);
        $this->assertSame([2, ['Bill 1'], $sum], [$second->page, array_column($second->rows, 'label'), $second->totalMinor]);
        $this->assertSame(2, $past->page);
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function badFilters(): array
    {
        return ['a date' => [['from' => '2027-02-30']], 'a range' => [['from' => '2027-05-02', 'to' => '2027-05-01']], 'a status' => [['status' => 'late']]];
    }

    /** @param array<string, mixed> $filter */
    #[DataProvider('badFilters')]
    public function test_a_filter_that_means_nothing_is_an_error(array $filter): void
    {
        $this->expectException(InvalidArgumentException::class);
        new BillFilter(...$filter);
    }

    public function test_the_csv_has_a_row_for_each_line_and_each_column_adds_up(): void
    {
        $this->oneOfEach();
        $this->carryInABill(['memo' => 'Old']);
        $csv = app(BillList::class)->csv(new BillFilter(showVoids: true), self::TODAY);
        $this->assertStringStartsWith(CsvWriter::BOM, $csv);
        $rows = array_map(static fn (string $line): array => array_map(strval(...), str_getcsv($line, ',', '"', '')), explode("\r\n", rtrim(substr($csv, 3), "\r\n")));

        $this->assertSame(BillList::CSV_HEADER, array_shift($rows));
        $this->assertSame(['Bill 6', 'Keyline Parts Supply', 'K-1', '2027-04-20', '2027-05-20', '', 'Carried in', '80.00', '', '80.00', '80.00', 'Open', ''], $rows[0]);
        $this->assertSame(['Bill 1', 'Keyline Parts Supply', 'A-1', '2027-05-01', '2027-05-31', '5010', 'Parts used', '50.00', '', '50.00', '0.00', 'Paid', ''], $rows[1]);
        $this->assertSame([['5010', 'Parts used', '10.00', 'Felt', '7.00', '7.00', 'Overdue', ''], ['6030', 'Van fuel and upkeep', '-3.00', '', '', '', 'Overdue', '']], [array_slice($rows[2], 5), array_slice($rows[3], 5)]);
        $this->assertSame(['13.00', '0.00', 'Void', '2027-05-08'], array_slice($rows[6], 9));
        $standing = array_filter($rows, static fn (array $row): bool => $row[12] === '');
        $report = app(BillList::class)->read(new BillFilter, self::TODAY);
        $cents = static fn (int $column): int => array_sum(array_map(static fn (array $row): int => (int) round(100 * (float) $row[$column]), $standing));
        $this->assertSame([$report->totalMinor, $report->totalMinor, $report->owedMinor], [$cents(7), $cents(9), $cents(10)]);
    }

    /** @param array{allowed: bool, refusals: list<Refusal>} $action @return list<string> its reasons, none when it is allowed */
    private function reasons(array $action): array
    {
        $this->assertSame($action['refusals'] === [], $action['allowed']);

        return array_map(static fn (Refusal $refusal): string => $refusal->reason, $action['refusals']);
    }

    public function test_one_bill_is_read_with_everything_put_on_it_by_a_day(): void
    {
        $bill = $this->recordBill($this->billForm(['bill_date' => '2027-05-01', 'number' => 'K-77', 'total_minor' => 9000], [['5010', 6000], ['6030', 3000]]), 'bill');
        $credit = $this->recordCredit($this->creditForm(['credit_date' => '2027-05-03', 'vendor_bill_id' => $bill->id, 'total_minor' => 1000, 'memo' => 'A string returned']), 'credit');
        $payment = $this->payBills($this->billPaymentForm(['payment_date' => '2027-05-04', 'amount_minor' => 5000, 'reference' => '1210'], [[$bill, 5000]]), 'pay');
        $reading = app(BillReading::class);
        $before = $this->rowsWritten();
        $page = $reading->on($bill, self::TODAY);

        $this->assertSame([$bill->id, self::TODAY, 'part_paid', 3000, 6000], [$page['document']->id, $page['on'], $page['figures']['status'], $page['figures']['owed_minor'], $page['figures']['settled_minor']]);
        $this->assertSame([['5010', 6000], ['6030', 3000]], array_map(static fn ($line): array => [$line->account->code, $line->amount_minor], $page['lines']));
        $this->assertSame([
            ['2027-05-03', $credit->label(), 'A string returned', 1000, true, true],
            ['2027-05-04', $payment->label(), 'check 1210', 5000, true, true],
        ], array_map(static fn (array $row): array => [$row['date'], $row['label'], $row['words'], $row['amount']->minor(), $row['stands'], $row['take_off']['allowed']], $page['settled']));
        $this->assertSame([$credit->id, 1000, null], [$page['credits'][0]['document']->id, $page['credits'][0]['amount']->minor(), $page['credits'][0]['void_date']]);
        $this->assertSame([[], []], [$this->reasons($page['actions']['record_payment']), $this->reasons($page['actions']['record_credit'])]);
        $this->assertSame([null, null, [], [], []], [$page['void'], $page['copied_from'], $page['copies'], $page['receipts'], $page['receipts_taken_off']]);

        // What stands in the way of a void is the service's own answer.
        $this->assertNotSame([], $this->reasons($page['actions']['void']));
        $this->assertSame($before, $this->rowsWritten(), 'reading writes nothing');

        // Taken off again: both rows are listed, neither stands. On the day before, the first one does.
        $this->takeOff($payment->applications()->firstOrFail(), '2027-05-09');
        $settled = $reading->on($bill, self::TODAY)['settled'];
        $this->assertSame([[1000, true], [5000, false], [-5000, false]], array_map(static fn (array $row): array => [$row['amount']->minor(), $row['stands']], $settled));
        $this->assertSame(['The wrong bill', null], [$settled[2]['reason'], $settled[2]['take_off']]);
        $this->assertSame([true, true], array_column($reading->on($bill, '2027-05-08')['settled'], 'stands'));
    }

    public function test_what_can_be_done_with_a_paid_a_void_and_a_carried_in_bill_and_in_closed_books(): void
    {
        $reading = app(BillReading::class);
        $paid = $this->recordBill($this->billForm(['bill_date' => '2027-05-01']), 'paid');
        $this->payBills($this->billPaymentForm([], [[$paid, 5000]]), 'pay');
        $actions = $reading->on($paid, self::TODAY)['actions'];
        $this->assertSame([Reasons::APPLICATION_OVER_OPEN_BALANCE], $this->reasons($actions['record_payment']));
        $this->assertSame('Nothing is owed on Bill 1 any more, so there is nothing to pay on it.', $actions['record_payment']['refusals'][0]->sentence);
        $this->assertSame([], $this->reasons($actions['record_credit']), 'a paid bill can still be credited');
        $this->recordCredit($this->creditForm(['vendor_bill_id' => $paid->id, 'total_minor' => 5000]), 'credit');
        $this->assertSame([Reasons::CREDIT_OVER_BILL], $this->reasons($reading->on($paid, self::TODAY)['actions']['record_credit']), 'until its credits are the whole of it');

        $void = $this->recordBill($this->billForm(), 'void');
        $this->voidIt($void);
        $page = $reading->on($void, self::TODAY);
        $this->assertSame(['void', 0, '2027-05-10', 'Entered twice'], [$page['figures']['status'], $page['figures']['owed_minor'], $page['void']['date'], $page['void']['reason']]);

        foreach ($page['actions'] as $name => $action) {
            $this->assertNotSame([], $this->reasons($action), $name);
        }

        $carriedIn = $reading->on($this->carryInABill(), self::TODAY);
        $this->assertSame([null, [], []], [$carriedIn['entry'], $carriedIn['lines'], $this->reasons($carriedIn['actions']['record_payment'])]);
        $this->assertSame([Reasons::CARRIED_IN_ITEM], $this->reasons($carriedIn['actions']['void']));

        $open = $this->recordBill($this->billForm(['bill_date' => '2027-05-02']), 'open');
        $this->assertSame([[], []], [$this->reasons($reading->on($open, self::TODAY)['actions']['void']), $this->reasons($reading->on($open, self::TODAY)['actions']['record_payment'])]);
        $this->travelTo('2027-06-04 12:00:00');
        app(Lock::class)->close('2027-05-31');

        foreach ($reading->on($open, self::TODAY)['actions'] as $name => $action) {
            $this->assertContains(Reasons::DATE_IN_CLOSED_BOOKS, $this->reasons($action), $name);
        }
    }

    public function test_a_copy_and_what_it_was_copied_from_name_each_other(): void
    {
        $first = $this->recordBill($this->billForm(), 'first');
        $this->voidIt($first);
        $copy = $this->recordBill($this->billForm(['copied_from_vendor_bill_id' => $first->id]), 'copy');
        $reading = app(BillReading::class);

        $this->assertSame([[$copy->id], $first->id], [array_map(static fn (VendorBill $bill): int => $bill->id, $reading->on($first, self::TODAY)['copies']), $reading->on($copy, self::TODAY)['copied_from']?->id]);
        $this->assertSame(0, VendorCredit::query()->count());
    }
}
