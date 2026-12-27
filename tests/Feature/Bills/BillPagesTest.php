<?php

namespace Tests\Feature\Bills;

use App\Bills\Bills;
use App\Http\Controllers\Bills\BillsController;
use App\Models\Contact;
use App\Models\LedgerEntry;
use App\Models\VendorBill;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\ReadsBookPages;
use Tests\Support\ReplaysLarkspurBills;
use Tests\Support\SendsExpenseForms;
use Tests\TestCase;

/**
 * The bill pages that are read (the bills plan's section G; mockups/books-0.11):
 * the list, a bill's page in each state, its settings and the carried-in bills,
 * drawn at the moments the approved sheets show, on the bills fixture replayed
 * through its services. Each figure is the fixture's own (expected.json).
 */
class BillPagesTest extends TestCase
{
    use ReadsBookPages;
    use ReplaysLarkspurBills;
    use RunsOnEngines;
    use SendsExpenseForms;

    private const LIST = 'Bills, newest first';

    private function read(string $url): string
    {
        $html = (string) $this->get($url)->assertOk()->getContent();
        $this->assertStrictMarkup($html, $url);

        return $html;
    }

    private function page(int $id): string
    {
        return $this->read(route('expenses.bills.show', $id));
    }

    /**
     * The list's table: these bills in this order, each with the fixture's vendor, number and total, what the fixture
     * says was owed on it on the day, and its status.
     *
     * @param  array<string, string>  $statuses  bill => status
     */
    private function assertListIs(string $html, array $statuses, string $date): void
    {
        $bills = array_column(self::billsFixture('expected')['vendor_bills'], null, 'label');
        $rows = $this->tableRows($html, self::LIST);
        $this->assertCount(count($statuses), $rows);
        $owedInAll = 0;

        foreach (array_keys($statuses) as $index => $label) {
            $bill = $bills[$label];
            $owed = 0;

            foreach ($bill['owed_from'] as $from => $amount) {
                $owed = $from <= $date ? $amount : $owed;
            }

            $owed = $bill['void'] !== null && $statuses[$label] === 'Void' ? 0 : $owed;
            $owedInAll += $owed;
            $this->assertSame([
                $label.' '.$bill['number'].($bill['kind'] === 'carried_in' ? ' Carried in' : ''), $bill['vendor'],
                self::shortDate($bill['bill_date']), self::shortDate($bill['due_date']),
                self::plainCents($bill['total']), self::plainCents($owed), $statuses[$label],
            ], $rows[$index]);
        }

        $foot = $this->tableRows($html, self::LIST, 'tfoot')[0];
        $this->assertSame([self::shortDate($date), self::plainCents($owedInAll)], [substr($foot[0], strlen('Owed on ')), $foot[5]]);
    }

    private static function shortDate(string $date): string
    {
        return date('M j, Y', (int) strtotime($date));
    }

