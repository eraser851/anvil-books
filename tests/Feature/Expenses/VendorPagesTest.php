<?php

namespace Tests\Feature\Expenses;

use Anvil\Core\Money;
use App\Contacts\Contacts;
use App\Csv\CsvWriter;
use App\Expenses\ExpenseList;
use App\Expenses\PaidToVendors;
use App\Expenses\Vendors;
use App\History\Action;
use App\History\History;
use App\Ledger\ChartOfAccounts;
use App\Models\Contact;
use App\Models\LedgerAccount;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\ReadsBookPages;
use Tests\Support\RecordsExpenses;
use Tests\Support\ReplaysLarkspurExpenses;
use Tests\Support\SendsExpenseForms;
use Tests\TestCase;

/**
 * Vendors, a vendor's page, the contact form's default account, Year totals,
 * Home's money out and card tile, and the three CSV files (the expenses plan's
 * sections B and J and X18; mockups/books-0.8, BM127 and BM178 to BM182).
 */
class VendorPagesTest extends TestCase
{
    use ReadsBookPages;
    use RecordsExpenses, ReplaysLarkspurExpenses {
        ReplaysLarkspurExpenses::accountId insteadof RecordsExpenses;
    }
    use RunsOnEngines;
    use SendsExpenseForms;

    /** "1,284.57", with the minus the pages of expenses write. */
    private static function shown(int $cents): string
    {
        return ($cents < 0 ? "\u{2212}" : '').self::plainCents($cents);
    }

    private function read(string $url): string
    {
        $html = (string) $this->get($url)->assertOk()->getContent();
        $this->assertStrictMarkup($html, $url);

        return $html;
    }

    /** A CSV's rows, its byte-order mark taken off. @return list<list<string>> */
    private function csv(string $url, string $name): array
    {
        $response = $this->get($url)->assertOk()->assertHeader('Content-Type', 'text/csv; charset=UTF-8')->assertHeader('Content-Disposition', "attachment; filename=\"{$name}\"");
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $contents = (string) $response->getContent();
        $this->assertStringStartsWith(CsvWriter::BOM, $contents);

        return array_map(static fn (string $line): array => array_map('strval', str_getcsv($line, ',', '"', '')), explode("\r\n", rtrim(substr($contents, 3), "\r\n")));
    }

