<?php

namespace Tests\Feature\Invoicing;

use Anvil\Platform\SettingsStore;
use App\Estimates\EstimateDrafts;
use App\Estimates\Estimates;
use App\Invoicing\CarriedIn;
use App\Invoicing\CopyMessage;
use App\Invoicing\CreditNotes;
use App\Invoicing\CustomerPayments;
use App\Invoicing\DocumentVoids;
use App\Invoicing\InvoiceDrafts;
use App\Invoicing\InvoicePdfs;
use App\Invoicing\Invoices;
use App\Invoicing\InvoicingSettings;
use App\Invoicing\PaymentReceipts;
use App\Invoicing\Statements;
use App\Invoicing\StoredDocuments;
use App\Models\CreditNote;
use App\Models\Estimate;
use App\Models\Invoice;
use App\Models\Schedule;
use App\Recurring\DueDates;
use App\Recurring\Schedules;
use Carbon\CarbonImmutable;
use DOMXPath;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\AssertsStrictMarkup;
use Tests\Support\ReadsPdfText;
use Tests\Support\SetsUpLarkspurInvoicing;
use Tests\TestCase;

/**
 * The business's phone and email on its documents, and how to pay on a statement (the plan for
 * 0.14, order step 4; the approved BM398 to BM401 sheets): each invoice, credit note and estimate
 * keeps what there was when it was issued, a statement and a preview use today's, a receipt has
 * neither, and an empty one prints nothing at all.
 */
class SellerContactTest extends TestCase
{
    use AssertsStrictMarkup;
    use ReadsPdfText;
    use RunsOnEngines;
    use SetsUpLarkspurInvoicing;

    private const PHONE = '(555) 555-0142';

    private const EMAIL = 'office@example.com';

