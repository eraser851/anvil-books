<?php

namespace Tests\Feature\Checks;

use App\Expenses\ReceiptStore;
use App\Invoicing\DocumentStore;
use App\Models\Contact;
use App\Models\CreditNote;
use App\Models\Invoice;
use App\Models\LedgerLine;
use App\Models\Receipt;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\AssertsStrictMarkup;
use Tests\Support\ReadsBookPages;
use Tests\Support\ReplaysLarkspurEstimates;
use Tests\TestCase;

/**
 * The seven Larkspur books beside the approved sheets of 0.14: the checks on
 * About (BM402, and BM403 with INV-1062's stored PDF damaged in this test's
 * own folder), and Cedar Lane Properties' 73 lines (BM404, its page 2). The
 * books are replayed once, as that takes most of the time.
 */
class LarkspurChecksTest extends TestCase
{
    use AssertsStrictMarkup;
    use ReadsBookPages;
    use ReplaysLarkspurEstimates;
    use RunsOnEngines;

    /** BM404's rows, as they are drawn: entry, date, debit, credit. */
    private const PAGE_TWO = <<<'ROWS'
        J-0083 2026-08-28 850.00 -
        J-0083 2026-08-28 192.40 -
        J-0082 2026-08-26 - 198.15
        J-0077 2026-07-28 850.00 -
        J-0077 2026-07-28 174.70 -
        J-0076 2026-07-26 - 192.40
        J-0073 2026-07-08 - 174.70
        J-0067 2026-06-28 850.00 -
        J-0067 2026-06-28 154.90 -
        J-0062 2026-05-28 850.00 -
        J-0062 2026-05-28 166.25 -
        J-0061 2026-05-26 - 154.90
        J-0057 2026-04-28 850.00 -
        J-0057 2026-04-28 188.60 -
        J-0056 2026-04-26 - 166.25
        J-0046 2026-03-25 - 188.60
        J-0035 2026-03-02 850.00 -
        J-0035 2026-03-02 205.35 -
        J-0028 2026-02-25 - 205.35
        J-0018 2026-02-02 850.00 -
        J-0018 2026-02-02 214.80 -
        J-0013 2026-01-27 - 214.80
        J-0001 2026-01-02 850.00 -
        ROWS;

    public function test_the_books_beside_the_three_sheets(): void
    {
        $this->replayLarkspurEstimates();
        // About's link to the source is the one address of another site.
        config(['anvil.source.url' => null, 'anvil.source.version_url' => null]);

        $this->travelTo('2028-03-30 17:00:00');
        $this->post(route('ledger.check'))->assertRedirect();
        $this->post(route('documents.check'))->assertRedirect();
        $this->sheetBm402($this->read(route('about.show')));

        $this->travelTo('2028-03-31 17:00:00');
        $this->sheetBm403();
        $this->severalFiles();
        $this->sheetBm404();
    }

    private function read(string $address): string
    {
        $html = (string) $this->get($address)->assertOk()->getContent();
        $this->assertStrictMarkup($html, $address);

        return $html;
    }

    private function sheetBm402(string $html): void
    {
        $this->assertPageSays($html,
            'The stored documents and files were checked. Nothing is wrong.',
            'Stored documents and files Last check March 30, 2028 Result Passed Invoices and credit notes issued 23 and 1 Estimates 7 Attached files 3 Bills, their payments and vendor credits 32',
            'Ledger Last check March 30, 2028 Result Passed Entries checked 259: OB-0001 and J-0001 to J-0258 The whole ledger Debits 248,347.57 = credits 248,347.57',
        );
    }

    private function sheetBm403(): void
    {
        $invoice = Invoice::query()->where('number', 'INV-1062')->sole();
        $file = DocumentStore::store()->path((string) $invoice->pdf_sha256);
        $whole = (string) file_get_contents($file);
        file_put_contents($file, $whole.'x');

        $this->post(route('documents.check'))->assertRedirect();
        $html = $this->read(route('about.show'));
        $this->assertPageSays($html,
            'The check of stored documents and files found a problem. Nothing was changed.',
            'Last check March 31, 2028 Result Found a problem Invoices and credit notes issued 23 and 1 Estimates 7 Attached files 3 Bills, their payments and vendor credits 32',
            'INV-1062: its stored PDF has changed since it was issued.',
            'Keep your backups: one made before the change holds the file as it was. Restoring a whole backup also takes the books back to that day. The invoice\'s figures in the books are not affected.',
            'Ledger Last check March 30, 2028 Result Passed',
        );
        $this->assertStringContainsString('<a class="entry-no" href="'.route('sales.invoice', $invoice).'">INV-1062</a>: its stored PDF', $html);
        $this->assertSame($whole.'x', file_get_contents($file), 'nothing was put right');
        file_put_contents($file, $whole);
    }

    private function severalFiles(): void
    {
        $creditNote = CreditNote::query()->where('kind', CreditNote::KIND_CREDIT_NOTE)->sole();
        $receipt = Receipt::query()->orderBy('id')->firstOrFail();
        unlink(DocumentStore::store()->path((string) $creditNote->pdf_sha256));
        file_put_contents(ReceiptStore::store()->path($receipt->sha256), 'not what it was');

        $this->post(route('documents.check'))->assertRedirect();
        $this->assertPageSays($this->read(route('about.show')),
            'The check of stored documents and files found 2 problems.',
            "{$creditNote->number}: its stored PDF is missing.",
            "its attached file {$receipt->name} has changed since it was added.",
            'These are faults of files: the figures in the books are not affected.',
        );
    }

    private function sheetBm404(): void
    {
        $contact = Contact::query()->where('name', 'Cedar Lane Properties')->sole();
        $this->assertSame(73, LedgerLine::query()->where('contact_id', $contact->id)->count());
        $html = $this->read(route('contacts.show', ['contact' => $contact, 'page' => 2]));
        $this->assertPageSays($html, '73 lines, 50 to a page', 'Lines 51 to 73 of 73, newest first. Page 1', 'You owe On March 31, 2028 $0.00');

        $rows = $this->tableRows($html, 'Lines that name Cedar Lane Properties, page 2 of 2');
        $drawn = array_map(static function (string $row): array {
            [$number, $date, $debit, $credit] = explode(' ', trim($row));

            return [$number, date('M j, Y', (int) strtotime($date)), $debit === '-' ? '' : $debit, $credit === '-' ? '' : $credit];
        }, explode("\n", self::PAGE_TWO));
        $this->assertSame($drawn, array_map(static fn (array $row): array => [$row[0], $row[1], $row[4], $row[5]], $rows));
        $this->assertSame(['6010 Workshop rent', 'Paid from checking, August'], [$rows[0][2], $rows[0][3]]);

        $first = $this->read(route('contacts.show', $contact));
        $this->assertCount(50, $this->tableRows($first, 'Lines that name Cedar Lane Properties, page 1 of 2'));
        $this->assertPageSays($first, 'Lines 1 to 50 of 73, newest first. Page 2');
    }
}