    public function test_the_sheets_and_the_csvs_read_as_the_fixture_expects_on_july_31(): void
    {
        $this->replayLarkspurExpenses();
        $this->travelTo('2027-07-31 12:00:00');
        $expected = json_decode((string) file_get_contents(base_path('tests/Support/LarkspurExpenses/expected.json')), true, flags: JSON_THROW_ON_ERROR);
        $id = static fn (string $name): int => (int) Contact::query()->where('name', $name)->value('id');

        // BM178, vendors, and its CSV.
        $html = $this->read(route('expenses.vendors'));
        $rows = $csv = [];

        foreach ($expected['vendor_pages'] as $name => $page) {
            $rows[] = [$name, $page['default_account'] ?? 'None', self::shown($page['paid_this_year']), self::shown($page['paid_last_year']), self::shown($page['payables_owed'])];
            $csv[] = [$name, (string) $page['default_account'], self::typedCents($page['paid_this_year']), self::typedCents($page['paid_last_year']), self::typedCents($page['payables_owed'])];
            $this->assertStringContainsString('<a href="'.route('expenses.vendors.show', $id($name)).'">'.e($name).'</a>', $html);
        }

        $this->assertSame($rows, $this->tableRows($html, 'Vendors, what was paid to each in 2027 and 2026, and payables owed'));
        $this->assertPageSays($html, '9 vendors', 'on July 31, 2027.', 'Payables owed is from the ledger.', PaidToVendors::NOT_COUNTED, 'Add a vendor', 'Download CSV');
        $this->assertSame([['Vendor', 'Default account', 'Paid in 2027', 'Paid in 2026', 'Payables owed'], ...$csv], $this->csv(route('expenses.vendors', ['format' => 'csv']), 'vendors-2027-07-31.csv'));

        // BM179, vendor, for every vendor of the fixture.
        foreach ($expected['vendor_pages'] as $name => $page) {
            $html = $this->read(route('expenses.vendors.show', ['contact' => $id($name), 'from' => '2027-05-01', 'to' => '2027-07-31']));
            $this->assertPageSays($html, "Paid in 2027 \${$this->plainCents($page['paid_this_year'])}", "Paid in 2026 \${$this->plainCents($page['paid_last_year'])}", "Payables owed \${$this->plainCents($page['payables_owed'])}", 'Default account '.($page['default_account'] ?? 'None'));

            if ($page['documents'] === []) {
                $this->assertPageSays($html, "No document names {$name} in these dates.", 'Nothing in these dates counts');

                continue;
            }

            $accounts = array_map(static fn (array $row): array => [preg_replace('/( ?Tax collected, paid over\.|(?<=\D)\d{4} [^:]* is [^:]*: this line is not an expense\.)$/', '', $row[0]), $row[1]], $this->tableRows($html, "What the documents of {$name} put on each account"));
            $this->assertSame(array_map(static fn (string $account, int $cents): array => [$account, self::shown($cents)], array_keys($page['totals_by_account']), $page['totals_by_account']), $accounts, $name);
            $this->assertSame([['Total', self::shown($page['total'])]], $this->tableRows($html, "What the documents of {$name} put on each account", 'tfoot'));
            $documents = $this->tableRows($html, "The documents of {$name}, oldest first");
            $this->assertSame(array_map(static fn (array $row): array => [date('M j, Y', (int) strtotime($row['date'])), $row['document'], self::shown($row['amount'])], $page['documents']),
                array_map(static fn (array $row): array => [$row[0], implode(' ', array_slice(explode(' ', $row[1]), 0, str_starts_with($row[1], 'Tax') ? 3 : 2)), $row[5]], $documents), $name);

            foreach ($page['documents'] as $index => $document) {
                $document['void'] === null ? $this->assertStringNotContainsString('Void', $documents[$index][1]) : $this->assertStringContainsString('Void '.date('M j, Y', (int) strtotime($document['void'])), $documents[$index][1]);
            }
        }

        $this->assertPageSays($this->read(route('expenses.vendors.show', $id('Keyline Parts Supply'))), 'January 1, 2027 to December 31, 2027', '1500 Tools and equipment is an asset: this line is not an expense.', 'Change');

        // BM181 and BM182, paid to vendors, and the CSV.
        $want = $expected['paid_to_vendors']['2027'];
        $html = $this->read(route('expenses.totals'));
        $columns = static fn (array $row, callable $write): array => array_map($write, [$row['by_bank'], $row['by_card'], $row['total']]);
        $this->assertSame(array_map(static fn (string $name, array $row): array => [$name, ...$columns($row, self::shown(...))], array_keys($want['rows']), $want['rows']), $this->tableRows($html, 'Paid to each vendor in 2027, by bank and by card'));
        $this->assertSame([['Total', ...$columns($want['totals'], self::shown(...))]], $this->tableRows($html, 'Paid to each vendor in 2027', 'tfoot'));
        $this->assertPageSays($html, 'Paid to vendors in 2027', 'as it stands on July 31, 2027', PaidToVendors::SENTENCE, PaidToVendors::NOT_COUNTED, "A year's total can still change: voiding one of its documents lowers it, even when the void is dated in a later year.");
        $this->assertSame([['Year', 'Vendor', 'By bank', 'By card', 'Total'], ...array_map(static fn (string $name, array $row): array => ['2027', $name, ...$columns($row, self::typedCents(...))], array_keys($want['rows']), $want['rows']), ['2027', 'Totals', ...$columns($want['totals'], self::typedCents(...))]],
            $this->csv(route('expenses.totals', ['year' => 2027, 'format' => 'csv']), 'paid-to-vendors-2027.csv'));
        $list = $this->read(route('expenses', ['from' => '2027-05-01', 'to' => '2027-07-31', 'void' => '1']));

        foreach (array_diff(array_keys($want['rows']), [PaidToVendors::NO_VENDOR]) as $name) {
            $this->assertStringContainsString('<a href="'.e(route('expenses.vendors.show', ['contact' => $id($name), 'from' => '2027-01-01', 'to' => '2027-12-31'])).'">'.e($name).'</a>', $html);
            $this->assertStringContainsString('<a href="'.route('expenses.vendors.show', $id($name)).'">'.e($name).'</a>', $list);
        }

        preg_match_all('~<option value="(\d+)"( selected)?\s*>~', $html, $years);
        $this->assertSame([['2027', '2026'], [' selected', '']], [$years[1], $years[2]]);
        $html = $this->read(route('expenses.totals', ['year' => 2026]));
        $this->assertPageSays($html, 'Paid to vendors in 2026', 'No expense, refund or tax payment that counts is dated in 2026.', PaidToVendors::SENTENCE);
        $this->assertStringNotContainsString('Download CSV', $html);

        // BM127, home.
        $html = $this->read(route('home'));
        $this->assertPageSays($html, 'Money out this month $'.self::plainCents($expected['money_out']['2027-07']).'Last month $'.self::plainCents($expected['money_out']['2027-06']), '2010 Credit card owed $125.00 Pay this card, 2010 Credit card', 'Owed to you $1,113.36', 'Account 1010', 'Transfers and journal entries are not money out.');
        $this->assertSame(12500, $expected['card_balance_by_day']['2010']['2027-07-31']);
        $this->assertStringNotContainsString('Ledger check', $html);
        $this->assertStringContainsString('href="'.route('expenses.transfers.create', ['card' => $this->accountId('2010')]).'">Pay this card<', $html);

        // The list's CSV: byte for byte what the fixture expects, and the address the page gives.
        $file = new CsvWriter(ExpenseList::CSV_HEADER);

        foreach ($expected['expenses_csv'] as $row) {
            $file->row(array_values(array_replace($row, ['line_amount' => Money::ofMinor($row['line_amount'])])));
        }

        $query = ['from' => '2027-05-01', 'to' => '2027-07-31', 'void' => '1'];
        $url = route('expenses', $query + ['format' => 'csv']);
        $this->assertStringContainsString('href="'.e($url).'">Download CSV</a>', $this->read(route('expenses', $query)));
        $this->assertSame($file->contents(), $this->get($url)->assertOk()->assertHeader('Content-Disposition', 'attachment; filename="expenses-2027-05-01-to-2027-07-31.csv"')->getContent());
    }

