<?php

namespace Tests\Feature\Invoicing;

use Anvil\Core\Money;
use App\Contacts\Contacts;
use App\Csv\CsvWriter;
use App\Http\Books\Figures;
use App\Http\Controllers\Sales\CustomersController;
use App\Http\Controllers\Sales\ReceivablesController;
use App\Http\Controllers\Sales\SalesTaxController;
use App\Invoicing\CarriedIn;
use App\Invoicing\CustomerPage;
use App\Invoicing\Customers;
use App\Invoicing\Receivables;
use App\Invoicing\SalesHome;
use App\Invoicing\SalesTaxSummary;
use App\Invoicing\Statements;
use App\Ledger\Reasons;
use App\Ledger\Refused;
use App\Models\Contact;
use App\Models\HistoryEntry;
use App\Models\Invoice;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\AssertsStrictMarkup;
use Tests\Support\ReadsBookPages;
use Tests\Support\ReplaysLarkspurInvoicing;
use Tests\TestCase;

/**
 * The reading pages of Sales (the invoicing plan's section M; mockups/books-0.7:
 * customer, customer-credit, customer-retire-refused, receivables,
 * receivables-credit, receivables-empty, statement, sales-tax,
 * sales-tax-negative, home, home-first), on the invoicing fixture replayed
 * through its services: each page's figures equal the service's and
 * expected.json's on each fixture date it is shown for; the empty states; the
 * gates; the CSVs' exact content; every link on them resolves; a date that
 * can't be read, or a "from" after a "to", answers with the form and a
 * sentence; and retiring a customer that owes or holds credit is refused.
 */
class SalesReadingPagesTest extends TestCase
{
    use AssertsStrictMarkup;
    use ReadsBookPages;
    use ReplaysLarkspurInvoicing;
    use RunsOnEngines;

    private function replayedOn(string $date): void
    {
        $this->replayLarkspurInvoicing();
        $this->travelTo(CarbonImmutable::parse("{$date} 12:00:00", 'UTC'));
    }

    /** @return list<string> the local links of a page, without their host */
    private function links(string $html): array
    {
        preg_match_all('~href="(http://[^"/]+)?(/[^"#]*)~', $html, $matches);

        return array_values(array_unique(array_map(static fn (string $link): string => html_entity_decode($link, ENT_QUOTES | ENT_HTML5), $matches[2])));
    }

    private function assertLinksResolve(string $html, string $page): void
    {
        foreach ($this->links($html) as $link) {
            if (str_starts_with($link, '/build/') || str_starts_with($link, '/icons/') || str_ends_with($link, '.ico') || str_ends_with($link, '.webmanifest')) {
                continue;
            }

            $response = $this->get($link);

            // A page that is another's (a write-off is shown on its invoice) answers with where it is.
            if ($response->isRedirect()) {
                $response = $this->get((string) $response->headers->get('Location'));
            }

            $this->assertSame(200, $response->getStatusCode(), "{$page} links to {$link}, which answers {$response->getStatusCode()}");
        }
    }

    private static function money(int $minor): string
    {
        return Figures::money(Money::ofMinor($minor));
    }

