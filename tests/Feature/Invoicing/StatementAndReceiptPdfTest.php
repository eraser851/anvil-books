<?php

namespace Tests\Feature\Invoicing;

use Anvil\Core\Money;
use App\Invoicing\CustomerPayments;
use App\Invoicing\DocumentStore;
use App\Invoicing\InvoicePdfs;
use App\Invoicing\PaymentReceipts;
use App\Invoicing\Statements;
use App\Ledger\Dates;
use App\Models\Contact;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\ReadsPdfText;
use Tests\Support\ReplaysLarkspurInvoicing;
use Tests\TestCase;

/**
 * The statement and receipt PDFs (the invoicing plan's sections H and I; the
 * approved pdf-statement and pdf-receipt sheets): made when asked, never
 * stored, with the figures Statements and PaymentReceipts give; a void
 * payment's receipt says it is void; a long statement runs over pages with
 * its table's heading on each and no line split between two.
 */
class StatementAndReceiptPdfTest extends TestCase
{
    use ReadsPdfText;
    use ReplaysLarkspurInvoicing;
    use RunsOnEngines;

    public function test_the_fixture_statement_and_receipts_print_their_figures_and_nothing_is_stored(): void
    {
        $this->replayLarkspurInvoicing();
        $period = self::invoicingFixture()['report_dates']['statements'];
        $statements = [];

        foreach ($this->customerIds as $id) {
            $statements[$id] = app(Statements::class)->for($id, $period['from'], $period['to']);
        }

        uasort($statements, static fn (array $a, array $b): int => count($b['lines']) <=> count($a['lines']));
        $longest = reset($statements);
        $footprint = $this->footprint();
        $pdfs = app(InvoicePdfs::class);
        $madeOn = CarbonImmutable::parse('2027-04-30 15:00:00', 'UTC');

        $pdf = $pdfs->statement($longest, $madeOn);
        $text = $this->pdfWords($pdf);
        $this->assertSame(1, $this->pdfPageCount($pdf));
        $this->assertSame("Statement, {$longest['customer']['name']}, February 1, 2027 to April 30, 2027", $this->pdfTitle($pdf));
        $this->assertStringContainsString('Statement February 1, 2027 to April 30, 2027', $text);
        $this->assertStringContainsString('BILL TO '.$longest['customer']['name'], $text);
        $this->assertStringContainsString('DATE DOCUMENT CHARGES CREDITS BALANCE', $text);
        $this->assertStringContainsString('Balance brought forward', $text);

        foreach ($longest['lines'] as $line) {
            $this->assertStringContainsString("{$line['what']}: {$line['document']}", $text);
        }

        $this->assertStringContainsString('Amount due '.Money::ofMinor(max(0, $longest['balance_after_minor']))->format(), $text);
        $this->assertStringContainsString('A balance in brackets is credit held for you.', $text);
        $this->assertStringContainsString('Made on April 30, 2027', $text);
        $this->assertStringContainsString('Page 1 of 1', $text);
        $this->assertTheMarginsHold($pdf);

        $westbrook = (int) Contact::query()->where('name', 'Westbrook Community Choir')->value('id');
        $westbrookText = $this->pdfWords($pdfs->statement($statements[$westbrook], $madeOn));
        $this->assertStringContainsString('Mar 19, 2027 Payment: Payment 8, check 0388 600.00 (600.00)', $westbrookText, 'credit held is in brackets');
        $this->assertStringContainsString('Apr 10, 2027 Void: Void of payment 9 from Westbrook Community Choir 155.00 0.00', $westbrookText);

        $receipt = $pdfs->receipt(app(PaymentReceipts::class)->for(1), CarbonImmutable::parse('2027-02-09 15:00:00', 'UTC'));
        $text = $this->pdfWords($receipt);
        $this->assertSame('Receipt, Payment 1', $this->pdfTitle($receipt));
        $this->assertStringContainsString('Receipt Payment 1', $text);
        $this->assertStringContainsString('RECEIVED FROM Westbrook Community Choir', $text);
        $this->assertStringContainsString('Date received February 9, 2027 Method check 2231 Amount $1,030.34', $text);
        $this->assertStringContainsString('APPLIED TO INVOICE AMOUNT Invoice 1041 660.00 INV-1045 370.34', $text);
        $this->assertStringContainsString('Received $1,030.34', $text);
        $this->assertStringContainsString('Thank you for your payment.', $text);
        $this->assertStringNotContainsString('Void', $text);
        $this->assertStringNotContainsString('Kept as credit', $text);
        $this->assertStringContainsString('Made on February 9, 2027', $text);
        $this->assertTheMarginsHold($receipt);

        $void = $pdfs->receipt(app(PaymentReceipts::class)->for(9), CarbonImmutable::parse('2027-04-30 15:00:00', 'UTC'));
        $text = $this->pdfWords($void);
        $this->assertStringContainsString('Void. This payment was voided on April 10, 2027', $text);
        $this->assertStringNotContainsString('Thank you for your payment.', $text);
        $this->assertStringNotContainsString('Kept as credit', $text);
        $this->assertStringContainsString('Received $155.00', $text);

        $kept = $pdfs->receipt(app(PaymentReceipts::class)->for(8), $madeOn);
        $this->assertStringContainsString('Kept as credit $600.00 Received $600.00', $this->pdfWords($kept));

        $this->assertSame($footprint, $this->footprint(), 'nothing is stored: no row, no file');
    }

