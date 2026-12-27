<?php

namespace Tests\Feature\Expenses;

use Anvil\Core\Money;
use App\Contacts\Contacts;
use App\Expenses\Expenses;
use App\Models\Contact;
use App\Models\Expense;
use App\Models\LedgerEntry;
use Illuminate\Support\Facades\Route;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\ReadsBookPages;
use Tests\Support\ReplaysLarkspurExpenses;
use Tests\Support\SendsExpenseForms;
use Tests\TestCase;

/**
 * The expense pages that are read (the expenses plan's section K;
 * mockups/books-0.8): the list and a document's page, drawn at the moments the
 * approved sheets show, on the expenses fixture replayed through its services.
 * Each figure is the fixture's own (expected.json), and each sheet's key words
 * are on the page.
 */
class ExpensePagesTest extends TestCase
{
    use ReadsBookPages;
    use ReplaysLarkspurExpenses;
    use RunsOnEngines;
    use SendsExpenseForms;

    private function read(string $url): string
    {
        $html = (string) $this->get($url)->assertOk()->getContent();
        $this->assertStrictMarkup($html, $url);

        return $html;
    }

    private function page(int $id): string
    {
        return $this->read(route('expenses.show', $id));
    }

    private static function money(int $cents): string
    {
        return ($cents < 0 ? Money::MINUS : '').self::plainCents($cents);
    }

    /** The list's table against the fixture's list for a period, newest first. */
    private function assertListIs(string $html, array $expected, array $labels, string $total): void
    {
        $documents = array_column(self::expensesExpected()['expenses'], null, 'label');
        $rows = $this->tableRows($html, 'Expenses, refunds and tax payments');
        $this->assertSame($labels, array_map(static fn (array $row): string => (string) preg_replace('/^((?:Expense|Refund|Tax payment) \d+).*$/', '$1', $row[1]), $rows));

        foreach ($rows as $index => $row) {
            $document = $documents[$labels[$index]];
            $sign = $document['kind'] === 'vendor_refund' ? -1 : 1;
            $this->assertSame(self::money($sign * $document['amount']), $row[6], $labels[$index]);
            $this->assertSame($document['vendor'] ?? 'No vendor', $row[2], $labels[$index]);
            $this->assertSame($document['paid_from'] ?? $document['paid_into'] ?? '2010 Credit card', $row[3], $labels[$index]);
        }

        $foot = $this->tableRows($html, 'Expenses, refunds and tax payments', 'tfoot')[0];
        $this->assertSame([$total, self::money($expected['total'])], [$foot[0], $foot[6]]);
    }

