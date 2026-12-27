<?php

namespace Tests\Feature\Bills;

use App\Contacts\Contacts;
use App\Ledger\FiscalYear;
use Carbon\CarbonImmutable;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\RecordsBills;
use Tests\Support\ReplaysLarkspurBills;
use Tests\Support\SendsBillForms;
use Tests\TestCase;

/**
 * "What you owe", a vendor's page, Home, the lists that count what was paid,
 * the bank's list and the year's close, once bills are kept (mockups/books-0.11,
 * BM303 to BM305, BM309 to BM313 and BM317), at the moments their sheets show, on the bills fixture
 * replayed. Each figure is the fixture's own (expected.json).
 */
class PagesWithBillsTest extends TestCase
{
    use RecordsBills;
    use ReplaysLarkspurBills;
    use RunsOnEngines;
    use SendsBillForms;

    /** @var array<string, mixed> expected.json */
    private array $said;

    private const BUCKETS = ['Not due' => 'not_due', '1 to 30 days' => 'late_1_to_30', '31 to 60' => 'late_31_to_60', '61 to 90' => 'late_61_to_90', 'Over 90' => 'late_over_90'];

    private function read(string $url): string
    {
        $html = (string) $this->get($url)->assertOk()->getContent();
        $this->assertStrictMarkup($html, $url);

        return $html;
    }

    public function test_the_pages_say_what_is_owed_and_paid_at_each_sheets_own_moment(): void
    {
        $this->said = self::billsFixture('expected');
        $seen = [];
        $moments = [
            'jrn-ashgrove-sep' => $this->beforeBills(...),
            'bill-6' => function (): void {
                $this->travelTo('2027-10-31 12:00:00');
                $this->assertHomeSays('2027-10-31', ['1 bill overdue, $120.00', '2 bills due in the next 7 days, $433.60']);
            },
            'bill-8' => $this->theExpenseThatMayPayABill(...),
            'pay-cedar-nov' => function (): void {
                $this->assertHomeSays('2027-11-10', ['1 bill overdue, $168.00']);
                $this->keylinesPage();
            },
            'credit-2' => $this->whatIsHeld(...),
            'type-keyline-line' => $this->theBanksLine(...),
        ];

        $this->replayLarkspurBills(function (string $key) use ($moments, &$seen): void {
            if (isset($moments[$key])) {
                $moments[$key]();
                $seen[] = $key;
            }
        });

        $this->assertSame(array_keys($moments), $seen, 'every moment was looked at');
        $this->whatYouOwe();
        $this->whatWasPaid();
        $this->theYearsClose();
    }

    /** With no start date: the tab leads to a page that says so, and nothing else of bills is drawn. */
    private function beforeBills(): void
    {
        $page = $this->read(route('expenses.owed'));
        $this->assertPageSays($page, 'No bills yet', 'Bills have no start date yet.', 'Until then the ledger alone says it: 2100 Accounts payable holds $150.00 on October 1, 2027.');
        $this->assertStringNotContainsString('Record bill payments', $page);
        $home = $this->read(route('home'));
        $this->assertStringNotContainsString('New bill', $home);
        $vendor = $this->read(route('expenses.vendors.show', $this->customerIds['ashgrove']));
        $this->assertPageSays($vendor, 'Payables owed $150.00', 'From the documents\' lines, a refund\'s lines as a minus, voids left out.');
        $this->assertStringNotContainsString('New bill', $vendor);
        $this->assertStringNotContainsString('Payments of bills', $this->read(route('expenses')));
        $this->assertStringContainsString('2100 Accounts payable', $this->read(route('expenses.create')), 'an expense may still pay payables');
        $this->assertStringNotContainsString('open on', $this->read(route('close.year', 2027)));
    }