    public function test_the_pages_show_what_each_sheet_shows_at_its_own_moment(): void
    {
        $seen = [];
        $moments = [
            'jrn-ashgrove-sep' => $this->beforeTheFirstBill(...),
            'start-payables' => function (): void {
                // BM307, carried-in-first.
                $first = $this->read(route('bills-settings.carry-in'));
                $this->assertPageSays($first, 'What a carried-in bill is. A bill or a credit from before October 2, 2027', 'It posts nothing: 2100 Accounts payable already holds it.',
                    'Carried-in bills don\'t yet match payables. On October 1, 2027, the day before the start', 'On or before October 1, 2027.', 'Not needed for a credit.', 'For a credit, what you can still use.', 'Add the bill', 'Add a credit instead');
                $this->assertSame([['Ashgrove Accounting', '0.00', '150.00', '150.00', 'Differs']], $this->tableRows($first, 'Carried-in bills against payables by vendor'));
                $this->assertStringNotContainsString('id="ci-list"', $first);

                // Once there is a start date the empty list offers the form.
                $empty = $this->read(route('expenses.bills'));
                $this->assertPageSays($empty, 'No bills yet', 'New bill');
                $this->assertStringNotContainsString('Bills have no start date yet', $empty);
                $this->assertStringContainsString('href="'.route('expenses.bills.create').'"', $empty);
            },
            'bill-1' => function (): void {
                // BM308, carried-in-bills, and BM284, bill-carried-in.
                $page = $this->read(route('bills-settings.carry-in'));
                $this->assertPageSays($page, 'Every vendor matches. On October 1, 2027, carried-in bills equal payables for each vendor.', '1 entered', 'Carried-in credits: none.', 'On October 1, 2027');
                $this->assertSame([['Bill 1 2027-114', 'Ashgrove Accounting', 'Oct 1, 2027', 'Oct 1, 2027', '150.00']], array_slice($this->tableRows($page, 'Carried-in bills'), 0, 1));
                $this->assertSame([['Ashgrove Accounting', '150.00', '150.00', '0.00', 'Matches']], $this->tableRows($page, 'Carried-in bills against payables by vendor'));
                $this->assertStringNotContainsString('What a carried-in bill is.', $page);

                $bill = $this->page(1);
                $this->assertPageSays($bill, 'Overdue', 'Carried in', 'Vendor Ashgrove Accounting', 'The vendor\'s number 2027-114', 'Carried in October 2, 2027 by Owner', 'Amount carried in 150.00', 'Owed on October 2, 2027 150.00', 'Nothing paid or credited yet.',
                    'A carried-in bill is from before the start date: it posted nothing here, because payables already held it, has no lines in Anvil Books, and is never changed.');

                $this->assertPageSays($bill, 'Paying, crediting, correcting', 'Record a payment', 'Record a vendor credit');

                foreach (['Posted as', 'The lines of Bill 1', 'id="receipts"', route('expenses.bills.void', 1)] as $none) {
                    $this->assertStringNotContainsString($none, $bill);
                }

                $this->get(route('expenses.bills.void', 1))->assertNotFound();
                $this->assertPageSays($this->read(route('bills-settings.edit')), 'Fixed: a bill, a credit or a payment is entered, so the start date can\'t change.', 'October 2, 2027', 'Carried-in bills');
            },
            'bill-4' => function (): void {
                // BM280, bill-open.
                $open = $this->page(4);
                $this->assertPageSays($open, 'Bill 4', 'Open', 'Vendor Keyline Parts Supply', 'The vendor\'s number K-30502', 'Bill date October 18, 2027', 'Due date November 17, 2027', 'Posted as J-0204', 'Recorded October 18, 2027 by Owner', 'Owed on October 18, 2027 96.25', 'Nothing paid or credited yet.',
                    'Recorded documents are final: nothing changes them. A mistake is corrected by a void, or by "Void and copy".', 'Paying, crediting, correcting', 'the bill keeps its number.', 'No receipt yet.');
                $this->assertStringContainsString('href="'.route('expenses.bills.void', 4).'"', $open);
                $this->assertStringContainsString('href="'.e(route('expenses.bills.void', ['bill' => 4, 'copy' => 1])).'"', $open);
                $this->assertStringNotContainsString('In closed books', $open);
            },
            'bill-6' => function (): void {
                $this->travelTo('2027-10-31 12:00:00');
                $this->theListInOctober();

                // BM281 and BM315, bill-part-paid.
                $part = $this->page(5);
                $this->assertPageSays($part, 'Part paid', 'Owed on October 31, 2027 168.00', 'Void is not available:', 'Bill payment 3 ($100.00) is applied to Bill 5.');
                $this->assertSame([['Oct 25, 2027', 'Bill payment 3, bank transfer', '100.00']], $this->tableRows($part, 'What has paid or credited Bill 5'));
                $this->assertStringNotContainsString(route('expenses.bills.void', 5), $part, 'no button for a void that would be refused');
            },
            'pay-keyline-nov' => function (): void {
                // BM282, bill-paid: a split, a credit and a payment.
                $paid = $this->page(3);
                $this->assertPageSays($paid, 'Paid', 'Owed on November 3, 2027 0.00', 'Posted as J-0199', '1500 Tools and equipment is an asset: this line is not an expense.');
                $this->assertSame([
                    ['5010 Parts used', 'Strings and tuning pins', '187.40'],
                    ['1500 Tools and equipment1500 Tools and equipment is an asset: this line is not an expense.', 'String-winding tool', '125.00'],
                ], $this->tableRows($paid, 'The lines of Bill 3'));
                $this->assertSame([['Total', '', '312.40']], $this->tableRows($paid, 'The lines of Bill 3', 'tfoot'));
                $this->assertSame([['Oct 14, 2027', 'Vendor credit 1, Strings sent back', '46.80'], ['Nov 3, 2027', 'Bill payment 4, check 1210', '265.60']], $this->tableRows($paid, 'What has paid or credited Bill 3'));
            },
            'void-bill-6' => function (): void {
                // BM283, bill-void.
                $void = $this->page(6);
                $this->assertPageSays($void, 'Void', 'Reversed by J-0210', 'In closed books', 'Voided on November 5, 2027 by Owner, with J-0210: Already charged to the card. Bill 6 keeps its number; it counts nothing. Its date is in closed books, so the void is dated in open books: October keeps its figures, and the void lowers costs in November.',
                    'Memo Website hosting, October', 'Owed on November 5, 2027 0.00');

                foreach (['id="act-', 'id="paid-', 'It was copied to'] as $none) {
                    $this->assertStringNotContainsString($none, $void);
                }

                $this->get(route('expenses.bills.void', 6))->assertRedirect(route('expenses.bills.show', 6));
            },
            'pay-cedar-nov' => function (): void {
                // BM273, bills-void.
                $void = $this->read(route('expenses.bills', ['void' => '1']));
                $this->assertListIs($void, ['Bill 8' => 'Paid', 'Bill 7' => 'Part paid', 'Bill 6' => 'Void', 'Bill 5' => 'Overdue', 'Bill 4' => 'Paid', 'Bill 3' => 'Paid', 'Bill 2' => 'Paid', 'Bill 1' => 'Paid'], '2027-11-10');
                $this->assertPageSays($void, 'Void bills shown', '8 bills', 'A void bill keeps its number; its figures are struck through and count nothing.', '218.00');
                $this->assertSame(1, substr_count($void, 'class="is-void"'));
                // Hidden unless asked for, by the tick or by its status.
                $this->assertStringNotContainsString('Bill 6', $this->read(route('expenses.bills')));
                $only = $this->read(route('expenses.bills', ['status' => 'void']));
                $this->assertListIs($only, ['Bill 6' => 'Void'], '2027-11-10');
                $this->assertPageSays($only, 'Void bills shown', '1 bill');
            },
        ];

        $this->replayLarkspurBills(function (string $key) use ($moments, &$seen): void {
            if (isset($moments[$key])) {
                $moments[$key]();
                $seen[] = $key;
            }
        });

        $this->assertSame(array_keys($moments), $seen, 'every moment was looked at');
        $this->assertListIs($this->read(route('expenses.bills')), ['Bill 9' => 'Open', 'Bill 8' => 'Paid', 'Bill 7' => 'Paid', 'Bill 5' => 'Paid', 'Bill 4' => 'Paid', 'Bill 3' => 'Paid', 'Bill 2' => 'Paid', 'Bill 1' => 'Paid'], '2027-11-22');
        $this->everyPageAndLink();
    }