    public function test_the_pages_show_what_each_sheet_shows_at_its_own_moment(): void
    {
        $seen = [];
        $moments = [
            'exp-corliss-may' => function (): void {
                // The current month, before any date is asked for.
                $html = $this->read(route('expenses'));
                $this->assertPageSays($html, 'May 1, 2027 to May 31, 2027, voids hidden', '3 documents');
            },
            'ref-keyline-parts' => function (): void {
                // BM146, expense: a split, refunded in part.
                $html = $this->page(4);
                $this->assertSame([
                    ['1500 Tools and equipment1500 Tools and equipment is an asset: this line is not an expense.', 'Key-leveling tool', '349.00'],
                    ['5010 Parts used', 'Key bushings and felts', '69.60'],
                ], $this->tableRows($html, 'The lines of Expense 4'));
                $this->assertSame([['Paid', '', '418.60']], $this->tableRows($html, 'The lines of Expense 4', 'tfoot'));
                $this->assertSame([['May 24, 2027', 'Refund 7, Parts returned unused', '69.60']], $this->tableRows($html, 'Refunds linked to Expense 4'));
                $this->assertPageSays($html, 'Refunded in part', 'Paid from 2010 Credit card', 'Vendor Keyline Parts Supply', 'Method Card', 'Amount $418.60', 'Memo Key-leveling tool and parts', 'Posted as J-0144', 'Recorded May 10, 2027 by Owner',
                    'Recorded documents are final: nothing changes them. A mistake is corrected by a void, or by "Void and copy".', 'Refunded −69.60', 'A refund linked to it can still be up to 349.00',
                    'Refunding, correcting', 'Money Keyline Parts Supply pays back on this expense: parts returned, a charge reversed.', 'Not while Refund 7 links to it: void the refund first.');
                $this->assertStringContainsString('Not while <a class="entry-no" href="'.route('expenses.show', 7).'">Refund 7</a> links to it', $html);
                $this->assertStringContainsString(route('expenses.refunds.create', ['expense' => 4]), $html);
                $this->assertStringNotContainsString(route('expenses.void', 4), $html, 'no button for a void that would be refused');

                // Its refund, on the same page.
                $this->assertPageSays($this->page(7), 'Vendor refund', 'Refund 7', 'Paid into 2010 Credit card', 'Refunds Expense 4', 'Refunded 69.60', 'A mistake is corrected by a void.');
            },
            'void-corliss-jun' => function (): void {
                $this->assertPageSays($this->page(13), 'Voided on June 4, 2027 by J-0157: Wrong account: van upkeep, not office supplies. Expense 13 keeps its number; it counts nothing.');
            },
            'exp-corliss-jun' => function (): void {
                // BM147, expense-voided, and BM148, expense-copied.
                $voided = $this->page(13);
                $this->assertPageSays($voided, 'Void', 'Reversed by J-0157', 'It was copied to Expense 14.', 'Posted as J-0156', 'Copied to Expense 14');
                $this->assertStringNotContainsString('id="act-', $voided);
                $copy = $this->page(14);
                $this->assertPageSays($copy, 'A copy. Made by "Void and copy" from Expense 13, which is void.', 'It kept that expense\'s date, June 3, 2027.', 'Posted as J-0158', 'Recorded June 4, 2027 by Owner', 'Copied from Expense 13');
                $this->assertStringContainsString(route('expenses.void', ['expense' => 14, 'copy' => 1]), $copy);
            },
            'tr-card-jun' => function (): void {
                $this->travelTo('2027-07-31 12:00:00');
                $lists = self::expensesExpected()['expenses_list'];

                // BM128, expenses: three months, voids hidden.
                $all = $this->read(route('expenses', ['from' => '2027-05-01', 'to' => '2027-07-31']));
                $labels = array_map(static fn (int $id): string => match ($id) {
                    7 => 'Refund 7', 21 => 'Tax payment 21', default => "Expense {$id}",
                }, array_values(array_diff(range(21, 1), [8, 13])));
                $this->assertListIs($all, $lists['2027-05-to-07'], $labels, 'Total of what is listed');
                $this->assertPageSays($all, '19 documents', 'May 1, 2027 to July 31, 2027, voids hidden', 'Total of what is listed', '7,858.74', 'From or into 1010 Checking 6,978.99', 'From or into 2010 Credit card 879.75', 'Amounts as recorded, on July 31, 2027.', 'Check 1201', 'Split, 3 lines', '1 receipt', 'No receipt', 'A refund is a minus: money a vendor paid back.');
                $this->assertStringNotContainsString('is-void', $all);

                // BM130, expenses-by-account: 5010 Parts used.
                $byAccount = $this->read(route('expenses', ['from' => '2027-05-01', 'to' => '2027-07-31', 'account' => $this->accountId('5010')]));
                $this->assertListIs($byAccount, ['total' => 52935], ['Expense 20', 'Expense 16', 'Refund 7', 'Expense 4'], 'Total of the documents listed');
                $this->assertPageSays($byAccount, 'The documents with any line on 5010 Parts used.', '4 documents', ', 5010 Parts used, voids hidden', 'Documents listed, whole amounts 529.35', 'Their lines on 5010 Parts used 180.35');

                // BM131, expenses-may-voids: the void one struck through, and why the total differs.
                $may = $this->read(route('expenses', ['from' => '2027-05-01', 'to' => '2027-05-31', 'void' => '1']));
                $this->assertListIs($may, $lists['2027-05'], ['Expense 10', 'Expense 9', 'Expense 8', 'Refund 7', 'Expense 6', 'Expense 5', 'Expense 4', 'Expense 3', 'Expense 2', 'Expense 1'], 'Total, the void one left out');
                $this->assertPageSays($may, '10 documents, 1 void', 'voids shown', 'Void Jul 2, 2027', '4,366.10', 'Why this total differs from May\'s income statement.', 'Expense 8\'s $48.00: it was voided on July 2, 2027 by J-0166', '6030 Van fuel and upkeep at 110.40 for these dates, and at (48.00) for July.', 'its row is struck through and counts nothing');
                $xpath = new \DOMXPath($this->loadHtml($may));
                $struck = $xpath->query('//tr[@class="is-void"]');
                $this->assertSame(1, $struck->length, 'one row is struck through');
                $this->assertStringContainsString('Expense 8', (string) $struck->item(0)?->textContent);

                // The other filters.
                $this->assertPageSays($this->read(route('expenses', ['from' => '2027-05-01', 'to' => '2027-07-31', 'kind' => 'vendor_refund'])), '1 document', '−69.60');
                $this->assertPageSays($this->read(route('expenses', ['from' => '2027-05-01', 'to' => '2027-07-31', 'vendor' => $this->customerIds['cedar'], 'money' => $this->accountId('1010')])), '3 documents', ', Cedar Lane Properties, 1010 Checking, ', '2,787.75');
                $this->assertPageSays($this->read(route('expenses', ['from' => '2027-05-01', 'to' => '2027-05-31', 'no_receipt' => '1'])), '6 documents', ', no receipt, ');
                $this->assertPageSays($this->read(route('expenses', ['from' => '2027-08-01', 'to' => '2027-08-31'])), '0 documents', 'Nothing is recorded that matches.');

                // Dates that can't be read are said on the form, with no figures.
                $wrong = $this->refusedList(['from' => '2027-06-31', 'to' => 'soon']);
                $this->assertPageSays($wrong, 'The list can\'t be shown for those dates.');
                $this->assertStringContainsString('value="2027-06-31"', $wrong);
                $this->assertStringNotContainsString('id="x-list"', $wrong);
                $this->assertStringContainsString('<a href="#x-from">', $wrong);
                $this->assertStringContainsString('<a href="#x-to">', $wrong);
                $this->assertStringNotContainsString('Download CSV', $wrong);
                $this->assertPageSays($this->refusedList(['from' => '2027-06-02', 'to' => '2027-06-01']), '"From" is after "To"');

                // BM152, entry-expense: the entry names its document, which links back.
                $entry = $this->read(route('journal.entry', LedgerEntry::query()->where('number', 'J-0144')->firstOrFail()));
                $this->assertStringContainsString('href="'.route('expenses.show', 4).'">Expense 4</a>', $entry);
                $this->assertPageSays($entry, 'It is corrected from the expense, by a void, not reversed here.', 'Open Expense 4');

                $this->everyPageAndLink();
            },
        ];

        $this->replayLarkspurExpenses(function (string $key) use ($moments, &$seen): void {
            if (isset($moments[$key])) {
                $moments[$key]();
                $seen[] = $key;
            }
        });

        $this->assertSame(array_keys($moments), $seen, 'every moment was looked at');
    }