    private const COPIES = ['seller_phone', 'seller_email'];

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpLarkspurInvoicing(withCarriedIn: true);
        $this->travelTo('2027-03-05 12:00:00');
    }

    private function contact(?string $phone, ?string $email): void
    {
        (new SettingsStore)->updateBusiness('Larkspur Piano Service', "14 Larkspur Lane\nBrindlewick", ['phone' => $phone, 'email' => $email]);
    }

    private function invoice(): Invoice
    {
        return app(Invoices::class)->issue(app(InvoiceDrafts::class)->create(['contact_id' => $this->customerIds['pinecrest'], 'lines' => [['item_id' => $this->itemIds['tuning'], 'quantity' => '2']]]));
    }

    private function creditNote(Invoice $invoice, string $key): CreditNote
    {
        return app(CreditNotes::class)->issue($invoice, ['credit_date' => '2027-03-05', 'reason' => 'One was not done', 'lines' => [['description' => 'Piano tuning', 'quantity' => '1', 'unit_price_minor' => 16500, 'account_id' => $this->accountId('4010'), 'taxable' => false]]], md5($key));
    }

    private function estimate(?int $replaces = null): Estimate
    {
        return app(Estimates::class)->issue(app(EstimateDrafts::class)->create(['contact_id' => $this->customerIds['pinecrest'], 'estimate_date' => '2027-03-05', 'replaces_estimate_id' => $replaces, 'lines' => [['item_id' => $this->itemIds['tuning'], 'quantity' => '2']]]));
    }

    private function statement(): string
    {
        return app(InvoicePdfs::class)->statement(app(Statements::class)->for($this->customerIds['pinecrest'], '2027-02-01', '2027-03-31'), CarbonImmutable::parse('2027-03-31 12:00:00', 'UTC'));
    }

    /** @return array{string|null, string|null} */
    private function kept(Invoice|CreditNote|Estimate $document): array
    {
        return array_values((array) DB::table($document->getTable())->where('id', $document->id)->first(self::COPIES));
    }

    public function test_each_kind_keeps_its_own_copy_and_prints_from_it_and_a_later_change_reaches_none(): void
    {
        $this->contact(self::PHONE, self::EMAIL);
        $documents = [$invoice = $this->invoice(), $this->creditNote($invoice, 'first'), $this->estimate()];
        $read = fn (): array => [app(StoredDocuments::class)->invoicePdf($documents[0]), app(StoredDocuments::class)->creditNotePdf($documents[1]), app(StoredDocuments::class)->estimatePdf($documents[2])];
        $pdfs = $read();
        $messages = [app(CopyMessage::class)->forInvoice($documents[0]), app(CopyMessage::class)->forEstimate($documents[2])];

        foreach ($documents as $index => $document) {
            $this->assertSame([self::PHONE, self::EMAIL], $this->kept($document));
            $this->assertStringContainsString('14 Larkspur Lane Brindlewick '.self::PHONE.' '.self::EMAIL.' ', $this->pdfWords($pdfs[$index]), 'under the address, the phone first');
        }

        foreach ($messages as $message) {
            $this->assertStringNotContainsString(self::PHONE, $message['text']);
            $this->assertStringNotContainsString(self::EMAIL, $message['text']);
        }

        $this->contact('555-0199', null);

        foreach ($documents as $document) {
            $this->assertSame([self::PHONE, self::EMAIL], $this->kept($document));
        }

        $this->assertSame($pdfs, $read());

        foreach ([route('sales.invoice.pdf', $documents[0]), route('sales.credit-note.pdf', $documents[1]), route('sales.estimates.pdf', $documents[2])] as $index => $url) {
            $this->assertSame($pdfs[$index], $this->get($url)->assertOk()->getContent());
        }

        // What is issued now has today's: a credit note too, whatever its invoice has.
        foreach ([$this->invoice(), $this->creditNote($invoice, 'second'), $this->estimate()] as $document) {
            $this->assertSame(['555-0199', null], $this->kept($document));
        }
    }

    public function test_what_is_made_from_another_document_takes_todays_when_it_is_issued(): void
    {
        $this->contact(self::PHONE, self::EMAIL);
        [$invoice, $estimate] = [$this->invoice(), $this->estimate()];
        $this->contact('555-0199', 'new@example.com');

        $copy = app(DocumentVoids::class)->voidAndCopy($invoice, '2027-03-05', 'Wrong lines', md5('void'))->draft;
        $this->assertSame(['555-0199', 'new@example.com'], $this->kept(app(Invoices::class)->issue($copy)));
        $this->assertSame(['555-0199', 'new@example.com'], $this->kept($this->estimate($estimate->id)));

        $schedule = app(Schedules::class)->create(Schedule::KIND_INVOICE, ['name' => 'Monthly tuning', 'contact_id' => $this->customerIds['pinecrest'], 'every' => 1, 'unit' => 'month', 'first_date' => '2027-03-05', 'last_date' => null, 'times' => null, 'memo' => null, 'lines' => [['item_id' => $this->itemIds['tuning'], 'quantity' => '1']]]);
        app(DueDates::class)->make($schedule, '2027-03-05', 1);
        $draft = DB::table('invoice_drafts')->whereNull('issued_invoice_id')->orderByDesc('id')->value('id');
        $this->assertSame(['555-0199', 'new@example.com'], $this->kept(app(Invoices::class)->issue((int) $draft)));

        // One carried in keeps a copy beside the name and the address, though it has no PDF.
        $carried = app(CarriedIn::class)->invoice(['contact_id' => $this->customerIds['pinecrest'], 'old_number' => 'OLD-9', 'issue_date' => '2026-12-31', 'due_date' => '2027-01-30', 'amount_minor' => 5000]);
        $credit = app(CarriedIn::class)->credit(['contact_id' => $this->customerIds['pinecrest'], 'credit_date' => '2026-12-31', 'amount_minor' => 1000, 'note' => null], md5('carried'));
        $this->assertSame([['555-0199', 'new@example.com'], ['555-0199', 'new@example.com']], [$this->kept($carried), $this->kept($credit)]);

        // The first two are as they were.
        $this->assertSame([[self::PHONE, self::EMAIL], [self::PHONE, self::EMAIL]], [$this->kept($invoice), $this->kept($estimate)]);
    }

    public function test_an_empty_one_prints_nothing_and_leaves_no_gap(): void
    {
        $where = function (string $pdf, string $text): ?float {
            foreach ($this->pdfTextPlaces($pdf) as $place) {
                if (str_contains($place['text'], $text)) {
                    return $place['y'];
                }
            }

            return null;
        };
        $made = [];

        foreach (['neither' => [null, null], 'phone' => [self::PHONE, null], 'email' => [null, self::EMAIL], 'both' => [self::PHONE, self::EMAIL]] as $name => [$phone, $email]) {
            $this->contact($phone, $email);
            $made[$name] = $pdf = app(StoredDocuments::class)->invoicePdf($this->invoice());
            $this->assertSame([$phone !== null, $email !== null], [str_contains($this->pdfWords($pdf), self::PHONE), str_contains($this->pdfWords($pdf), self::EMAIL)], $name);
        }

        $this->assertSame($where($made['phone'], self::PHONE), $where($made['email'], self::EMAIL), 'an email alone stands where a phone alone does');
        $under = static fn (string $name): float => (float) $where($made[$name], 'BILL TO');
        $this->assertEqualsWithDelta($under('neither') - $under('phone'), $under('phone') - $under('both'), 0.01, 'each moves what follows down by its own line');
        $this->assertSame($under('phone'), $under('email'));
    }

    public function test_the_longest_values_stay_inside_the_margins_and_beside_the_title(): void
    {
        $this->contact(str_repeat('W', 40), str_repeat('w', 243).'@example.com');
        $invoice = $this->invoice();

        foreach ([
            $invoice->number => app(StoredDocuments::class)->invoicePdf($invoice),
            'Credit note' => app(StoredDocuments::class)->creditNotePdf($this->creditNote($invoice, 'long')),
            'Estimate' => app(StoredDocuments::class)->estimatePdf($this->estimate()),
            'February 1, 2027 to March 31, 2027' => $this->statement(),
        ] as $title => $pdf) {
            $this->assertStringContainsString('@example.com', (string) preg_replace('/\s/', '', $this->pdfText($pdf)));
            $top = array_values(array_filter($this->pdfTextPlaces($pdf), static fn (array $place): bool => str_contains($place['text'], $title)));
            $this->assertNotSame([], $top, "{$title} is on one line");

            foreach ($this->pdfTextPlaces($pdf) as $place) {
                $this->assertGreaterThan(40, $place['x'], $place['text']);
                $this->assertLessThan(612 - 40, $place['x'], $place['text']);
            }
        }
    }

    public function test_a_statement_uses_todays_details_and_says_how_to_pay_above_the_brackets(): void
    {
        $note = (string) app(InvoicingSettings::class)->note();
        $this->assertNotSame('', $note);
        $this->contact(self::PHONE, self::EMAIL);
        $words = $this->pdfWords($this->statement());
        $this->assertStringContainsString('Brindlewick '.self::PHONE.' '.self::EMAIL.' ', $words);
        $this->assertStringContainsString("{$note} A balance in brackets is credit held for you.", $words);

        app(InvoicingSettings::class)->change(['note' => "Checks to Larkspur Piano Service.\nBank transfer: ask us."]);
        $this->contact('555-0199', null);
        $words = $this->pdfWords($this->statement());
        $this->assertStringContainsString('Brindlewick 555-0199 Statement', $words);
        $this->assertStringContainsString('Checks to Larkspur Piano Service. Bank transfer: ask us. A balance in brackets', $words);

        app(InvoicingSettings::class)->change(['note' => null]);
        $words = $this->pdfWords($this->statement());
        $this->assertStringNotContainsString('Checks to', $words);
        $this->assertStringContainsString('A balance in brackets is credit held for you.', $words);
    }

    public function test_a_preview_uses_todays_and_a_receipt_has_neither(): void
    {
        $this->contact(self::PHONE, self::EMAIL);
        $draft = app(InvoiceDrafts::class)->create(['contact_id' => $this->customerIds['pinecrest'], 'lines' => [['item_id' => $this->itemIds['tuning'], 'quantity' => '1']]]);
        $this->assertStringContainsString(self::PHONE.' '.self::EMAIL, $this->pdfWords((string) $this->get(route('sales.drafts.preview', $draft))->assertOk()->getContent()));

        $payment = app(CustomerPayments::class)->record(['contact_id' => $this->customerIds['pinecrest'], 'payment_date' => '2027-03-05', 'amount_minor' => 5000, 'method' => 'cash', 'reference' => null, 'account_id' => $this->accountId('1010'), 'applications' => [], 'keep_credit' => true], md5('payment'));
        $words = $this->pdfWords(app(InvoicePdfs::class)->receipt(app(PaymentReceipts::class)->for($payment->id), CarbonImmutable::parse('2027-03-05 12:00:00', 'UTC')));
        $this->assertStringContainsString('14 Larkspur Lane', $words);
        $this->assertStringNotContainsString(self::PHONE, $words);
        $this->assertStringNotContainsString(self::EMAIL, $words);
    }

    public function test_the_settings_page_says_where_the_note_goes(): void
    {
        $html = (string) $this->get(route('invoicing-settings.edit'))->assertOk()->getContent();
        $this->assertStrictMarkup($html);
        $help = (new DOMXPath($this->loadHtml($html)))->query('//*[@id="s-note-help"]')->item(0);
        $this->assertSame('This is where to say how to pay you. Each new invoice starts with it and it can be changed on the draft. Statements print it too.', trim($help->textContent));
    }
}