    private function beforeTheFirstBill(): void
    {
        $this->travelTo('2027-10-02 12:00:00');

        // BM274, bills-empty.
        $empty = $this->read(route('expenses.bills'));
        $this->assertPageSays($empty, 'Bills are what vendors ask you to pay later. Each is recorded when it comes, and paid when you pay it.', 'Bills have no start date yet. Nothing can be recorded or carried in until it is set: set it in Settings, Bills.', 'No bills yet', 'Something you pay for on the spot is an expense, not a bill.', 'Set the start date');
        $this->assertMatchesRegularExpression('~<a href="'.preg_quote(route('expenses.bills'), '~').'"\s+aria-current="page"\s*>Bills</a>~', $empty);

        // BM306, settings-bills.
        $settings = $this->read(route('bills-settings.edit'));
        $this->assertPageSays($settings, 'Set the start date to begin.', 'Start date for bills', 'can\'t post to 2100 Accounts payable.', 'Open bills from before', 'Set the start date first.');
        $this->assertStringNotContainsString(route('bills-settings.carry-in'), $settings);

        // Its carried-in bills say what comes first, and the form says so too.
        $carryIn = $this->read(route('bills-settings.carry-in'));
        $this->assertPageSays($carryIn, 'Bills have no start date yet.', 'so set it first');
        $this->assertStringNotContainsString('ci-amount', $carryIn);
        $this->assertPageSays($this->read(route('expenses.bills.create')), 'Bills have no start date yet.');
    }