    /** @param  list<string>  $lines  the To-do lines of bills, in order */
    private function assertHomeSays(string $date, array $lines): void
    {
        $want = $this->said['home'][$date];
        $home = $this->read(route('home'));
        $this->assertPageSays($home, ...$lines);
        $this->assertStringContainsString('href="'.route('expenses.bills.create').'"', $home);
        $this->assertSame(count(array_filter($want, static fn (array $of): bool => $of['bills'] > 0)), count($lines));
        $at = array_map(static fn (string $line): int => (int) mb_strpos($home, $line), $lines);
        $sorted = $at;
        sort($sorted);
        $this->assertSame($sorted, $at, 'overdue first');

        // Each leads to the bills it counts, which come to what it says.
        foreach (['late' => 'overdue', 'due_in_seven_days' => 'due_soon'] as $of => $status) {
            $url = route('expenses.bills', ['status' => $status]);
            $this->assertSame($want[$of]['bills'] > 0, str_contains($home, 'href="'.e($url).'"'), $status);

            if ($want[$of]['bills'] > 0) {
                $list = $this->read($url);
                $this->assertCount($want[$of]['bills'], $this->tableRows($list, 'Bills'));
                $this->assertPageSays($list, self::plainCents($want[$of]['owed']));
            }
        }

        $owed = $this->said['what_you_owe'][$date]['total']['total'];
        $this->assertPageSays($home, 'You owe $'.self::plainCents($owed));
    }

    /** BM310, expense-open-bills: on the form once the vendor is chosen, and on the question; it stops nothing. */
    private function theExpenseThatMayPayABill(): void
    {
        $cedar = (string) $this->customerIds['cedar'];
        $says = 'Cedar Lane Properties has 1 open bill of $850.00. If this pays it, record a bill payment instead, so the cost is counted once. If it is something else, go on.';
        $link = '<a href="'.route('expenses.bills.payments.create', ['vendor' => $cedar]).'">record a bill payment</a>';
        $form = $this->read(route('expenses.create', ['vendor' => $cedar]));
        $this->assertPageSays($form, $says);
        $this->assertStringContainsString($link, $form);
        $typed = ['amount' => '12.00', 'method' => 'other', 'account' => (string) $this->accountId('1010'), 'lines' => [1 => ['account' => (string) $this->accountId('6120'), 'amount' => '12.00', 'memo' => '']]];
        $question = $this->askThe(route('expenses.store'), $typed + $this->formFields($form));
        $this->assertPageSays($question, 'Record this expense?', $says);
        $this->assertStringContainsString($link, $question);
        $this->assertStringNotContainsString('open bill', $this->read(route('expenses.create', ['vendor' => $this->customerIds['pellbrook']])));
        $this->assertStringNotContainsString('2100 Accounts payable', $form, 'payables move only through bills now');
    }

    /** BM305, vendor. */
    private function keylinesPage(): void
    {
        $page = $this->read(route('expenses.vendors.show', $this->customerIds['keyline']));
        $this->assertPageSays($page, 'New bill', 'Record a payment', 'Record a vendor credit', 'New expense', 'You owe $50.00', '1 open bill, on Nov 10, 2027', 'Paid in 2027 $1,258.50', 'Bills and expenses, on Nov 10, 2027', 'Default account 5010 Parts used');
        $this->assertSame([
            ['Bill 7 K-30677', 'Nov 8, 2027', 'Dec 8, 2027', '88.15', '50.00', 'Part paid'],
            ['Bill 4 K-30502', 'Oct 18, 2027', 'Nov 17, 2027', '96.25', '0.00', 'Paid'],
            ['Bill 3 K-30418', 'Oct 6, 2027', 'Nov 5, 2027', '312.40', '0.00', 'Paid'],
        ], $this->tableRows($page, 'The bills of Keyline Parts Supply, newest first'));
        $this->assertSame([
            ['Oct 14, 2027', 'Vendor credit 1 KC-0551', 'No money moved', '46.80', '0.00'],
            ['Nov 3, 2027', 'Bill payment 4 Check 1210', '1010 Checking', '400.00', '0.00'],
        ], $this->tableRows($page, 'Payments of bills and vendor credits, oldest first'));
        $this->assertSame([['Total', '1,308.50']], $this->tableRows($page, 'on each account', 'tfoot'));
        $this->assertPageSays($page, 'A payment of bills is not counted again here.', 'So this is what was bought in these dates, paid or not', 'Expenses and refunds');
        $this->assertCount(7, $this->tableRows($page, 'The expenses and refunds of Keyline Parts Supply, oldest first'));

        foreach (['Bill date' => 3, 'Due' => 3, 'Total' => 3, 'Owed' => 4, 'Status' => 3, 'Left as credit' => 2] as $label => $times) {
            $this->assertSame($times, substr_count($page, "data-label=\"{$label}\""), $label);
        }

        // Other dates: what is still owed is listed all the same.
        $may = $this->read(route('expenses.vendors.show', [$this->customerIds['keyline'], 'from' => '2027-05-01', 'to' => '2027-05-31']));
        $this->assertCount(1, $this->tableRows($may, 'The bills of Keyline Parts Supply, newest first'));
        $this->assertPageSays($may, 'An open bill is listed whatever its date.', 'No bill payment and no vendor credit is dated in these dates, and nothing is left as credit.');
    }