    public function test_the_lists_csv_holds_what_the_filters_take_on_every_page(): void
    {
        $this->startExpenseBooks();
        $this->recordExpense($this->expenseForm(['amount_minor' => 900], [['5010', 600], ['6040', 300]]), 'a split');
        $this->recordExpense($this->expenseForm(['amount_minor' => 700, 'contact_id' => $this->vendor('Cedar Lane Properties')->id]), 'another vendor');

        for ($i = 0; $i < ExpenseList::PER_PAGE; $i++) {
            $this->recordExpense($this->expenseForm(['expense_date' => '2027-05-09', 'amount_minor' => 100 + $i]), "one of many {$i}");
        }

        $query = ['vendor' => $this->vendor()->id, 'account' => $this->accountId('5010'), 'money' => $this->accountId('2010'), 'kind' => 'expense', 'no_receipt' => '1'];
        $html = $this->read(route('expenses', $query));
        preg_match('~href="([^"]*format=csv[^"]*)"~', $html, $link);
        $rows = $this->csv(html_entity_decode($link[1]), 'expenses-2027-05-01-to-2027-05-31.csv');
        // Every page's documents, a split's every line, nobody else's: 50 of one line and one of two, and the header.
        $this->assertCount(53, $rows);
        $this->assertSame(['Keyline Parts Supply'], array_values(array_unique(array_column(array_slice($rows, 1), 4))));
        $this->assertSame([['5010', '6.00'], ['6040', '3.00']], array_map(static fn (array $row): array => [$row[6], $row[8]], array_slice($rows, -2)));
        $this->assertStringNotContainsString('Download CSV', $this->read(route('expenses', ['from' => '2027-01-01', 'to' => '2027-01-31'])));
        // Dates that can't be read give the page with its reason, not a file.
        $this->assertStringContainsString('Choose a date', (string) $this->get(route('expenses', ['from' => 'soon', 'format' => 'csv']))->assertStatus(422)->assertHeader('Content-Type', 'text/html; charset=utf-8')->getContent());
    }

