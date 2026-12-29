<?php

namespace Tests\Feature\Invoicing;

use App\Estimates\EstimateDrafts;
use App\Estimates\Estimates;
use App\Invoicing\DocumentStore;
use App\Models\Contact;
use App\Models\Invoice;
use App\Models\Item;
use App\Models\LedgerEntry;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Routing\Route as RouteDefinition;
use Illuminate\Support\Facades\Route;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\AssertsStrictMarkup;
use Tests\Support\ReadsBookPages;
use Tests\Support\ReplaysLarkspurInvoicing;
use Tests\TestCase;

/**
 * The Sales pages read from the invoicing fixture replayed through its
 * services (tests/Support/LarkspurInvoicing), on April 30, 2027: every page
 * draws, with strict markup and no link to a page that does not exist; the
 * invoices list's statuses, filters and void rows; each kind of invoice page
 * (open, part paid, paid, void, written off, carried in, its stored PDF
 * missing); the customers' figures; items and the sales tax rates.
 */
class SalesPagesTest extends TestCase
{
    use AssertsStrictMarkup;
    use ReadsBookPages;
    use ReplaysLarkspurInvoicing;
    use RunsOnEngines;

    private function replayed(): void
    {
        $this->replayLarkspurInvoicing();
        $this->travelTo(CarbonImmutable::parse('2027-04-30 12:00:00', 'UTC'));
    }

    private function invoiceId(string $number): int
    {
        return (int) Invoice::query()->where('number', $number)->value('id');
    }

    public function test_every_sales_page_draws_with_strict_markup_and_links_only_to_pages_that_exist(): void
    {
        $this->replayed();
        $contact = Contact::query()->where('is_customer', true)->orderBy('id')->firstOrFail();
        $item = Item::query()->orderBy('id')->firstOrFail();
        $urls = [
            route('sales'),
            route('sales', ['void' => 1]),
            route('sales.customers'),
            route('sales.customers.create'),
            route('sales.customers.edit', $contact),
            route('sales.customer', $contact),
            route('sales.receivables'),
            route('sales.statement'),
            route('sales.statement', ['customer' => $contact->id, 'from' => '2027-02-01', 'to' => '2027-04-30']),
            route('sales.items'),
            route('sales.items.create'),
            route('sales.items.edit', $item),
            route('sales.tax'),
            route('sales.tax.create'),
            route('sales.drafts.create'),
            route('invoicing-settings.edit'),
            route('invoicing-settings.carry-in'),
            route('contacts.show', $contact),
        ];

        foreach (Invoice::query()->orderBy('id')->pluck('id') as $id) {
            $urls[] = route('sales.invoice', $id);
        }

        foreach ($urls as $url) {
            $html = (string) $this->get($url)->assertOk()->getContent();
            $this->assertStrictMarkup($html, $url);
        }
    }

    public function test_the_invoices_list_says_one_status_each_hides_void_invoices_and_filters(): void
    {
        $this->replayed();

        $html = (string) $this->get(route('sales'))->assertOk()->getContent();
        $rows = $this->tableRows($html, 'Invoices, newest first');
        $numbers = array_map(static fn (array $row): string => explode(' ', $row[0])[0], $rows);
        $this->assertSame(['INV-1054', 'INV-1053', 'INV-1052', 'INV-1051', 'INV-1050', 'INV-1047', 'INV-1046', 'INV-1045', '1044', '1043', '1042', '1041', '1038'], $numbers, 'newest first, the two void invoices hidden');
        $this->assertSame(['INV-1054', 'Tamsin Okafor', 'Apr 2, 2027', 'May 2, 2027', '198.56', '198.56', 'Open'], $rows[0]);
        $this->assertSame('Written off', $rows[1][6]);
        $this->assertSame(['INV-1046', 'Hollis Academy of Music', 'Feb 10, 2027', 'Mar 12, 2027', '1,065.00', '415.00', 'Overdue'], $rows[6]);
        $this->assertSame('1042 Carried in', $rows[10][0]);
        $this->assertSame([['Open on Apr 30, 2027', '', '', '', '', '913.36', '']], $this->tableRows($html, 'Invoices, newest first', 'tfoot'));
        $this->assertPageSays($html, 'Void invoices hidden', '13 invoices');

        // Shown on asking, struck through and counting nothing.
        $html = (string) $this->get(route('sales', ['void' => 1]))->assertOk()->getContent();
        $this->assertCount(15, $this->tableRows($html, 'Invoices, newest first'));
        $this->assertSame(2, preg_match_all('~<tr\s+class="is-void"\s*>~', $html));
        $this->assertSame('913.36', $this->tableRows($html, 'Invoices, newest first', 'tfoot')[0][5]);

        // By status, customer and dates.
        $overdue = $this->tableRows((string) $this->get(route('sales', ['status' => 'overdue']))->getContent(), 'Invoices, newest first');
        $this->assertSame(['INV-1046', '1042 Carried in'], array_column($overdue, 0));
        $hollis = $this->tableRows((string) $this->get(route('sales', ['customer' => $this->customerIds['hollis']]))->getContent(), 'Invoices, newest first');
        $this->assertSame(['INV-1046', '1042 Carried in'], array_column($hollis, 0));
        $march = $this->tableRows((string) $this->get(route('sales', ['from' => '2027-03-01', 'to' => '2027-03-31']))->getContent(), 'Invoices, newest first');
        $this->assertSame(['INV-1053', 'INV-1052', 'INV-1051'], array_column($march, 0));
        $none = (string) $this->get(route('sales', ['status' => 'draft']))->assertOk()->getContent();
        $this->assertPageSays($none, 'No invoice matches.');
    }