    /** The list asked for with dates it can't read: the page, and that it was not what was asked for (422). @param array<string, string> $query */
    private function refusedList(array $query): string
    {
        $html = (string) $this->get(route('expenses', $query))->assertStatus(422)->getContent();
        $this->assertStrictMarkup($html, 'the list, dates that cannot be read');

        return $html;
    }

    /** Every document's page draws, with its own figure, and every link of an expense page that stays in the app answers. */
    private function everyPageAndLink(): void
    {
        $links = [];
        $urls = [route('expenses'), route('expenses.create'), route('expenses.create', ['copy' => 13]), route('expenses.void', 6), route('expenses.void', ['expense' => 6, 'copy' => 1]),
            route('expenses.refunds.create', ['expense' => 20]), route('expenses.transfers'), route('expenses.transfers.create', ['card' => $this->accountId('2010')]), route('expenses.transfers.show', 4), route('expenses.transfers.void', 4), route('accounts.card', $this->accountId('2010')),
            route('sales.tax.payments.create'), route('expenses.receipt.remove', [4, 1]), route('expenses', ['from' => '2027-05-01', 'to' => '2027-07-31', 'void' => '1']), route('expenses.totals'), route('expenses.totals', ['year' => 2026]), route('expenses.vendors'), route('contacts.create', ['vendor' => 1]), route('home'),
            ...Contact::query()->where('is_vendor', true)->get()->flatMap(static fn (Contact $vendor): array => [route('expenses.vendors.show', $vendor), route('contacts.show', $vendor)])->all()];

        foreach (self::expensesExpected()['expenses'] as $document) {
            $html = $this->page($document['id']);
            $this->assertPageSays($html, $document['label'], 'Amount $'.self::plainCents($document['amount']), "Posted as {$document['entry']}");
            $this->assertCount(count($document['lines']), $this->tableRows($html, "The lines of {$document['label']}"));
            $urls[] = route('expenses.show', $document['id']);
        }

        foreach ($urls as $url) {
            preg_match_all('~<a [^>]*href="http://[^"/]+(/[^"#]*)~', $this->read($url), $found);

            foreach ($found[1] as $link) {
                $links[html_entity_decode($link)] = true;
            }
        }

        $this->assertGreaterThan(40, count($links));

        foreach (array_keys($links) as $link) {
            $this->assertContains($this->get($link)->getStatusCode(), [200, 302], "a page links to {$link}");
        }
    }