    public function test_a_name_and_a_memo_shaped_like_formulas_are_made_harmless_in_every_file(): void
    {
        $this->startExpenseBooks();
        $name = '=HYPERLINK("http://bad.example","Paid")';
        $vendor = app(Contacts::class)->create(['name' => $name, 'is_customer' => false, 'is_vendor' => true]);
        $this->recordExpense($this->expenseForm(['contact_id' => $vendor->id, 'reference' => '+1', 'amount_minor' => 1200], [['5010', 1200, '@SUM(A1:A9)']]), 'a formula');
        $safe = '"\'=HYPERLINK(""http://bad.example"",""Paid"")"';

        $list = (string) $this->get(route('expenses', ['format' => 'csv']))->assertOk()->getContent();
        $this->assertStringContainsString("2027-05-10,Expense 1,expense,'+1,{$safe},2010 Credit card,5010,Parts used,12.00,'@SUM(A1:A9),0,\r\n", $list);
        $this->assertStringContainsString("\r\n{$safe},,12.00,0.00,0.00\r\n", (string) $this->get(route('expenses.vendors', ['format' => 'csv']))->assertOk()->getContent());
        $this->assertStringContainsString("\r\n2027,{$safe},0.00,12.00,12.00\r\n", (string) $this->get(route('expenses.totals', ['format' => 'csv']))->assertOk()->getContent());

        // On the pages it is text.
        $markup = app(Contacts::class)->create(['name' => '<b>Bold</b> & Co', 'is_customer' => false, 'is_vendor' => true]);
        $this->recordExpense($this->expenseForm(['contact_id' => $markup->id]), 'markup');

        foreach ([route('expenses'), route('expenses.vendors'), route('expenses.vendors.show', $markup), route('expenses.totals'), route('expenses.show', 2)] as $url) {
            $html = $this->read($url);
            $this->assertStringNotContainsString('<b>Bold', $html, $url);
            $this->assertPageSays($html, '<b>Bold</b> & Co');
        }
    }

    public function test_a_vendors_page_for_each_kind_of_contact_and_dates_it_cannot_read(): void
    {
        $this->startExpenseBooks();
        $contacts = app(Contacts::class);
        $vendor = $this->vendor();
        $this->voidOf($this->recordExpense($this->expenseForm(['amount_minor' => 4400]), 'void'));
        $this->recordExpense($this->expenseForm(['expense_date' => '2027-04-30', 'amount_minor' => 1500]), 'in april');
        $this->get(route('expenses.vendors.show', $this->customerOnly()))->assertNotFound();
        $this->get(route('expenses.vendors.show', 9999))->assertNotFound();

        $html = $this->read(route('expenses.vendors.show', ['contact' => $vendor, 'from' => '2027-05-01', 'to' => '2027-05-31']));
        $this->assertPageSays($html, 'Paid in 2027 $15.00', 'Void May 10, 2027', 'Nothing in these dates counts', 'its row is struck through and counts nothing');
        $this->assertStringContainsString('<tr  class="is-void" >', preg_replace('/<tr\s+class="is-void"\s*>/', '<tr  class="is-void" >', $html));
        $this->assertStringContainsString('href="'.route('expenses.create', ['vendor' => $vendor->id]).'"', $html);
        $this->assertStringContainsString('href="'.route('expenses.refunds.create', ['vendor' => $vendor->id]).'"', $html);
        $this->assertSame((string) $vendor->id, $this->formFields($this->read(route('expenses.refunds.create', ['vendor' => $vendor->id])))['vendor']);

        foreach ([['from' => 'soon'], ['from' => '2027-06-01', 'to' => '2027-05-01']] as $dates) {
            $html = (string) $this->get(route('expenses.vendors.show', ['contact' => $vendor] + $dates))->assertStatus(422)->getContent();
            $this->assertStrictMarkup($html, 'dates that cannot be read');
            $this->assertStringContainsString('href="#vd-from"', $html);
            $this->assertPageSays($html, 'Paid in 2027 $15.00');
            $this->assertStringNotContainsString('Totals by account', $html);
        }

        // Retired: no new expense, a refund still. No longer marked a vendor: still listed, and says so.
        $contacts->retire($vendor);
        $html = $this->read(route('expenses.vendors.show', $vendor));
        $this->assertPageSays($html, 'Retired', 'Record a refund');
        $this->assertStringNotContainsString('New expense', $html);
        $contacts->change($vendor, ['is_vendor' => false, 'is_customer' => true]);
        $this->assertPageSays($this->read(route('expenses.vendors')), 'Keyline Parts Supply Not marked a vendor Retired');
        $this->assertStringContainsString('>The contact</a>', $this->read(route('expenses.vendors.show', $vendor)));
    }