    public function test_an_issued_invoice_shows_the_document_what_paid_it_its_stored_pdf_and_the_message_to_copy(): void
    {
        $this->replayed();
        $id = $this->invoiceId('INV-1047');
        $entry = LedgerEntry::query()->findOrFail(Invoice::query()->findOrFail($id)->entry_id);

        $html = (string) $this->get(route('sales.invoice', $id))->assertOk()->getContent();
        $this->assertPageSays($html, 'Paid', 'In closed books', 'Tamsin Okafor', 'February 12, 2027', 'March 14, 2027', 'Net 30', $entry->number, 'February 12, 2027 by Owner');
        $this->assertSame([
            ['Repair labor, sticking keys', '4020 Repairs and regulation', 'Not taxable', '2.25', '86.67', '195.01'],
            ['Damper part', '4030 Parts sold', 'Taxable', '1', '23.80', '23.80'],
        ], $this->tableRows($html, 'The lines of INV-1047'));
        $this->assertPageSays($html, 'Subtotal 218.81', 'Sales tax 8% on $23.80 1.90', 'Total 220.71', 'Open balance on April 30, 2027 0.00');
        $this->assertSame([
            ['Mar 5, 2027', 'Credit note CN-0001', '25.70'],
            ['Mar 8, 2027', 'Payment 5, check 412', '195.01'],
        ], $this->tableRows($html, 'What has paid, credited or written off INV-1047'));
        $this->assertStringContainsString('href="'.route('journal.entry', $entry).'"', $html);
        $this->assertStringContainsString('href="'.route('sales.invoice.pdf', ['invoice' => $id, 'download' => 1]).'"', $html);
        $this->assertStringContainsString('href="'.route('sales.invoice.pdf', $id).'"', $html);
        $this->assertStringContainsString('<details class="copy-message"><summary>Copy message</summary>', $html);
        $this->assertMatchesRegularExpression('~<textarea id="msg-INV-1047" rows="9" readonly>Invoice INV-1047 from ~', $html);
        $this->assertPageSays($html, 'Paying, crediting, correcting', 'Record a payment is not available: INV-1047 has nothing open');
        $this->assertStringNotContainsString('<script', preg_replace('~<script src="[^"]*"[^>]*></script>~', '', $html) ?? $html);

        // The PDF as stored: inline for Print, an attachment for Download.
        $print = $this->get(route('sales.invoice.pdf', $id))->assertOk();
        $this->assertSame('application/pdf', $print->headers->get('Content-Type'));
        $this->assertSame('inline; filename="INV-1047.pdf"', $print->headers->get('Content-Disposition'));
        $this->assertStringStartsWith('%PDF', (string) $print->getContent());
        $this->assertSame('attachment; filename="INV-1047.pdf"', $this->get(route('sales.invoice.pdf', ['invoice' => $id, 'download' => 1]))->headers->get('Content-Disposition'));
    }