    private function theListInOctober(): void
    {
        // BM272 and BM314, bills.
        $list = $this->read(route('expenses.bills'));
        $statuses = ['Bill 6' => 'Overdue', 'Bill 5' => 'Part paid', 'Bill 4' => 'Open', 'Bill 3' => 'Part paid', 'Bill 2' => 'Paid', 'Bill 1' => 'Paid'];
        $this->assertListIs($list, $statuses, '2027-10-31');
        $this->assertPageSays($list, 'Bills from the newest. What is owed on a bill is its total less what has been paid or credited. Amounts on October 31, 2027.', 'Void bills hidden', '6 bills', '649.85', 'One status each, the first that applies: void, paid, overdue, part paid, open. A bill is overdue from the day after its due date.');
        $this->assertStringNotContainsString('A void bill keeps its number', $list);
        $this->assertSame(64985, self::billsFixture('expected')['what_you_owe']['2027-10-31']['total']['total'], 'the list and what you owe agree');

        // The filters: a status, a vendor, dates.
        $this->assertListIs($this->read(route('expenses.bills', ['status' => 'part_paid'])), ['Bill 5' => 'Part paid', 'Bill 3' => 'Part paid'], '2027-10-31');
        $this->assertListIs($this->read(route('expenses.bills', ['vendor' => Contact::query()->where('name', 'Keyline Parts Supply')->value('id')])), ['Bill 4' => 'Open', 'Bill 3' => 'Part paid'], '2027-10-31');
        $dates = $this->read(route('expenses.bills', ['from' => '2027-10-04', 'to' => '2027-10-18']));
        $this->assertListIs($dates, ['Bill 4' => 'Open', 'Bill 3' => 'Part paid', 'Bill 2' => 'Paid'], '2027-10-31');
        $this->assertStringContainsString('value="2027-10-04"', $dates);
        $this->assertListIs($this->read(route('expenses.bills', ['from' => '2027-10-20'])), ['Bill 6' => 'Overdue', 'Bill 5' => 'Part paid'], '2027-10-31');
        $none = $this->read(route('expenses.bills', ['status' => 'void']));
        $this->assertPageSays($none, '0 bills', 'No bill matches. Choose another status, vendor or dates.');
        $this->assertStringNotContainsString('Download CSV', $none);

        // Every label a phone needs beside its figure, and the total in it.
        foreach (['Vendor', 'Bill date', 'Due', 'Total', 'Status'] as $label) {
            $this->assertSame(6, substr_count($list, "data-label=\"{$label}\""), $label);
        }

        $this->assertSame(7, substr_count($list, 'data-label="Owed"'), 'each row, and the total');

        // Dates that can't be read are said at their fields, with no figures.
        $wrong = (string) $this->get(route('expenses.bills', ['from' => '2027-10-32', 'to' => 'soon']))->assertStatus(422)->getContent();
        $this->assertStrictMarkup($wrong, 'dates that cannot be read');
        $this->assertPageSays($wrong, 'The list can\'t be shown for those dates.');

        foreach (['<a href="#b-from">', '<a href="#b-to">', 'value="2027-10-32"'] as $said) {
            $this->assertStringContainsString($said, $wrong);
        }

        $this->assertStringNotContainsString('id="b-list"', $wrong);
        $this->assertPageSays((string) $this->get(route('expenses.bills', ['from' => '2027-10-20', 'to' => '2027-10-04', 'format' => 'csv']))->assertStatus(422)->getContent(), '"Dated from" is after "To"');

        $this->theCsv();
    }

    private function theCsv(): void
    {
        $csv = $this->get(route('expenses.bills', ['format' => 'csv', 'vendor' => Contact::query()->where('name', 'Keyline Parts Supply')->value('id')]))->assertOk()
            ->assertHeader('Content-Type', 'text/csv; charset=UTF-8')->assertHeader('Content-Disposition', 'attachment; filename="bills-on-2027-10-31.csv"');
        $rows = array_map(static fn (string $line): array => str_getcsv($line, ',', '"', ''), explode("\n", trim(str_replace("\r", '', (string) preg_replace('/^\xEF\xBB\xBF/', '', (string) $csv->getContent())))));
        $this->assertSame([
            ['Bill 3', 'Keyline Parts Supply', 'K-30418', '2027-10-06', '2027-11-05', '5010', 'Parts used', '187.40', 'Strings and tuning pins', '312.40', '265.60', 'Part paid', ''],
            ['Bill 3', 'Keyline Parts Supply', 'K-30418', '2027-10-06', '2027-11-05', '1500', 'Tools and equipment', '125.00', 'String-winding tool', '', '', 'Part paid', ''],
        ], array_values(array_filter($rows, static fn (array $row): bool => $row[0] === 'Bill 3')));
        $this->assertCount(4, $rows, 'its names, and a row for each line of the vendor\'s two bills');
        // The page's own link asks for what the page shows.
        $this->assertStringContainsString(e(route('expenses.bills', ['status' => 'open', 'void' => '1', 'format' => 'csv'])), $this->read(route('expenses.bills', ['status' => 'open', 'void' => '1'])));
    }