    public function test_the_customer_page_shows_the_services_figures_its_lists_and_what_can_be_done(): void
    {
        $this->replayedOn('2027-04-30');
        $expected = self::invoicingExpected();
        $hollis = $this->customerIds['hollis'];
        $service = app(CustomerPage::class)->on($hollis, '2027-04-30');

        $html = (string) $this->get(route('sales.customer', $hollis))->assertOk()->getContent();
        $this->assertStrictMarkup($html, 'the customer page');

        // The figures: the service's, and expected.json's aging and credit on April 30.
        $aged = array_values(array_filter($expected['aging']['2027-04-30']['invoices'], static fn (array $invoice): bool => $invoice['customer'] === 'Hollis Academy of Music'));
        $owed = array_sum(array_column($aged, 'open'));
        $overdue = array_sum(array_map(static fn (array $invoice): int => $invoice['days_past_due'] > 0 ? $invoice['open'] : 0, $aged));
        $this->assertSame($owed, $service['owed_minor']);
        $this->assertSame($overdue, $service['overdue_minor']);
        $this->assertSame(-$expected['aging']['2027-04-30']['by_customer']['Hollis Academy of Music']['credit'], $service['credit_minor']);
        $this->assertPageSays($html, 'Owed '.self::money($owed).'Open on invoices', 'Overdue '.self::money($overdue).'2 invoices past the due date', 'Credit '.self::money($service['credit_minor']).'Paid in, not yet applied', 'Oldest due Jan 30, 2027 On Apr 30, 2027');
        $this->assertPageSays($html, 'Tax-exempt. Exemption certificate on file, January 2027. No sales tax is charged, and this note is printed on every invoice.');

        // The open invoices, the oldest due first, each linking to its page.
        $rows = $this->tableRows($html, 'open invoices, the oldest due first');
        $this->assertSame(array_map(static fn (array $invoice): string => $invoice['kind'] === 'carried_in' ? "{$invoice['number']} Carried in" : $invoice['number'], $aged), array_column($rows, 0));
        $this->assertSame(array_map(static fn (array $invoice): string => (string) $invoice['days_past_due'], $aged), array_column($rows, 3));
        $this->assertSame(array_map(static fn (array $invoice): string => self::plainCents($invoice['open']), $aged), array_column($rows, 5));
        $this->assertSame([['Open on Apr 30, 2027', self::plainCents($owed)]], array_map(static fn (array $row): array => array_values(array_filter($row, static fn (string $cell): bool => $cell !== '')), $this->tableRows($html, 'open invoices, the oldest due first', 'tfoot')));

        // Every invoice, payment, credit note and refund listed is the service's, newest first.
        $this->assertSame(array_column($service['invoices'], 'number'), array_map(static fn (array $row): string => explode(' ', $row[0])[0], $this->tableRows($html, 'invoices, the newest first')));
        $this->assertSame(array_map(static fn (array $payment): string => $payment['label'], $service['payments']), array_map(static fn (array $row): string => preg_replace('/ (Kept as credit|Void)$/', '', $row[0]), $this->tableRows($html, 'payments, the newest first')));
        if ($service['credit_notes'] === []) {
            $this->assertStringNotContainsString('id="cu-cn"', $html);
        } else {
            $this->assertSame(array_column($service['credit_notes'], 'number'), array_map(static fn (array $row): string => explode(' ', $row[0])[0], $this->tableRows($html, 'credit notes, the newest first')));
        }
        foreach ($service['credit_notes'] as $note) {
            $this->assertStringContainsString('href="'.route('sales.credit-note', $note['credit_note_id']).'"', $html, 'a carried-in credit links to its page too');
        }

        // What can be done: each offered with its button, or said not to be with the service's own reasons.
        foreach (['new_invoice' => route('sales.drafts.create', ['customer' => $hollis]), 'record_payment' => route('sales.payments.create', ['customer' => $hollis]), 'apply_credit' => route('sales.credit.apply', ['customer' => $hollis]), 'refund_credit' => route('sales.refunds.create', ['customer' => $hollis])] as $action => $href) {
            $this->assertTrue($service['actions'][$action]['allowed'], "{$action} is allowed for Hollis on April 30");
            $this->assertStringContainsString('href="'.e($href).'"', $html, $action);
        }

        $this->assertStringContainsString('href="'.e(route('sales.statement', ['customer' => $hollis])).'"', $html);
        $this->assertLinksResolve($html, 'the customer page');

        // A customer with no credit and nothing open: Apply credit is not available, with the reason.
        $westbrook = $this->customerIds['westbrook'];
        $page = app(CustomerPage::class)->on($westbrook, '2027-04-30');
        $this->assertFalse($page['actions']['apply_credit']['allowed']);
        $html = (string) $this->get(route('sales.customer', $westbrook))->assertOk()->getContent();
        $this->assertPageSays($html, 'Owed $0.00', 'Nothing open', 'Apply credit and Refund credit are not available: Westbrook Community Choir holds no credit on April 30, 2027.', 'Not available now');
        $this->assertStringNotContainsString('$0.01 is', $html, 'no sentence about an amount nobody asked for');
        $this->assertPageSays($html, 'Refund 1 Mar 24, 2027 check 1302');

        // A list with nothing in it is not shown, heading and all; the page's buttons still start one.
        $this->assertSame([[], []], [$page['open_invoices'], $page['credit_notes']]);
        $this->assertSame(['cu-next', 'cu-inv', 'cu-pay', 'cu-rf'], self::panels($html));
        $this->assertStringNotContainsString('Open invoices', $html);
        $this->assertStringNotContainsString('Credit notes', $html);

        foreach ([route('sales.drafts.create', ['customer' => $westbrook]), route('sales.payments.create', ['customer' => $westbrook]), route('sales.statement', ['customer' => $westbrook])] as $href) {
            $this->assertStringContainsString('href="'.e($href).'"', $html);
        }

        // The paging of the open invoices reads only a number, and a page past the last is the last.
        $this->get(route('sales.customer', ['contact' => $hollis, 'open' => 'x']))->assertOk();
        $this->get(route('sales.customer', ['contact' => $hollis, 'open' => '99']))->assertOk();

        // A contact that is not a customer and never had an invoice is the contact's page.
        $vendor = Contact::query()->where('is_customer', false)->orderBy('id')->firstOrFail();
        $this->get(route('sales.customer', $vendor))->assertRedirect(route('contacts.show', $vendor));

        // Someone who may read the books but not sell sees the figures and no action.
        Gate::define('manage-sales', static fn (): bool => false);
        $html = (string) $this->get(route('sales.customer', $hollis))->assertOk()->getContent();
        $this->assertPageSays($html, 'Owed '.self::money($owed));
        $this->assertStringNotContainsString('id="cu-next"', $html);
        $this->assertStringNotContainsString(e(route('sales.drafts.create', ['customer' => $hollis])), $html);
        $this->assertStringContainsString(e(route('sales.statement', ['customer' => $hollis])), $html);
    }