    public function test_a_void_a_written_off_and_a_carried_in_invoice_each_say_what_happened(): void
    {
        $this->replayed();

        $void = (string) $this->get(route('sales.invoice', $this->invoiceId('INV-1048')))->assertOk()->getContent();
        $reversal = LedgerEntry::query()->where('reverses_entry_id', Invoice::query()->findOrFail($this->invoiceId('INV-1048'))->entry_id)->firstOrFail();
        $this->assertPageSays($void, 'Void', "Reversed by {$reversal->number}", "Voided on March 16, 2027 by {$reversal->number}:", 'INV-1048 keeps its number and its stored PDF.', 'Its date is in closed books, so the void is dated in open books: the closed months keep their figures, and the void lowers income in the month it is dated.', "The \$330.00 carried-in credit CI-0001 had paid on it became Pinecrest Senior Living's credit.", 'The stored PDF is unchanged by the void; this page marks it void.');
        $this->assertSame([
            ['Feb 18, 2027', 'Carried-in credit CI-0001', '330.00'],
            ['Mar 16, 2027', "Released: invoice voided. Carried-in credit CI-0001 keeps it as the customer's credit.", '(330.00)'],
        ], $this->tableRows($void, 'What has paid, credited or written off INV-1048'));
        $this->assertStringContainsString('href="'.route('journal.entry', $reversal).'"', $void);

        $writtenOff = (string) $this->get(route('sales.invoice', $this->invoiceId('INV-1053')))->assertOk()->getContent();
        $this->assertPageSays($writtenOff, 'Written off', 'Written off on April 28, 2027 by', 'to 6090 Bad debts:', 'Open balance on April 30, 2027 0.00');
        $this->assertSame(['Apr 28, 2027', 'Write-off', '194.83'], $this->tableRows($writtenOff, 'What has paid, credited or written off INV-1053')[1] ?? $this->tableRows($writtenOff, 'What has paid, credited or written off INV-1053')[0]);

        $carriedIn = (string) $this->get(route('sales.invoice', $this->invoiceId('1042')))->assertOk()->getContent();
        $this->assertPageSays($carriedIn, 'Overdue', 'Carried in', 'Old number 1042', 'December 31, 2026', 'January 30, 2027', 'Carried in February 1, 2027 by Owner', 'Amount carried in 799.80', 'Open balance on April 30, 2027 299.80');
        $this->assertSame([['Mar 3, 2027', 'Payment 4, bank transfer Transfer 0303', '500.00']], $this->tableRows($carriedIn, 'What has paid, credited or written off 1042'));
        $this->assertStringNotContainsString('Download PDF', $carriedIn);
        $this->assertStringNotContainsString('Copy message', $carriedIn);
        $this->get(route('sales.invoice.pdf', $this->invoiceId('1042')))->assertNotFound();
    }

    public function test_an_invoice_whose_stored_pdf_is_missing_says_so_and_turns_download_and_print_off(): void
    {
        $this->replayed();
        $invoice = Invoice::query()->findOrFail($this->invoiceId('INV-1054'));
        $this->assertTrue(DocumentStore::store()->delete((string) $invoice->pdf_sha256));

        $html = (string) $this->get(route('sales.invoice', $invoice))->assertOk()->getContent();
        $this->assertPageSays($html, 'The stored PDF of INV-1054 is missing or has changed.', 'Anvil Books does not make a new one: put the file back from a backup', 'php artisan anvil:documents:check', 'Download and Print are off until the stored file is put back.');
        $this->assertStringNotContainsString(route('sales.invoice.pdf', $invoice), $html);
        $this->get(route('sales.invoice.pdf', $invoice))->assertRedirect(route('sales.invoice', $invoice));
    }

    public function test_customers_show_what_each_owes_is_overdue_and_holds_as_credit_today(): void
    {
        $this->replayed();
        $html = (string) $this->get(route('sales.customers'))->assertOk()->getContent();

        $this->assertSame([
            ['Hollis Academy of Music Tax-exempt', '714.80', '714.80', '150.00', 'Jan 30, 2027'],
            ['Pinecrest Senior Living', '0.00', '0.00', '0.00', 'Nothing open'],
            ['Ravi and Mei Lindqvist', '0.00', '0.00', '0.00', 'Nothing open'],
            ['Tamsin Okafor', '198.56', '0.00', '0.00', 'May 2, 2027'],
            ['Westbrook Community Choir', '0.00', '0.00', '0.00', 'Nothing open'],
        ], $this->tableRows($html, 'Customers and what each owes'));
        $this->assertSame([['Totals', '913.36', '714.80', '150.00', '']], $this->tableRows($html, 'Customers and what each owes', 'tfoot'));
        $this->assertStringContainsString('href="'.route('sales.customer', $this->customerIds['hollis']).'"', $html);

        // The contact's page shows its invoicing, leads to its form and to the customer's own page.
        $contact = (string) $this->get(route('contacts.show', $this->customerIds['hollis']))->assertOk()->getContent();
        $this->assertPageSays($contact, 'Invoicing', 'Tax-exempt', 'Exemption certificate on file, January 2027');
        $this->assertStringContainsString('href="'.route('sales.customers.edit', $this->customerIds['hollis']).'"', $contact);
        $this->assertStringContainsString('href="'.route('sales.customer', $this->customerIds['hollis']).'"', $contact);
    }