    public function test_the_years_offered_and_a_year_that_cannot_be_read(): void
    {
        $this->startExpenseBooks();
        $this->get(route('expenses.totals'))->assertOk()->assertSee('No expense, refund or tax payment that counts is dated in 2027.');
        $this->travelTo('2028-01-20 12:00:00');
        $this->voidOf($this->recordExpense($this->expenseForm(['expense_date' => '2027-12-01', 'amount_minor' => 900]), 'void next year'), '2028-01-10');
        $this->recordExpense($this->expenseForm(['expense_date' => '2027-12-02', 'amount_minor' => 300]), 'stands');
        $this->assertSame([['Keyline Parts Supply', '0.00', '3.00', '3.00']], $this->tableRows($this->read(route('expenses.totals', ['year' => '2027'])), 'Paid to each vendor in 2027'), 'a void dated in the next year lowers this one');

        $years = function (string $html): array {
            preg_match_all('~<option value="(\d+)"~', $html, $found);

            return $found[1];
        };
        $this->assertSame(['2028', '2027', '2026'], $years($this->read(route('expenses.totals'))));
        $this->assertSame(['2028', '2027', '2026', '2019'], $years($this->read(route('expenses.totals', ['year' => '2019']))));

        foreach (['soon', '27', '02027', '2027-01'] as $year) {
            $html = (string) $this->get(route('expenses.totals', ['year' => $year, 'format' => 'csv']))->assertStatus(422)->getContent();
            $this->assertStrictMarkup($html, $year);
            $this->assertPageSays($html, '"Year" isn\'t a year Anvil Books can read. Choose a year, such as 2028.');
            $this->assertStringContainsString('href="#py-year"', $html);
        }
    }

    public function test_books_with_nothing_posted_have_their_pages_too(): void
    {
        $this->signInTheInvoicingOwner();
        $this->travelTo('2027-05-10 12:00:00');

        preg_match_all('~<option value="(\d+)"~', $this->read(route('expenses.totals')), $years);
        $this->assertSame(['2027', '2026'], $years[1], 'this year and last are offered when no entry and no expense has a date');

        foreach ([route('expenses.vendors'), route('expenses.transfers'), route('expenses'), route('home'), route('expenses.totals', ['year' => 2026])] as $url) {
            $this->get($url)->assertOk();
        }

        $this->get(route('expenses.vendors', ['format' => 'csv']))->assertOk();

        // A list where the default account goes, which no form sends, is refused as an account that is not known.
        $this->post(route('contacts.store'), ['name' => 'Listed', 'is_vendor' => '1', 'default_account' => ['1']])->assertStatus(422)->assertSee('href="#ct-default"', false);
        $this->assertSame(0, Contact::query()->count());
    }

    public function test_year_totals_name_no_form_and_no_threshold(): void
    {
        $this->startExpenseBooks();
        $this->recordExpense($this->expenseForm(), 'something paid');
        preg_match('~<main.*</main>~s', $this->read(route('expenses.totals')), $main);
        $text = strip_tags(str_replace(PaidToVendors::SENTENCE, '', html_entity_decode($main[0])));
        $this->assertDoesNotMatchRegularExpression('/1099|1096|W-9|NEC|threshold|IRS|\btax id|\bfile\b|\$\s?\d|information return/i', $text);
        $this->assertPageSays($main[0], PaidToVendors::SENTENCE);
    }