    /** A credit held lowers what is owed, and each page says it as a minus. */
    private function whatIsHeld(): void
    {
        $page = $this->read(route('expenses.vendors.show', $this->customerIds['keyline']));
        $this->assertPageSays($page, 'You owe $20.00', 'After $30.00 of credit', 'Left as credit on Nov 15, 2027 30.00', 'Use this credit', 'Record it refunded');
        $owed = $this->read(route('expenses.owed'));
        $this->assertSame([['Keyline Parts Supply', '50.00', '', '', '', '', '(30.00)', '20.00']], array_map(static fn (array $row): array => array_map(static fn (string $cell): string => trim($cell, "\u{2014}\u{a0} "), $row), $this->tableRows($owed, 'What is owed by vendor and days past due on November 15, 2027')));
        $this->assertPageSays($owed, 'equals 2100 Accounts payable on November 15, 2027.');
    }

    /** BM311, record-as. */
    private function theBanksLine(): void
    {
        $page = $this->read(route('bank.account', $this->accountId('1010')));
        $this->assertPageSays($page, 'No suggestion', 'In the books', 'Keyline Parts Supply has 1 open bill of $50.00.', 'If this paid it, record it as a bill payment, so the cost is counted once.', 'Nothing agrees: no unmatched line of −50.00 within 7 days.', 'Bill payment', 'A vendor\'s bill you recorded before, paid now');
        $form = $this->formFields($this->read(route('bank.record', [end($this->typedBillLines), 'bill_payment'])));
        $this->assertSame([(string) $this->customerIds['keyline'], [7 => '50.00']], [$form['vendor'], $form['apply']]);
    }

    /** BM303, BM304 and the phone's sheet: on each date the fixture gives, by vendor, bill by bill, and beside the ledger. */
    private function whatYouOwe(): void
    {
        foreach ($this->said['what_you_owe'] as $date => $want) {
            $page = $this->read(route('expenses.owed', ['date' => $date]));
            $words = CarbonImmutable::parse($date)->format('F j, Y');
            $cells = static fn (array $of): array => array_map(static fn (int $cents): string => $cents === 0 ? '0.00' : self::bracketedCents($cents), [...array_map(static fn (string $key): int => $of[$key], array_values(self::BUCKETS)), -abs($of['credits']), $of['total']]);
            $zeros = static fn (array $row): array => array_map(static fn (string $cell): string => in_array($cell, ['', '—'], true) ? '0.00' : $cell, $row);
            $rows = [];

            foreach ($want['by_vendor'] as $vendor => $of) {
                $rows[] = [$vendor, ...$cells($of)];
            }

            $this->assertSame($rows, array_map($zeros, $this->tableRows($page, "What is owed by vendor and days past due on {$words}")), $date);
            $this->assertSame([['Totals', ...$cells($want['total'])]], array_map($zeros, $this->tableRows($page, "days past due on {$words}", 'tfoot')), $date);
            $bills = array_map(static fn (array $row): array => [explode(' ', $row[0])[1], $row[1], $row[3], $row[4]], $this->tableRows($page, "Each open bill and its age on {$words}"));
            $this->assertSame(array_map(static fn (array $bill): array => [explode(' ', $bill['bill'])[1], $bill['vendor'], (string) $bill['days_late'], self::plainCents($bill['owed'])], $want['open_bills']), $bills, $date);
            $this->assertPageSays($page, 'you owe $'.self::plainCents($want['total']['total']), 'The total, $'.self::plainCents($want['payables_on_the_trial_balance']).", equals 2100 Accounts payable on {$words}.");

            // Every figure has its name on a phone, and the CSV holds the same total.
            foreach (array_keys(self::BUCKETS) as $label) {
                $this->assertSame(count($rows) + 1, substr_count($page, "data-label=\"{$label}\""), $label);
            }

            $csv = (string) $this->get(route('expenses.owed', ['date' => $date, 'format' => 'csv']))->assertOk()->assertDownload("what-you-owe-{$date}.csv")->getContent();
            $this->assertStringContainsString(self::typedCents($want['total']['total']), $csv);
        }

        // A day when nothing was owed, in the documents or the ledger.
        $this->assertPageSays($this->read(route('expenses.owed', ['date' => '2027-09-30'])), 'You owe no vendor anything');
        $refused = (string) $this->get(route('expenses.owed', ['date' => 'soon']))->assertStatus(422)->getContent();
        $this->assertStrictMarkup($refused, 'a date that is none');
        $this->assertStringContainsString('href="#wo-date"', $refused);
    }