    public function test_a_long_statement_repeats_its_heading_on_every_page_and_splits_no_line(): void
    {
        $this->setUpLarkspurInvoicing();
        $contact = Contact::query()->create(['name' => 'Fenwick Choral Society', 'is_customer' => true, 'is_vendor' => false]);
        $payments = app(CustomerPayments::class);
        $date = '2027-02-01';

        for ($n = 1; $n <= 30; $n++) {
            $this->travelTo("{$date} 12:00:00");
            $payments->record([
                'contact_id' => $contact->id, 'payment_date' => $date, 'amount_minor' => 100 + $n, 'method' => 'check',
                'reference' => "{$n} paid by the treasurer from the spring concert fund end{$n}",
                'account_id' => $this->accountId('1010'), 'applications' => [], 'keep_credit' => true,
            ], md5("fenwick-{$n}"));
            $date = $n % 3 === 0 ? Dates::addDays($date, 1) : $date;
        }

        $statement = app(Statements::class)->for($contact->id, '2027-02-01', '2027-03-31');
        $this->assertCount(30, $statement['lines']);
        $this->assertSame(-array_sum(range(101, 130)), $statement['balance_after_minor']);
        $this->assertSame(0, $statement['difference_minor']);

        $pdf = app(InvoicePdfs::class)->statement($statement, CarbonImmutable::parse('2027-03-31 15:00:00', 'UTC'));
        $pages = $this->pdfPageCount($pdf);
        $this->assertSame(3, $pages);
        $places = $this->pdfTextPlaces($pdf);

        for ($page = 1; $page <= $pages; $page++) {
            $headings = array_filter($places, static fn (array $place): bool => $place['page'] === $page && strcasecmp(trim($place['text']), 'Document') === 0);
            $this->assertCount(1, $headings, "the table's heading on page {$page}");
            $this->assertCount(1, array_filter($places, static fn (array $place): bool => $place['page'] === $page && trim($place['text']) === "Page {$page} of {$pages}"), "page {$page}'s footer");
        }

        for ($n = 1; $n <= 30; $n++) {
            $start = array_values(array_filter($places, static fn (array $place): bool => preg_match("/Payment {$n}, check {$n}\\b/", $place['text']) === 1));
            $end = array_values(array_filter($places, static fn (array $place): bool => preg_match("/\\bend{$n}\\b/", $place['text']) === 1));
            $this->assertCount(1, $start, "payment {$n}'s line begins once");
            $this->assertCount(1, $end, "payment {$n}'s line ends once");
            $this->assertSame($start[0]['page'], $end[0]['page'], "payment {$n}'s line is on one page");
        }

        $this->assertTheMarginsHold($pdf);
    }

    /** The text starts three quarters of an inch in, and every footer sits in the bottom margin. */
    private function assertTheMarginsHold(string $pdf): void
    {
        $places = $this->pdfTextPlaces($pdf);
        $this->assertEqualsWithDelta(54.0, min(array_column($places, 'x')), 0.5, 'the left margin');
        $footers = array_values(array_filter($places, static fn (array $place): bool => str_starts_with($place['text'], 'Page ')));
        $this->assertCount($this->pdfPageCount($pdf), $footers);

        foreach ($footers as $footer) {
            $this->assertGreaterThan(18.0, $footer['y']);
            $this->assertLessThan(68.4, $footer['y']);
        }
    }

    /** @return array<string, mixed> the rows and stored files a stored document would change */
    private function footprint(): array
    {
        $tables = ['invoices', 'credit_notes', 'customer_payments', 'applications', 'voids', 'ledger_entries', 'activity_history'];
        $print = array_combine($tables, array_map(static fn (string $table): int => DB::table($table)->count(), $tables));
        $print['sequences'] = DB::table('sequences')->orderBy('key')->pluck('next_number', 'key')->map(static fn (mixed $next): int => (int) $next)->all();
        $print['files'] = DocumentStore::store()->hashes();

        return $print;
    }
}