    public function test_the_contact_form_keeps_a_vendors_default_account(): void
    {
        $this->startExpenseBooks();
        $vendor = $this->vendor();
        $form = $this->formFields($this->read(route('contacts.show', $vendor)));
        $this->assertSame('', $form['default_account']);
        $send = fn (array $changes): TestResponse => $this->post(route('contacts.update', $vendor), $changes + $form);

        // Not a vendor, no field; "Add a vendor" has it from the start.
        $customer = $this->customerOnly();
        $this->assertArrayNotHasKey('default_account', $this->formFields($this->read(route('contacts.show', $customer))));
        $this->assertArrayNotHasKey('default_account', $this->formFields($this->read(route('contacts.create'))));
        $new = $this->formFields($this->read(route('contacts.create', ['vendor' => 1])));
        $this->assertSame(['1', ''], [$new['vendor'], $new['default_account']]);

        // It offers what an expense's line may take, and nothing else.
        preg_match('~<select id="ct-default".*?</select>~s', $this->read(route('contacts.show', $vendor)), $select);
        $this->assertStringContainsString('>5010 Parts used</option>', $select[0]);

        foreach (['1010 ', '2010 ', '1200 ', '2200 ', '3900 '] as $kept) {
            $this->assertStringNotContainsString(">{$kept}", $select[0]);
        }

        // Set, and nothing recorded changes; the page shows it, and line 1 of a new expense starts with it.
        $before = $this->rowsWritten();
        $send(['default_account' => (string) $this->accountId('5010')])->assertRedirect(route('contacts.show', $vendor))->assertSessionHas('status', 'Saved.');
        $this->assertSame(1, $this->rowsWritten()['activity_history'] - $before['activity_history']);
        $this->assertSame($before['ledger_lines'], $this->rowsWritten()['ledger_lines']);
        $form = $this->formFields($this->read(route('contacts.show', $vendor)));
        $this->assertSame((string) $this->accountId('5010'), $form['default_account']);
        $this->assertPageSays($this->read(route('expenses.vendors.show', $vendor)), 'Default account 5010 Parts used');
        $this->assertSame((string) $this->accountId('5010'), $this->formFields($this->read(route('expenses.create', ['vendor' => $vendor->id])))['lines'][1]['account']);

        // Refused in the service's words, with everything wrong said at once and everything typed kept.
        $refused = [
            '1010' => '1010 Checking is a bank account. Use Transfer to move money between your own accounts.',
            '1200' => '1200 Accounts receivable holds what customers owe, which moves only through invoicing.',
            '2200' => '2200 Sales tax payable holds the sales tax you collected. Use the sales tax payment, so the sales tax summary stays whole.',
        ];

        foreach ($refused as $code => $sentence) {
            $rows = $this->rowsWritten();
            $html = (string) $send(['name' => '', 'phone' => '555 0100', 'default_account' => (string) $this->accountId((string) $code)])->assertStatus(422)->getContent();
            $this->assertStrictMarkup($html, $sentence);
            $this->assertStringContainsString("<a href=\"#ct-default\">{$sentence}</a>", $html);
            $this->assertStringContainsString('<a href="#ct-name">Give the contact a name.</a>', $html);
            $this->assertSame(['', '555 0100', (string) $this->accountId((string) $code)], [$this->formFields($html)['name'], $this->formFields($html)['phone'], $this->formFields($html)['default_account']]);
            $this->assertSame([$rows, null, $this->accountId('5010')], [$this->rowsWritten(), $vendor->fresh()?->phone, $vendor->fresh()?->default_account_id]);
        }

        $this->assertStringContainsString('Choose an account that is in the chart.', (string) $send(['default_account' => 'abc'])->assertStatus(422)->getContent());
        // An account that is right changes nothing when the name is refused.
        $send(['name' => '', 'default_account' => (string) $this->accountId('6040')])->assertStatus(422)->assertDontSee('#ct-default"', false);
        $this->assertSame($this->accountId('5010'), $vendor->fresh()?->default_account_id);

        // Retired since: the form still says which, saves without changing it, and starts no expense with it.
        app(ChartOfAccounts::class)->retire(LedgerAccount::query()->findOrFail($this->accountId('5010')));
        $html = $this->read(route('contacts.show', $vendor));
        $this->assertStringContainsString('<optgroup label="Not offered"><option value="'.$this->accountId('5010').'" selected>5010 Parts used (retired)</option></optgroup>', $html);
        $this->post(route('contacts.update', $vendor), ['phone' => '555 0101'] + $this->formFields($html))->assertRedirect();
        $this->assertSame(['555 0101', $this->accountId('5010')], [$vendor->fresh()?->phone, $vendor->fresh()?->default_account_id]);
        $this->assertPageSays($this->read(route('expenses.vendors.show', $vendor)), 'Retired: a new expense starts with none.');

        // Taken away in the form that stops it being a vendor; a form without the field leaves it alone.
        $other = $this->vendor('Cedar Lane Properties');
        app(Vendors::class)->setDefaultAccount($other, $this->accountId('6040'));
        $this->post(route('contacts.update', $other), ['name' => $other->name, 'vendor' => '1'])->assertRedirect();
        $this->assertSame($this->accountId('6040'), $other->fresh()?->default_account_id);
        $this->post(route('contacts.update', $other), ['name' => $other->name, 'customer' => '1', 'default_account' => ''])->assertRedirect();
        $this->assertSame([false, null], [$other->fresh()?->is_vendor, $other->fresh()?->default_account_id]);
    }