    public function test_items_and_sales_tax_rates_are_listed_as_entered(): void
    {
        $this->replayed();

        $items = (string) $this->get(route('sales.items'))->assertOk()->getContent();
        $this->assertSame([
            ['Parts', 'Parts, priced each time', 'Priced each time', '4030 Parts sold', 'Taxable'],
            ['Regulation', 'Action regulation, priced each time', 'Priced each time', '4020 Repairs and regulation', 'Not taxable'],
            ['Repair labor per hour', 'Repair labor, per hour', '86.67', '4020 Repairs and regulation', 'Not taxable'],
            ['Tuning', 'Piano tuning', '165.00', '4010 Tuning', 'Not taxable'],
        ], $this->tableRows($items, 'Items'));

        $tax = (string) $this->get(route('sales.tax'))->assertOk()->getContent();
        $rows = $this->tableRows($tax, 'Sales tax rates and when each starts');
        $this->assertSame(['Sales tax', '8%', 'January 1, 2026', 'Until March 31, 2027'], array_slice($rows[0], 0, 4));
        $this->assertSame(['Sales tax', '8.25%', 'April 1, 2027', 'From its start'], array_slice($rows[1], 0, 4));
        $this->assertPageSays($tax, 'Nothing here is tax advice.');
    }

    public function test_the_journal_and_an_entry_name_the_document_that_posted_it_and_send_corrections_there(): void
    {
        $this->replayed();
        $invoice = Invoice::query()->findOrFail($this->invoiceId('INV-1045'));
        $entry = LedgerEntry::query()->findOrFail($invoice->entry_id);

        $journal = (string) $this->get(route('journal', ['from' => '2027-02-01', 'to' => '2027-02-28']))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('~Invoice <a class="entry-no" href="'.preg_quote(route('sales.invoice', $invoice), '~').'">INV-1045</a>~', $journal);
        $this->assertPageSays($journal, 'Payment 1');

        $page = (string) $this->get(route('journal.entry', $entry))->assertOk()->getContent();
        $this->assertPageSays($page, 'This entry was posted by invoice INV-1045. It is corrected from the invoice, by a void or a credit note, not reversed here.');
        $this->assertStringContainsString('href="'.route('sales.invoice', $invoice).'"', $page);
        $this->assertStringNotContainsString('href="'.route('journal.reverse', $entry).'"', $page);
        $this->get(route('journal.reverse', $entry))->assertRedirect(route('journal.entry', $entry));
        $this->post(route('journal.reverse.store', $entry), ['date' => '2027-04-30', 'reason' => 'A try'])->assertRedirect(route('journal.entry', $entry));
        $this->assertSame(0, LedgerEntry::query()->where('reverses_entry_id', $entry->id)->count());
    }

    /** @return list<RouteDefinition> */
    private static function salesRoutes(): array
    {
        return array_values(array_filter(Route::getRoutes()->getRoutes(), static function (RouteDefinition $route): bool {
            $name = (string) $route->getName();

            return $name === 'sales' || str_starts_with($name, 'sales.') || str_starts_with($name, 'invoicing-settings.');
        }));
    }

    public function test_every_sales_route_names_a_gate_and_someone_other_than_the_owner_gets_403(): void
    {
        $routes = self::salesRoutes();
        $this->assertCount(77, $routes);

        foreach ($routes as $route) {
            $middleware = $route->gatherMiddleware();
            $this->assertNotSame([], array_filter($middleware, static fn ($item): bool => is_string($item) && str_starts_with($item, 'can:')), "{$route->getName()} names a gate");
            $this->assertContains('auth', $middleware);
            $methods = array_diff($route->methods(), ['HEAD']);
            $this->assertTrue($methods === ['GET'] || $methods === ['POST'], "{$route->getName()} is a GET or a POST");
        }

        $this->replayed();
        // The fixture has no estimate: the first of each is made here.
        app(Estimates::class)->issue(app(EstimateDrafts::class)->create(['contact_id' => $this->customerIds['westbrook'], 'estimate_date' => '2027-04-30', 'lines' => [['description' => 'Action regulation', 'quantity' => '1', 'unit_price_minor' => 34000, 'account_id' => $this->accountId('4020'), 'taxable' => false]]]));
        $this->actingAs(User::query()->forceCreate(['id' => 2, 'name' => 'Someone else', 'email' => 'else@example.test', 'password' => 'not-a-real-hash']));

        foreach ($routes as $route) {
            $parameters = array_fill_keys($route->parameterNames(), 1);
            $method = in_array('POST', $route->methods(), true) ? 'post' : 'get';
            $this->{$method}(route((string) $route->getName(), $parameters))->assertForbidden();
        }

        $this->assertStringNotContainsString('href="'.route('sales').'"', (string) $this->get(route('home'))->assertOk()->getContent());
    }
}