    /** BM306, expenses, and Year totals and the vendors list, which count payments of bills. */
    private function whatWasPaid(): void
    {
        foreach (['2027-10' => ['2027-10-01', '2027-10-31'], '2027-11' => ['2027-11-01', '2027-11-30']] as $month => [$from, $to]) {
            $want = $this->said['money_out'][$month];
            $page = $this->read(route('expenses', ['from' => $from, 'to' => $to]));
            $this->assertPageSays($page, self::plainCents($want['total']), 'A payment of bills has no account of its own; the accounts are on the bills it paid.');
            $paid = $this->read(route('expenses', ['from' => $from, 'to' => $to, 'kind' => 'bill_payment']));
            $this->assertPageSays($paid, self::plainCents($want['by_account']['payment of bills']));
            $this->assertPageSays($paid, 'Payments of bills', 'Vendor credits refunded');
        }

        $refunded = $this->tableRows($this->read(route('expenses', ['from' => '2027-11-01', 'to' => '2027-11-30', 'kind' => 'vendor_credit_refund'])), 'Money out from November 1, 2027');
        $this->assertCount(1, $refunded);
        $this->assertStringContainsString('30.00', implode(' ', $refunded[0]));

        $totals = $this->read(route('expenses.totals', ['year' => 2027]));
        $this->assertPageSays($totals, 'from your expenses, payments of bills, refunds and tax payments.', 'A bill counts in the year it is paid, not the year it is dated.', self::plainCents($this->said['paid_to_vendors']['2027']['totals']['total']));
        $vendors = $this->read(route('expenses.vendors'));
        $this->assertPageSays($vendors, 'expenses, payments of bills', 'What of it is due, and when, is under What you owe.', self::plainCents($this->said['paid_to_vendors']['2027']['rows']['Keyline Parts Supply']['total']));
    }

    /** The bills plan's section J: the year's page says how many bills are open at its end, and refuses nothing for them. */
    private function theYearsClose(): void
    {
        $this->assertSame('2027-12-31', app(FiscalYear::class)->end(2027));
        $page = $this->read(route('close.year', 2027));
        $owed = self::plainCents($this->said['what_you_owe']['2027-11-30']['total']['total']);
        $this->assertPageSays($page, "open on December 31, 2027, \${$owed} in all: What you owe. That stops nothing");
        $this->assertStringContainsString('href="'.route('expenses.owed', ['date' => '2027-12-31']).'"', $page);
        $this->assertPageSays($this->read(route('reports.by-contact')), 'What you owe has it bill by bill, with when each is due.');
    }

    /** A retired vendor's page offers nothing new to owe or to buy; what is owed can still be paid, and credited. */
    public function test_a_retired_vendors_page_offers_no_new_bill_and_no_new_expense_and_still_a_payment_and_a_credit(): void
    {
        $this->startBillBooks();
        $vendor = $this->vendor();
        $url = route('expenses.vendors.show', $vendor);
        $of = static fn (string $name, string $words, string $page): int => preg_match('/<a class="button (?:primary|secondary)" href="'.preg_quote(route($name, ['vendor' => $vendor->id]), '/').'">'.$words.'<\/a>/', $page);
        $new = ['expenses.bills.create' => 'New bill', 'expenses.create' => 'New expense'];
        $still = ['expenses.bills.payments.create' => 'Record a payment', 'expenses.bills.credits.create' => 'Record a vendor credit'];
        $before = $this->read($url);

        foreach ($new + $still as $name => $words) {
            $this->assertSame(1, $of($name, $words, $before), "{$words}, before it is retired");
        }

        app(Contacts::class)->retire($vendor);
        $after = $this->read($url);
        $this->assertPageSays($after, 'Retired');

        foreach ($new as $name => $words) {
            $this->assertStringNotContainsString($words, $after);
            $this->assertStringNotContainsString(route($name), $after, $words);
        }

        foreach ($still as $name => $words) {
            $this->assertSame(1, $of($name, $words, $after), "{$words}, once it is retired");
        }
    }
}