    /** @return list<string> the ids of the customer page's panels, in order */
    private static function panels(string $html): array
    {
        preg_match_all('~<section class="panel" aria-labelledby="([^"]+)"~', $html, $matches);

        return $matches[1];
    }

    public function test_a_customer_with_nothing_recorded_gets_one_line_and_the_actions(): void
    {
        $this->setUpLarkspurInvoicing();
        $this->travelTo(CarbonImmutable::parse('2027-04-30 12:00:00', 'UTC'));
        $new = app(Contacts::class)->create(['name' => 'Alder Street School', 'is_customer' => true]);
        $line = 'No invoice, payment, credit note or refund is recorded for Alder Street School up to April 30, 2027.';
        $html = (string) $this->get(route('sales.customer', $new))->assertOk()->getContent();
        $this->assertStrictMarkup($html, 'a new customer');
        $this->assertPageSays($html, $line, 'Owed $0.00', 'Nothing open');
        $this->assertSame([], self::panels($html));

        foreach ([route('sales.drafts.create', ['customer' => $new->id]), route('sales.payments.create', ['customer' => $new->id]), route('sales.statement', ['customer' => $new->id]), route('sales.customers.edit', $new)] as $href) {
            $this->assertStringContainsString('href="'.e($href).'"', $html);
        }

        $this->assertLinksResolve($html, 'a new customer');

        // With an invoice alone: its two lists and what can be done with credit, nothing else, and the line is gone.
        app(CarriedIn::class)->invoice(['contact_id' => $new->id, 'old_number' => 'OLD-1', 'issue_date' => '2026-12-31', 'due_date' => '2027-01-30', 'amount_minor' => 1000]);
        $html = (string) $this->get(route('sales.customer', $new))->assertOk()->getContent();
        $this->assertSame(['cu-next', 'cu-open', 'cu-inv'], self::panels($html));
        $this->assertStringNotContainsString('No invoice, payment, credit note or refund', $html);

        // Retired with nothing recorded: why nothing can be started is still said.
        $retired = app(Contacts::class)->create(['name' => 'Elm Row Theater', 'is_customer' => true]);
        app(Contacts::class)->retire($retired->id);
        $html = (string) $this->get(route('sales.customer', $retired))->assertOk()->getContent();
        $this->assertPageSays($html, 'Retired.', 'is recorded for Elm Row Theater up to April 30, 2027. New invoice is not available: ');
        $this->assertSame([], self::panels($html));
    }

    public function test_a_customer_with_many_invoices_costs_no_query_per_invoice_and_its_open_ones_are_paged(): void
    {
        $this->replayedOn('2027-04-30');
        $okafor = $this->customerIds['okafor'];
        $queries = function (array $query): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->get(route('sales.customer', $query))->assertOk();
            $count = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $count;
        };
        $before = $queries(['contact' => $okafor]);

        // Sixty more open invoices (carried in, so nothing posts): the page reads as many queries as before.
        for ($n = 1; $n <= 60; $n++) {
            app(CarriedIn::class)->invoice(['contact_id' => $okafor, 'old_number' => 'OLD-'.str_pad((string) $n, 3, '0', STR_PAD_LEFT), 'issue_date' => '2026-12-31', 'due_date' => '2027-01-30', 'amount_minor' => 1000 + $n]);
        }

        $this->assertSame($before, $queries(['contact' => $okafor]), 'no query per invoice listed');
        $this->assertSame($before, $queries(['contact' => $okafor, 'open' => '2']), 'nor on the second page');

        // Fifty open invoices to a page, the oldest due first; the rest on the next.
        $html = (string) $this->get(route('sales.customer', $okafor))->assertOk()->getContent();
        $this->assertStrictMarkup($html, 'the first page of open invoices');
        $this->assertCount(CustomersController::OPEN_PER_PAGE, $this->tableRows($html, 'open invoices, the oldest due first'));
        $this->assertPageSays($html, 'Open invoices 1 to 50 of 61.');
        $this->assertStringContainsString('href="'.e(route('sales.customer', ['contact' => $okafor, 'open' => 2])).'#cu-open"', $html);
        $html = (string) $this->get(route('sales.customer', ['contact' => $okafor, 'open' => '2']))->assertOk()->getContent();
        $this->assertCount(11, $this->tableRows($html, 'open invoices, the oldest due first'));
        $this->assertSame('INV-1054', explode(' ', $this->tableRows($html, 'open invoices, the oldest due first')[10][0])[0], 'the latest due last');
        $this->assertPageSays($html, 'Open invoices 51 to 61 of 61.');