    /** Every bill's page, with the fixture's figures, and every link on the bill pages: none is broken. */
    private function everyPageAndLink(): void
    {
        $links = [];
        $urls = [route('expenses.bills'), route('expenses.bills.create'), route('expenses.bills.create', ['copy' => 6]), route('expenses.bills.void', 9), route('expenses.bills.void', ['bill' => 9, 'copy' => 1]), route('bills-settings.edit'), route('bills-settings.carry-in')];

        foreach (self::billsFixture('expected')['vendor_bills'] as $bill) {
            $html = $this->page($bill['id']);
            $this->assertPageSays($html, $bill['label'], $bill['vendor'], ...($bill['entry'] === null ? [] : ["Posted as {$bill['entry']}"]));

            if ($bill['lines'] !== []) {
                $this->assertSame(array_map(static fn (array $line): string => self::plainCents($line['amount']), $bill['lines']), array_column($this->tableRows($html, "The lines of {$bill['label']}"), 2));
            }

            $urls[] = route('expenses.bills.show', $bill['id']);
        }

        // A bill's entry names the bill and leads back to it.
        $entry = $this->read(route('journal.entry', LedgerEntry::query()->where('number', 'J-0204')->firstOrFail()));
        $this->assertStringContainsString('href="'.route('expenses.bills.show', 4).'">Bill 4</a>', $entry);
        $this->assertPageSays($entry, 'It is corrected from the bill, by a void, not reversed here.', 'Open Bill 4');

        foreach ($urls as $url) {
            preg_match_all('~<a [^>]*href="http://[^"/]+(/[^"#]*)~', $this->read($url), $found);

            foreach ($found[1] as $link) {
                $links[html_entity_decode($link)] = true;
            }
        }

        $this->assertGreaterThan(30, count($links));

        foreach (array_keys($links) as $link) {
            $this->assertContains($this->get($link)->getStatusCode(), [200, 302], "a page links to {$link}");
        }
    }

    public function test_the_list_is_fifty_a_page_and_its_other_pages_keep_what_was_asked_for(): void
    {
        $this->replayLarkspurBills();
        $bill = VendorBill::query()->findOrFail(9);
        $fields = ['contact_id' => $bill->contact_id, 'total_minor' => 100, 'bill_date' => '2027-11-22', 'lines' => [['account_id' => $this->accountId('6040'), 'amount_minor' => 100, 'memo' => null]]];

        foreach (range(1, 45) as $number) {
            app(Bills::class)->record($fields + ['number' => "M-{$number}"], md5("many {$number}"));
        }

        $first = $this->read(route('expenses.bills', ['void' => '1']));
        $this->assertCount(50, $this->tableRows($first, self::LIST));
        $this->assertPageSays($first, '54 bills', 'Bills 1 to 50 of 54. What is owed is of every page.', 'Older', '687.00');
        $this->assertStringNotContainsString('>Newer</a>', $first);
        $this->assertStringContainsString(e(route('expenses.bills', ['void' => '1', 'page' => 2])).'#b-list', $first);
        $second = $this->read(route('expenses.bills', ['void' => '1', 'page' => 2]));
        $this->assertCount(4, $this->tableRows($second, self::LIST));
        $this->assertPageSays($second, 'Bills 51 to 54 of 54.', 'Newer', '687.00');
        // A page past the last is the last.
        $this->assertCount(4, $this->tableRows($this->read(route('expenses.bills', ['void' => '1', 'page' => 99])), self::LIST));
        $this->assertSame(['open', 'part_paid', 'overdue', 'paid', 'void'], BillsController::STATUSES);
    }
}