    public function test_with_no_expense_the_page_says_what_belongs_there(): void
    {
        $this->setUpLarkspurExpenses();
        $html = $this->read(route('expenses'));
        $this->assertPageSays($html, 'No expenses yet', 'One payment can be split across several accounts to the cent. Paying the card from the bank is a transfer, not an expense.', 'A bill still unpaid from then is on 2100 Accounts payable for its vendor: when you pay it, put a line of the expense on 2100 and name the vendor.');
        $this->assertStringContainsString('href="'.route('expenses.create').'"', $html);

        // Expenses is third in the rail, after Sales, and only the tabs whose pages exist are drawn.
        $xpath = new \DOMXPath($this->loadHtml($html));
        $rail = array_map(static fn (\DOMNode $link): string => trim($link->textContent), iterator_to_array($xpath->query('//nav[@aria-label="Main"]//a | //nav[contains(@class, "nav")][1]//a')));
        $this->assertSame(['Sales', 'Expenses', 'Bank'], array_slice(array_values(array_unique($rail)), (int) array_search('Sales', array_values(array_unique($rail)), true), 3));
        $tabs = array_map(static fn (\DOMNode $tab): string => trim($tab->textContent), iterator_to_array($xpath->query('//nav[@aria-label="Expenses"]//a')));
        $built = array_keys(array_filter(['Expenses' => 'expenses', 'Bills' => 'expenses.bills', 'What you owe' => 'expenses.owed', 'Vendors' => 'expenses.vendors', 'Transfers' => 'expenses.transfers', 'Year totals' => 'expenses.totals'], static fn (string $route): bool => Route::has($route)));
        $this->assertSame($built, $tabs);
    }

    public function test_a_long_list_is_drawn_in_pages_whose_totals_are_of_all_of_it(): void
    {
        $this->setUpLarkspurExpenses();
        $this->travelTo('2027-05-10 12:00:00');

        for ($i = 1; $i <= 52; $i++) {
            app(Expenses::class)->record(['expense_date' => '2027-05-10', 'account_id' => $this->accountId('1010'), 'amount_minor' => 100, 'lines' => [['account_id' => $this->accountId('6040'), 'amount_minor' => 100]]], md5("fee {$i}"));
        }

        $first = $this->read(route('expenses', ['account' => $this->accountId('6040')]));
        $this->assertCount(50, $this->tableRows($first, 'Expenses, refunds and tax payments'));
        $this->assertPageSays($first, '52 documents', 'Documents 1 to 50 of 52. The totals are of every page.', '52.00', 'Older');
        preg_match('~href="([^"]*page=2[^"]*)#x-list"~', $first, $older);
        $second = $this->read(html_entity_decode($older[1]));
        $this->assertCount(2, $this->tableRows($second, 'Expenses, refunds and tax payments'));
        $this->assertPageSays($second, 'Documents 51 to 52 of 52.', ', 6040 Bank fees, ', 'Newer');
        $this->assertSame(52, Expense::query()->count());
    }

    public function test_what_was_typed_is_drawn_as_text(): void
    {
        $this->setUpLarkspurExpenses();
        $this->travelTo('2027-05-10 12:00:00');
        $nasty = '<script>alert("x")</script>';
        $vendor = app(Contacts::class)->create(['name' => $nasty, 'is_vendor' => true]);
        $form = ['key' => md5('nasty'), 'date' => '2027-05-10', 'account' => (string) $this->accountId('1010'), 'vendor' => (string) $vendor->id, 'vendor_shown' => (string) $vendor->id, 'method' => 'check', 'reference' => $nasty, 'amount' => '5.00', 'memo' => $nasty, 'lines' => [1 => ['account' => (string) $this->accountId('6040'), 'amount' => '5.00', 'memo' => $nasty]]];
        $pages = [(string) $this->post(route('expenses.store'), $form)->getContent(), (string) $this->askToRecord($form)->getContent()];
        $this->recordThroughThePages($form)->assertRedirect(route('expenses.show', 1));
        array_push($pages, $this->read(route('expenses')), $this->page(1), $this->read(route('expenses.void', 1)));

        foreach ($pages as $index => $html) {
            $this->assertStringNotContainsString('<script>alert', $html, "page {$index}");
            $this->assertStringContainsString('&lt;script&gt;alert', $html, "page {$index}");
        }
    }
}