        // The latest twenty invoices are listed, with the way to every one.
        $html = (string) $this->get(route('sales.customer', $okafor))->getContent();
        $this->assertCount(CustomerPage::LIST_LIMIT, $this->tableRows($html, 'invoices, the newest first'));
        $this->assertStringContainsString('href="'.e(route('sales', ['customer' => $okafor])).'"', $html);

        // Receivables page their open invoices the same way, and read as many queries for one page as for the next.
        $html = (string) $this->get(route('sales.receivables', ['date' => '2027-04-30']))->assertOk()->getContent();
        $this->assertCount(ReceivablesController::INVOICES_PER_PAGE, $this->tableRows($html, 'Each open invoice and its age'));
        $this->assertPageSays($html, 'Open invoices 1 to 50 of 63.');
        $html = (string) $this->get(route('sales.receivables', ['date' => '2027-04-30', 'page' => '2']))->assertOk()->getContent();
        $this->assertCount(13, $this->tableRows($html, 'Each open invoice and its age'));
    }

    public function test_receivables_age_each_month_end_as_expected_and_say_the_total_equals_the_ledger(): void
    {
        $this->replayedOn('2027-04-30');
        $expected = self::invoicingExpected();
        $names = Contact::query()->pluck('name', 'id')->all();

        foreach ($expected['aging'] as $date => $want) {
            $html = (string) $this->get(route('sales.receivables', ['date' => $date]))->assertOk()->getContent();
            $this->assertStrictMarkup($html, "receivables on {$date}");
            $aging = app(Receivables::class)->agingOn($date);

            $rows = $this->tableRows($html, 'Open balances by customer and days past due');
            $wantRows = [];

            foreach ($want['by_customer'] as $customer => $figures) {
                $wantRows[] = [$customer, ...array_map(static fn (string $bucket): string => self::cellCents($figures[$bucket]), $want['buckets']), $figures['credit'] === 0 ? '' : self::bracketedCents($figures['credit']), self::bracketedCents($figures['total'])];
            }

            $this->assertSame($wantRows, $rows, "the aging by customer on {$date}");
            $totals = $want['totals'];
            $this->assertSame([['Totals', ...array_map(static fn (string $bucket): string => self::plainCents($totals[$bucket]), $want['buckets']), self::bracketedCents($totals['credit']), self::bracketedCents($totals['total'])]], $this->tableRows($html, 'Open balances by customer and days past due', 'tfoot'));

            $open = $want['invoices'];
            usort($open, static fn (array $a, array $b): int => $a['due_date'] <=> $b['due_date']);
            $invoiceRows = $this->tableRows($html, 'Each open invoice and its age');
            $this->assertSame(array_map(static fn (array $invoice): array => [$invoice['kind'] === 'carried_in' ? "{$invoice['number']} Carried in" : $invoice['number'], $invoice['customer'], (string) $invoice['days_past_due'], self::bracketedCents($invoice['open'])], $open), array_map(static fn (array $row): array => [$row[0], $row[1], $row[3], $row[4]], $invoiceRows), "the open invoices on {$date}");

            $this->assertPageSays($html, 'owed to you '.self::money($aging->owedMinor).' Overdue '.self::money($aging->overdueMinor).' Credits '.self::money($aging->creditsMinor));
            $this->assertPageSays($html, 'The total, '.self::money($totals['total']).', equals 1200 Accounts receivable on ');
            $this->assertSame($want['totals']['total'], $aging->owedMinor);
        }

        // The page's links resolve, the customers' to their own pages.
        $html = (string) $this->get(route('sales.receivables'))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('~aria-current="page"\s*>Receivables</a>~', $html);
        $this->assertStringContainsString('href="'.route('sales.customer', $this->customerIds['hollis']).'"', $html);
        $this->assertLinksResolve($html, 'receivables');

        // The CSV: exactly the aging, then the ledger's receivables.
        $csv = $this->get(route('sales.receivables', ['date' => '2027-04-30', 'format' => 'csv']))->assertOk();
        $this->assertSame('attachment; filename="receivables-2027-04-30.csv"', $csv->headers->get('Content-Disposition'));
        $want = $expected['aging']['2027-04-30'];
        $lines = ['Customer,Current,1 to 30 days,31 to 60,61 to 90,Over 90,Credit,Total'];

        foreach ($want['by_customer'] as $customer => $figures) {
            $lines[] = CsvWriter::text($customer).','.implode(',', array_map(static fn (string $key): string => Money::ofMinor($figures[$key])->toPlainString(), [...$want['buckets'], 'credit', 'total']));
        }

        $lines[] = 'Totals,'.implode(',', array_map(static fn (string $key): string => Money::ofMinor($want['totals'][$key])->toPlainString(), [...$want['buckets'], 'credit', 'total']));
        $lines[] = '"1200 Accounts receivable on April 30, 2027",,,,,,,'.Money::ofMinor($want['totals']['total'])->toPlainString();
        $this->assertSame(CsvWriter::BOM.implode("\r\n", $lines)."\r\n", $csv->getContent());
    }

    public function test_receivables_say_nobody_owes_anything_and_answer_a_date_that_cant_be_read_with_the_form(): void
    {
        $this->signInTheInvoicingOwner();
        $html = (string) $this->get(route('sales.receivables'))->assertOk()->getContent();
        $this->assertStrictMarkup($html, 'receivables, empty');
        $this->assertPageSays($html, 'Nobody owes you anything', 'No invoice is open and no customer holds credit on');

        foreach (['2027-02-30', 'tomorrow', '31/01/2027'] as $typed) {
            $html = (string) $this->get(route('sales.receivables', ['date' => $typed]))->assertStatus(422)->getContent();
            $this->assertStrictMarkup($html, "receivables on {$typed}");
            $this->assertPageSays($html, 'The receivables can\'t be shown for that date.', '"As of" isn\'t a date Anvil Books can read.');
            $this->assertStringContainsString('value="'.e($typed).'"', $html, 'what was typed is kept');
            $this->assertStringNotContainsString('Aging by customer', $html);
        }

        $this->get(route('sales.receivables', ['date' => '2027-02-30', 'format' => 'csv']))->assertStatus(422);
    }

    public function test_a_statement_shows_each_expected_statement_and_makes_its_pdf_when_asked(): void
    {
        $this->replayedOn('2027-04-30');
        $expected = self::invoicingExpected();
        $ids = Contact::query()->pluck('id', 'name')->all();

        foreach ($expected['statements'] as $customer => $want) {
            $query = ['customer' => $ids[$customer], 'from' => $want['from'], 'to' => $want['to']];
            $html = (string) $this->get(route('sales.statement', $query))->assertOk()->getContent();
            $this->assertStrictMarkup($html, "the statement for {$customer}");
            $rows = $this->tableRows($html, 'activity between the two dates');
            $this->assertSame(['Balance on January 31, 2027', self::bracketedCents($want['balance_before'])], $rows[0]);
            $this->assertSame(array_map(static fn (array $line): array => [CarbonImmutable::parse($line['date'])->format('M j, Y'), $line['what'], $line['document'], self::cellCents($line['charges']), self::cellCents($line['credits']), self::bracketedCents($line['balance'])], $want['lines']), array_slice($rows, 1), "the statement for {$customer}");
            $this->assertSame(['Balance on Apr 30, 2027', '', '', '', '', self::bracketedCents($want['balance_after'])], $this->tableRows($html, 'activity between the two dates', 'tfoot')[0]);
            $this->assertPageSays($html, 'Statement for '.$customer, 'February 1, 2027 to April 30, 2027');
            $this->assertSame($want['balance_after'], app(Statements::class)->for($ids[$customer], $want['from'], $want['to'])['balance_after_minor']);
            $this->assertLinksResolve($html, "the statement for {$customer}");

            // The PDF, made when asked: in the browser to print, or downloaded.
            $print = $this->get(route('sales.statement.pdf', $query))->assertOk();
            $this->assertSame('application/pdf', $print->headers->get('Content-Type'));
            $this->assertSame('inline; filename="statement-'.$ids[$customer].'-2027-02-01-to-2027-04-30.pdf"', $print->headers->get('Content-Disposition'));
            $this->assertStringStartsWith('%PDF', (string) $print->getContent());
            $download = $this->get(route('sales.statement.pdf', [...$query, 'download' => 1]))->assertOk();
            $this->assertSame('attachment; filename="statement-'.$ids[$customer].'-2027-02-01-to-2027-04-30.pdf"', $download->headers->get('Content-Disposition'));
        }

        // Without a customer: the form, nothing refused.
        $html = (string) $this->get(route('sales.statement'))->assertOk()->getContent();
        $this->assertPageSays($html, 'Choose a customer and two dates, then Show.');

        // A "from" after the "to", a date that can't be read, a customer that isn't one: the form and a sentence, for the page and the PDF.
        $hollis = $this->customerIds['hollis'];
        $html = (string) $this->get(route('sales.statement', ['customer' => $hollis, 'from' => '2027-04-30', 'to' => '2027-02-01']))->assertStatus(422)->getContent();
        $this->assertStrictMarkup($html, 'a statement from after to');
        $this->assertPageSays($html, 'The statement can\'t be shown.', '"From" is after "To": April 30, 2027 comes after February 1, 2027.');
        $this->assertStringContainsString('value="2027-04-30"', $html);
        $html = (string) $this->get(route('sales.statement', ['customer' => $hollis, 'from' => '2027-13-01', 'to' => '2027-04-30']))->assertStatus(422)->getContent();
        $this->assertPageSays($html, '"From" isn\'t a date Anvil Books can read.');
        $html = (string) $this->get(route('sales.statement', ['customer' => '99999', 'from' => '2027-02-01', 'to' => '2027-04-30']))->assertStatus(422)->getContent();
        $this->assertPageSays($html, 'That customer isn\'t one Anvil Books knows.');
        $this->assertSame('text/html; charset=utf-8', strtolower((string) $this->get(route('sales.statement.pdf', ['customer' => $hollis, 'from' => '2027-04-30', 'to' => '2027-02-01']))->assertStatus(422)->headers->get('Content-Type')));
    }

    public function test_the_sales_tax_summary_by_rate_and_month_checks_the_account_and_writes_its_csv(): void
    {
        $this->replayedOn('2027-04-30');
        $expected = self::invoicingExpected();

        foreach ($expected['sales_tax'] as $period => $want) {
            $html = (string) $this->get(route('sales.tax', ['from' => $want['from'], 'to' => $want['to']]))->assertOk()->getContent();
            $this->assertStrictMarkup($html, "the sales tax summary for {$period}");
            $this->assertPageSays($html, SalesTaxController::period($want['from'], $want['to']));

            foreach ($want['by_rate'] as $rate) {
                $percent = SalesTaxSummary::percent($rate['rate_millionths']);
                $rows = $this->tableRows($html, "Sales and tax by kind, at {$percent}");
                $this->assertSame(array_map(static fn (string $figure): array => [SalesTaxSummary::FIGURE_LABELS[$figure], SalesTaxSummary::bracketed($rate['invoices'][$figure]), SalesTaxSummary::bracketed($rate['credit_notes'][$figure]), SalesTaxSummary::bracketed($rate['voids'][$figure]), SalesTaxSummary::bracketed($rate['net'][$figure])], SalesTaxSummary::FIGURES), $rows, "{$period} at {$percent}");
            }

            $this->assertPageSays($html, 'Net sales tax charged, above '.SalesTaxSummary::bracketed($want['net']['tax']), '2200 moved by the invoices, credit notes and voids in these dates '.SalesTaxSummary::bracketed($want['account_moved_by_documents']), '2200 moved in all '.SalesTaxSummary::bracketed($want['account_moved']));

            foreach ($want['other_entries'] as $entry) {
                $this->assertPageSays($html, "{$entry['entry']}, ".CarbonImmutable::parse($entry['date'])->format('M j, Y').": {$entry['memo']} ".SalesTaxSummary::bracketed($entry['amount']));
                $this->assertPageSays($html, 'It also moved by something else, named above');
            }

            $this->assertPageSays($html, SalesTaxSummary::MOVED_THE_SAME, SalesTaxSummary::WHAT_ANVIL_DOES, SalesTaxSummary::WHAT_ANVIL_DOES_NOT_DO, SalesTaxSummary::HOW_BRACKETS_READ);

            if ($want['net']['tax'] < 0) {
                $this->assertPageSays($html, 'Net tax is below zero for these dates: '.SalesTaxSummary::bracketed($want['net']['tax']).'.');
            }

            $this->assertLinksResolve($html, "the sales tax summary for {$period}");
        }

        // March is below zero: in brackets, with its sentence, also as a month of the quarter.
        $this->assertLessThan(0, $expected['sales_tax']['2027-03']['net']['tax']);
        $html = (string) $this->get(route('sales.tax', ['from' => '2027-01-01', 'to' => '2027-03-31']))->assertOk()->getContent();
        $months = $this->tableRows($html, 'Net sales and tax for each month');
        $this->assertSame(['January 2027', 'February 2027', 'March 2027 Below zero'], array_column($months, 0));
        $this->assertSame(SalesTaxSummary::bracketed($expected['sales_tax']['2027-02']['net']['tax']), $months[1][4]);
        $this->assertSame(SalesTaxSummary::bracketed($expected['sales_tax']['2027-03']['net']['tax']), $months[2][4]);
        $this->assertPageSays($html, 'March 2027. Net tax is below zero for these dates: '.SalesTaxSummary::bracketed($expected['sales_tax']['2027-03']['net']['tax']).'.');

        // The CSV: by rate for the dates, then each month, then the account check.
        $csv = (string) $this->get(route('sales.tax', ['from' => '2027-03-01', 'to' => '2027-03-31', 'format' => 'csv']))->assertOk()->assertHeader('Content-Disposition', 'attachment; filename="sales-tax-2027-03-01-to-2027-03-31.csv"')->getContent();
        $want = $expected['sales_tax']['2027-03'];
        $lines = [implode(',', ['Dates', 'Rate', 'Figure', 'Invoices', 'Less credit notes', 'Less voids', 'Net'])];

        foreach (['2027-03-01 to 2027-03-31', '2027-03'] as $dates) {
            foreach ($want['by_rate'] as $rate) {
                foreach (SalesTaxSummary::FIGURES as $figure) {
                    $lines[] = implode(',', [$dates, SalesTaxSummary::percent($rate['rate_millionths']), SalesTaxSummary::FIGURE_LABELS[$figure], ...array_map(static fn (string $column): string => Money::ofMinor($rate[$column][$figure])->toPlainString(), ['invoices', 'credit_notes', 'voids', 'net'])]);
                }
            }
        }

        $lines[] = '2027-03-01 to 2027-03-31,,"2200 Sales tax payable moved by the invoices, credit notes and voids",,,,'.Money::ofMinor($want['account_moved_by_documents'])->toPlainString();
        $lines[] = '2027-03-01 to 2027-03-31,,2200 Sales tax payable moved in all,,,,'.Money::ofMinor($want['account_moved'])->toPlainString();
        $lines[] = '2027-03-01 to 2027-03-31,,Net sales tax charged less what invoicing moved the account,,,,0.00';
        $this->assertSame([], $want['other_entries'], 'March has no other entry');
        $this->assertSame(CsvWriter::BOM.implode("\r\n", $lines)."\r\n", $csv);

        // Dates that can't be used: the form and a sentence, the rates still shown.
        $html = (string) $this->get(route('sales.tax', ['from' => '2027-03-31', 'to' => '2027-03-01']))->assertStatus(422)->getContent();
        $this->assertStrictMarkup($html, 'the sales tax summary, from after to');
        $this->assertPageSays($html, 'The summary can\'t be shown for those dates.', '"From" is after "To"', 'Sales tax rates');
        $html = (string) $this->get(route('sales.tax', ['from' => 'soon', 'to' => '2027-03-01']))->assertStatus(422)->getContent();
        $this->assertPageSays($html, '"From" isn\'t a date Anvil Books can read.');
        $this->get(route('sales.tax', ['from' => 'soon', 'format' => 'csv']))->assertStatus(422);
    }

    public function test_home_shows_owed_overdue_and_credits_and_the_most_overdue_to_whoever_may_read_the_books(): void
    {
        $this->replayedOn('2027-04-30');
        $home = app(SalesHome::class)->on('2027-04-30');
        $html = (string) $this->get(route('home'))->assertOk()->getContent();
        $this->assertStrictMarkup($html, 'home');
        $this->assertPageSays($html, 'Owed to you '.self::money($home['owed_minor']), self::money($home['overdue_minor']).' overdue', 'After '.self::money($home['credits_minor']).' of credits', "To do {$home['overdue_count']} invoices overdue, ".self::money($home['overdue_minor']).' See them, overdue');
        $this->assertStringContainsString('href="'.route('sales.receivables').'">Who owes you</a>', $html);
        $this->assertStringContainsString('href="'.route('expenses.vendors').'">What each vendor is owed</a>', $html);

        // The line leads to those invoices: as many, and as much.
        $list = (string) $this->get(route('sales', ['status' => 'overdue']))->assertOk()->getContent();
        $rows = $this->tableRows($list, 'Invoices, newest first');
        $this->assertCount($home['overdue_count'], $rows);
        $this->assertSame($home['overdue_minor'], array_sum(array_map(static fn (array $row): int => (int) str_replace([',', '.'], '', $row[5]), $rows)));
        $this->assertSame(self::invoicingExpected()['aging']['2027-04-30']['totals']['total'], $home['owed_minor']);

        $rows = $this->tableRows($html, 'most overdue on April 30, 2027');
        $this->assertSame(array_map(static fn (array $invoice): array => [$invoice['carried_in'] ? "{$invoice['number']} Carried in" : $invoice['number'], $invoice['customer'], CarbonImmutable::parse($invoice['due_date'])->format('M j, Y'), (string) $invoice['days_past_due'], self::plainCents($invoice['open_minor'])], $home['most_overdue']), $rows);

        foreach ($home['most_overdue'] as $invoice) {
            $this->assertStringContainsString('href="'.route('sales.invoice', $invoice['invoice_id']).'"', $html);
            $this->assertStringContainsString('href="'.route('sales.customer', $invoice['contact_id']).'"', $html);
        }

        $this->assertStringNotContainsString('No invoices yet', $html);
        $this->assertLinksResolve($html, 'home');

        // Someone who may not read the books sees nothing about sales.
        $this->actingAs(User::query()->forceCreate(['id' => 2, 'name' => 'Someone else', 'email' => 'else@example.test', 'password' => 'not-a-real-hash']));
        $html = (string) $this->get(route('home'))->assertOk()->getContent();
        $this->assertStringNotContainsString('Owed to you', $html);
        $this->assertStringNotContainsString('Most overdue', $html);
        $this->assertStringNotContainsString(self::money($home['owed_minor']), $html);
    }

    public function test_home_says_no_invoices_yet_with_the_carried_in_ones_most_overdue(): void
    {
        $this->setUpLarkspurInvoicing(withCarriedIn: true);
        $this->travelTo(CarbonImmutable::parse('2027-02-01 12:00:00', 'UTC'));
        $html = (string) $this->get(route('home'))->assertOk()->getContent();
        $this->assertStrictMarkup($html, 'home before the first invoice');
        $this->assertPageSays($html, 'No invoices yet', 'Write your first invoice: choose the customer, add lines from your items or type them, and issue it.', 'Most overdue', 'A carried-in invoice is one from before you started invoicing here');
        $this->assertSame(array_column(app(SalesHome::class)->on('2027-02-01')['most_overdue'], 'number'), array_map(static fn (array $row): string => explode(' ', $row[0])[0], $this->tableRows($html, 'most overdue on February 1, 2027')));
        $this->assertLinksResolve($html, 'home before the first invoice');
    }

    public function test_a_customer_that_owes_or_holds_credit_is_not_retired_and_nothing_is_written(): void
    {
        $this->replayedOn('2027-04-30');
        $hollis = $this->customerIds['hollis'];
        $okafor = $this->customerIds['okafor'];
        $history = HistoryEntry::query()->count();

        // Owes and holds credit: one refusal that names both.
        $html = (string) $this->post(route('contacts.retire', $hollis))->assertStatus(422)->getContent();
        $this->assertStrictMarkup($html, 'the retire refusal');
        $sentence = 'Hollis Academy of Music wasn\'t retired. It owes $714.80 on April 30, 2027, on invoice 1042 and INV-1046. It holds $150.00 of credit too. Apply its credit or refund it, record its payments, or write off what can\'t be collected, then retire it.';
        $this->assertPageSays($html, $sentence, 'Retire this customer', 'A customer can be retired once it owes nothing and holds no credit.');
        $this->assertStringContainsString('href="'.route('sales.customer', $hollis).'"', $html);
        $this->assertNull(Contact::query()->findOrFail($hollis)->retired_at);
        $this->assertSame($history, HistoryEntry::query()->count());

        try {
            app(Contacts::class)->retire($hollis);
            $this->fail('Hollis is retired');
        } catch (Refused $refused) {
            $this->assertSame([Reasons::CUSTOMER_HAS_BALANCE], array_map(static fn ($refusal): string => $refusal->reason, $refused->refusals()));
            $this->assertSame([$sentence], array_map(static fn ($refusal): string => $refusal->sentence, $refused->refusals()));
        }

        // Owes only.
        $this->assertSame(['Tamsin Okafor wasn\'t retired. It owes $198.56 on April 30, 2027, on INV-1054. Record its payments, or write off what can\'t be collected, then retire it.'], array_map(static fn ($refusal): string => $refusal->sentence, app(Customers::class)->retireRefusals(Contact::query()->findOrFail($okafor), '2027-04-30')));

        // Holds credit only (Westbrook on March 20, before its refund).
        $westbrook = Contact::query()->findOrFail($this->customerIds['westbrook']);
        $this->assertSame(['Westbrook Community Choir wasn\'t retired. It holds $600.00 of credit on March 20, 2027. Apply the credit to an invoice or refund it, then retire it.'], array_map(static fn ($refusal): string => $refusal->sentence, app(Customers::class)->retireRefusals($westbrook, '2027-03-20')));

        // Nothing owed and no credit: retired, and the list says so.
        $this->assertSame([], app(Customers::class)->retireRefusals($westbrook, '2027-04-30'));
        $this->post(route('contacts.retire', $westbrook))->assertRedirect(route('contacts.show', $westbrook));
        $this->assertNotNull($westbrook->refresh()->retired_at);
        $this->assertPageSays((string) $this->get(route('sales.customer', $westbrook))->assertOk()->getContent(), 'Retired.', 'New invoice is not available');

        // A vendor is never held back by invoicing.
        $vendor = Contact::query()->where('is_customer', false)->orderBy('id')->firstOrFail();
        $this->assertSame([], app(Customers::class)->retireRefusals($vendor, '2027-04-30'));
        $this->assertSame('customer_has_balance', Reasons::CUSTOMER_HAS_BALANCE);
        $this->assertNotSame('', Reasons::sentence(Reasons::CUSTOMER_HAS_BALANCE));
        $this->assertSame(1, Invoice::query()->where('number', 'INV-1054')->count());
    }
}