    public function test_a_new_vendor_is_added_with_its_default_account_or_not_at_all(): void
    {
        $this->startExpenseBooks();
        $form = ['name' => 'Birch Lane Felts', 'vendor' => '1', 'default_account' => (string) $this->accountId('5010')];
        $before = $this->rowsWritten();
        $this->post(route('contacts.store'), ['default_account' => (string) $this->accountId('2010')] + $form)->assertStatus(422)->assertSee('2010 Credit card is a card account.');
        $html = (string) $this->post(route('contacts.store'), ['name' => '', 'default_account' => (string) $this->accountId('2010')] + $form)->assertStatus(422)->getContent();
        $this->assertPageSays($html, 'Give the contact a name.', '2010 Credit card is a card account.');
        $html = (string) $this->post(route('contacts.store'), ['vendor' => '0', 'customer' => '1'] + $form)->assertStatus(422)->getContent();
        $this->assertStringContainsString('<a href="#ct-vendor">Birch Lane Felts is not marked a vendor. Mark it a vendor first.</a>', $html);
        $this->assertSame((string) $this->accountId('5010'), $this->formFields($html)['default_account']);
        $this->assertSame($before, $this->rowsWritten(), 'a refusal adds no contact');

        $this->post(route('contacts.store'), $form)->assertRedirect();
        $this->assertSame($this->accountId('5010'), $this->vendor('Birch Lane Felts')->default_account_id);
    }

    public function test_home_says_what_each_card_is_owed_and_the_ledger_check_as_the_cards_leave_it_room(): void
    {
        $this->startExpenseBooks();
        $card = LedgerAccount::query()->findOrFail($this->accountId('2010'));
        $owed = $this->read(route('home'));
        $this->assertPageSays($owed, '2010 Credit card owed $', 'Pay this card, 2010 Credit card');
        $this->assertStringNotContainsString('Ledger check', $owed);
        $this->assertStringNotContainsString('Money out this month', $owed);
        $this->recordExpense($this->expenseForm(['amount_minor' => 5000]), 'something');
        $this->assertPageSays($this->read(route('home')), 'Money out this month $50.00Last month $0.00', '2010 Credit card owed $');

        // Paid over what was owed, there is nothing to pay.
        $this->recordTransfer($this->transferForm(['amount_minor' => 90000000]), 'too much');
        $over = $this->read(route('home'));
        $this->assertPageSays($over, ' owed to you on 2010 Credit card');
        $this->assertStringContainsString('href="'.route('accounts.card', $card).'"', $over);
        $this->assertStringNotContainsString('Pay this card', $over);

        // A check that found a problem is never hidden by the card.
        $checked = static fn (bool $passed) => History::record(Action::LEDGER_CHECKED, Action::SUBJECT_LEDGER, null, null, ['passed' => $passed, 'entries' => 3, 'lines' => 6, 'debits' => 1, 'credits' => 1, 'faults' => []]);
        $checked(false);
        $this->assertPageSays($this->read(route('home')), 'The ledger check found a problem', 'when 3 entries were checked.', 'See the check of the ledger', 'on 2010 Credit card');
        $checked(true);
        $this->assertStringNotContainsString('edger check', $this->read(route('home')));

        // Two cards: neither is "the card", so the ledger check is said, and each card is named.
        $second = app(ChartOfAccounts::class)->create(['code' => '2020', 'name' => 'Store card', 'type' => 'liability', 'subtype' => 'credit_card']);
        $two = $this->read(route('home'));
        $this->assertPageSays($two, 'Ledger check passed', ' owed to you on 2010 Credit card', 'Nothing owed on 2020 Store card');
        $this->assertTrue(mb_check_encoding($two, 'UTF-8'));
        app(ChartOfAccounts::class)->retire($second);
        $this->assertStringNotContainsString('Ledger check', $this->read(route('home')));
        // None.
        DB::table('ledger_accounts')->where('subtype', 'credit_card')->update(['subtype' => 'other_current_liability']);
        $this->assertPageSays($this->read(route('home')), 'Ledger check passed');
    }
}
