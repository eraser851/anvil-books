<?php

namespace Tests\Feature\Invoicing;

use App\Contacts\Contacts;
use App\History\Action;
use App\Invoicing\Customers;
use App\Invoicing\InvoicePdfs;
use App\Invoicing\Invoices;
use App\Invoicing\StoredDocuments;
use App\Models\Contact;
use App\Models\HistoryEntry;
use App\Models\InvoiceDraft;
use App\Models\User;
use DOMXPath;
use Illuminate\Support\Facades\Gate;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\ReadsPdfText;
use Tests\Support\SendsEstimateForms;
use Tests\Support\SetsUpLarkspurInvoicing;
use Tests\Support\SnapshotsBooks;
use Tests\TestCase;

/**
 * Any contact may be marked tax-exempt (R236), through the pages: what the
 * page of a contact who is not a customer says of sales tax, the form it leads
 * to and its words, what is refused there and who sees the button; that a
 * customer's page and form say what they did; and a town hall from its
 * exemption to its estimate, the estimate's PDF and the invoice. What the
 * service does is InvoicingSetupServicesTest's.
 */
class ExemptContactsTest extends TestCase
{
    use ReadsPdfText;
    use RunsOnEngines;
    use SendsEstimateForms;
    use SetsUpLarkspurInvoicing;
    use SnapshotsBooks;

    private const NOTE = 'Municipal exemption letter, January 2027';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpLarkspurInvoicing();
        $this->travelTo('2027-02-03 12:00:00');
    }

    /** @return array<string, array{bool}> whether the contact is a vendor */
    public static function notCustomers(): array
    {
        return ['a vendor' => [true], 'neither kind' => [false]];
    }

    private function contact(bool $vendor = false): Contact
    {
        return app(Contacts::class)->create(['name' => 'Oxbrindle Town Hall', 'is_customer' => false, 'is_vendor' => $vendor, 'address' => '2 The Green', 'email' => 'clerk@town-hall.test'])->refresh();
    }

    /** The form at sales.customers.edit as a browser sends it: a box that is not ticked is not sent. @param array<string, mixed> $typed @return array<string, mixed> */
    private function shown(string $html, array $typed = []): array
    {
        $xpath = new DOMXPath($this->loadHtml($html));
        $form = [];

        foreach ($xpath->query('//main//form//input[not(@type="hidden") and (not(@type="checkbox") or @checked)]') as $input) {
            /** @var \DOMElement $input */
            $form[$input->getAttribute('name')] = $input->getAttribute('value');
        }

        foreach ($xpath->query('//main//form//textarea') as $text) {
            /** @var \DOMElement $text */
            $form[$text->getAttribute('name')] = $text->textContent;
        }

        return $typed + $form;
    }

    /** A panel's rows, its other sentences and its buttons with where each leads; null when the page has no such panel. @return array{list<string>, list<string>, array<string, string>}|null */
    private function panel(string $html, string $heading): ?array
    {
        $xpath = new DOMXPath($this->loadHtml($html));
        $panel = $xpath->query("//main//section[contains(@class, 'panel') and .//h2[normalize-space()='{$heading}']]")->item(0);

        if ($panel === null) {
            return null;
        }

        $texts = static fn (string $path): array => array_map(static fn (\DOMNode $node): string => trim((string) preg_replace('/\s+/u', ' ', $node->textContent)), iterator_to_array($xpath->query($path, $panel), false));
        $links = [];

        foreach ($xpath->query('.//a[contains(@class, "button")]', $panel) as $link) {
            /** @var \DOMElement $link */
            $this->assertSame('button secondary', $link->getAttribute('class'));
            $links[$link->textContent] = $link->getAttribute('href');
        }

        return [array_map(null, $texts('.//dl/div/dt'), $texts('.//dl/div/dd')), $texts('.//p'), $links];
    }

    // The contact's page and the form ---------------------------------------------------------------------

    #[DataProvider('notCustomers')]
    public function test_a_contact_who_is_not_a_customer_is_marked_exempt_from_their_own_page_and_back(bool $vendor): void
    {
        $contact = $this->contact($vendor);
        $change = ['Change sales tax' => route('sales.customers.edit', $contact)];
        $before = $this->everyRow();
        $html = $this->page('contacts.show', $contact);
        $this->assertSame([[['Sales tax', 'Charged']], [], $change], $this->panel($html, 'Sales tax'));
        $this->assertNull($this->panel($html, 'Invoicing'));

        foreach (['customer page', 'New invoice', 'Record a payment', 'Apply credit', 'Refund credit', 'Payment terms'] as $words) {
            $this->assertStringNotContainsString($words, (string) strstr($html, 'id="ct-sales-tax"'), 'nothing a customer has');
        }

        // The form: the Customer box unticked, and words that are true of someone who is no customer.
        $html = $this->page('sales.customers.edit', $contact);
        $this->assertSame($before, $this->everyRow(), 'opening them writes nothing');
        $xpath = new DOMXPath($this->loadHtml($html));
        $this->assertCount(1, $xpath->query('//input[@id="ct-customer" and not(@checked) and not(@disabled)]'));
        $this->assertSame($vendor ? 1 : 0, $xpath->query('//input[@id="ct-vendor" and @checked]')->length);
        $this->assertSame('The contact', $xpath->evaluate('string(//main//form/@aria-label)'));
        $this->assertPageSays($html, 'Tax-exempt: charge them no sales tax', 'Only for a customer: tick Customer above to change them. Empty: the default, net 30. 0: due on receipt.', 'Up to 200 characters, printed on every estimate and invoice to them.');
        $this->assertDoesNotMatchRegularExpression('/this customer|the customer/i', (string) $xpath->evaluate('string(//main)'));
        $this->assertSame(route('contacts.show', $contact), $xpath->evaluate('string(//main//a[normalize-space()="Cancel"]/@href)'));

        // Saved with nothing changed: nothing is written, and it leads back to the contact.
        $this->post(route('sales.customers.update', $contact), $this->shown($html))->assertRedirect(route('contacts.show', $contact));
        $this->assertSame($before, $this->everyRow());

        // Marked exempt, with the note: one history line, and they are no customer for it.
        $this->post(route('sales.customers.update', $contact), $this->shown($html, ['tax_exempt' => '1', 'tax_exempt_note' => self::NOTE]))->assertRedirect(route('contacts.show', $contact))->assertSessionHas('status', 'Saved.');
        $this->assertSame([false, $vendor, true, self::NOTE, null], [($now = $contact->fresh())->is_customer, $now->is_vendor, $now->tax_exempt, $now->tax_exempt_note, $now->terms_days]);
        $lines = HistoryEntry::query()->where('id', '>', collect($before['activity_history'])->max('id'))->get();
        $this->assertSame([[Action::CUSTOMER_CHANGED, $contact->id]], $lines->map(static fn (HistoryEntry $line): array => [$line->action, (int) $line->subject_id])->all());
        $this->assertSame([[['Sales tax', 'Tax-exempt']], [self::NOTE], $change], $this->panel($this->page('contacts.show', $contact), 'Sales tax'));

        // And charged again: the box unticked and the note cleared.
        $form = $this->shown($this->page('sales.customers.edit', $contact), ['tax_exempt_note' => '']);
        $this->assertSame('1', $form['tax_exempt']);
        unset($form['tax_exempt']);
        $this->post(route('sales.customers.update', $contact), $form)->assertRedirect(route('contacts.show', $contact));
        $this->assertSame([[['Sales tax', 'Charged']], [], $change], $this->panel($this->page('contacts.show', $contact), 'Sales tax'));
    }

    #[DataProvider('notCustomers')]
    public function test_what_is_refused_for_them_is_said_on_the_form_and_nothing_is_saved(bool $vendor): void
    {
        $contact = $this->contact($vendor);
        $form = $this->shown($this->page('sales.customers.edit', $contact), ['name' => 'Another name', 'tax_exempt' => '1', 'tax_exempt_note' => self::NOTE]);
        $before = $this->everyRow();

        // Terms typed: the exemption and the name sent with them are not saved either, and all that was typed is still there.
        $html = (string) $this->post(route('sales.customers.update', $contact), ['terms_days' => '15'] + $form)->assertStatus(422)->getContent();
        $this->assertStrictMarkup($html, 'terms for someone who is not a customer');
        $xpath = new DOMXPath($this->loadHtml($html));
        $said = "Another name is not marked a customer, so its payment terms can't change. Mark it a customer first.";
        $this->assertSame(['The contact wasn\'t saved.', $said, '#ct-customer', $said], [
            $xpath->evaluate('string(//div[contains(@class, "error-summary")]/strong)'), $xpath->evaluate('string(//div[contains(@class, "error-summary")]//li)'),
            $xpath->evaluate('string(//div[contains(@class, "error-summary")]//li/a/@href)'), trim((string) $xpath->evaluate('string(//*[@id="ct-kind-error"])')),
        ]);
        $this->assertEquals(['terms_days' => '15'] + $form, array_intersect_key($this->shown($html), $form));
        $this->assertSame($before, $this->everyRow());

        // A note without the exemption, in words that do not call them a customer.
        $noted = $form;
        unset($noted['tax_exempt']);
        $html = (string) $this->post(route('sales.customers.update', $contact), $noted)->assertStatus(422)->getContent();
        $this->assertPageSays($html, 'An exemption note is kept only for a contact marked tax-exempt. Tick Tax-exempt, or clear the note.');
        $this->assertSame($before, $this->everyRow());

        // Marked a customer in the same form, they may have terms, and it leads to the customer's page.
        $this->post(route('sales.customers.update', $contact), ['customer' => '1', 'terms_days' => '15'] + $form)->assertRedirect(route('sales.customer', $contact));
        $this->assertSame([true, 15, true], [($now = $contact->fresh())->is_customer, $now->terms_days, $now->tax_exempt]);
    }

    public function test_the_exemption_stays_when_the_customer_box_is_unticked_and_can_change_with_the_old_terms_there(): void
    {
        $hollis = Contact::query()->findOrFail($this->customerIds['hollis']);
        app(Customers::class)->change($hollis, ['terms_days' => 15]);
        $kept = Customers::describe($hollis->fresh());
        $this->assertTrue($kept['tax_exempt']);

        // On the contacts' own form, which has no field for it.
        $this->post(route('contacts.update', $hollis), ['name' => $hollis->name])->assertRedirect(route('contacts.show', $hollis));
        $this->assertSame([false, $kept], [$hollis->refresh()->is_customer, Customers::describe($hollis)]);
        $this->assertSame([[['Sales tax', 'Tax-exempt']], [$kept['tax_exempt_note']], ['Change sales tax' => route('sales.customers.edit', $hollis)]], $this->panel($this->page('contacts.show', $hollis), 'Sales tax'));

        // The form sends the old terms as they are, which changes no terms.
        $form = $this->shown($this->page('sales.customers.edit', $hollis), ['tax_exempt_note' => 'A new letter']);
        $this->assertSame('15', $form['terms_days']);
        $this->post(route('sales.customers.update', $hollis), $form)->assertRedirect(route('contacts.show', $hollis));
        $this->assertSame(['terms_days' => 15, 'tax_exempt' => true, 'tax_exempt_note' => 'A new letter'], Customers::describe($hollis->fresh()));
    }

    /** @return array<string, array{string}> */
    public static function gates(): array
    {
        return ['no sales' => ['manage-sales'], 'no contacts' => ['manage-contacts']];
    }

    #[DataProvider('gates')]
    public function test_without_either_gate_there_is_no_button_and_the_form_is_forbidden(string $missing): void
    {
        $contact = $this->contact();
        app(Customers::class)->change($contact, ['tax_exempt' => true, 'tax_exempt_note' => self::NOTE]);
        $before = $this->everyRow();
        Gate::before(static fn (User $user, string $ability): ?bool => $ability === $missing ? false : null);
        $this->assertSame([[['Sales tax', 'Tax-exempt']], [self::NOTE], []], $this->panel($this->page('contacts.show', $contact), 'Sales tax'));
        $this->get(route('sales.customers.edit', $contact))->assertForbidden();
        $this->post(route('sales.customers.update', $contact), ['name' => $contact->name])->assertForbidden();
        $this->assertSame($before, $this->everyRow());
    }

    public function test_a_customers_page_and_form_say_what_they_did(): void
    {
        $id = $this->customerIds['hollis'];
        $html = $this->page('contacts.show', $id);
        $this->assertNull($this->panel($html, 'Sales tax'));
        $this->assertSame([
            [['Payment terms', 'The default'], ['Sales tax', 'Tax-exempt']],
            ['Exemption certificate on file, January 2027', "Its invoices, payments and credit, with what it owes, are on Hollis Academy of Music's customer page."],
            [
                'Change terms and tax' => route('sales.customers.edit', $id), 'New invoice' => route('sales.drafts.create', ['customer' => $id]), 'Record a payment' => route('sales.payments.create', ['customer' => $id]),
                'Apply credit' => route('sales.credit.apply', ['customer' => $id]), 'Refund credit' => route('sales.refunds.create', ['customer' => $id]),
            ],
        ], $this->panel($html, 'Invoicing'));

        foreach (['the form' => $this->page('sales.customers.edit', $id), 'a new one' => $this->page('sales.customers.create')] as $which => $html) {
            foreach ([
                '<p class="help" id="ct-terms-help">Empty: the default, net 30. 0: due on receipt.</p>', '> Tax-exempt: charge this customer no sales tax</label>', 'novalidate aria-label="The customer">',
                '<p class="help" id="ct-exempt-note-help">Up to 200 characters, printed on every invoice to this customer. Their taxable lines are reported as exempt sales.</p>',
                '<a class="button secondary" href="'.($which === 'the form' ? route('sales.customer', $id) : route('sales.customers')).'">Cancel</a>',
            ] as $markup) {
                $this->assertStringContainsString($markup, $html, $which);
            }
        }

        $html = (string) $this->post(route('sales.customers.update', $id), ['name' => 'Hollis', 'customer' => '1', 'tax_exempt_note' => 'A note'])->assertStatus(422)->getContent();
        $this->assertPageSays($html, 'The customer wasn\'t saved.', 'An exemption note is kept only for a customer marked tax-exempt. Tick Tax-exempt, or clear the note.');
    }

    // To an invoice ---------------------------------------------------------------------------------------

    public function test_a_town_hall_that_bought_nothing_yet_is_estimated_and_invoiced_with_no_sales_tax(): void
    {
        $hall = $this->contact();
        $charged = $this->estimate(['contact' => (string) $hall->id]);
        $this->assertSame([false, 2000, 160, 36160], [$charged->tax_exempt, $charged->taxable_minor, $charged->tax_minor, $charged->total_minor], 'before they are marked');
        $was = $charged->fresh()->getAttributes();

        $this->post(route('sales.customers.update', $hall), $this->shown($this->page('sales.customers.edit', $hall), ['tax_exempt' => '1', 'tax_exempt_note' => self::NOTE]))->assertRedirect(route('contacts.show', $hall));
        $none = 'Sales tax: none, Oxbrindle Town Hall is tax-exempt';
        $draft = $this->draft(['contact' => (string) $hall->id]);
        $this->assertPageSays($this->page('sales.estimates.drafts.edit', $draft), $none);
        $this->post(route('sales.estimates.drafts.issue', $draft), ['version' => (string) $draft->version])->assertRedirect();
        $estimate = $draft->refresh()->issuedEstimate()->firstOrFail();
        $this->assertSame([true, self::NOTE, 80000, 36000, 0, 2000, 0, 36000], [$estimate->tax_exempt, $estimate->tax_exempt_note, $estimate->tax_rate_millionths, $estimate->subtotal_minor, $estimate->taxable_minor, $estimate->exempt_minor, $estimate->tax_minor, $estimate->total_minor]);
        $this->assertFalse($hall->fresh()->is_customer);
        $html = $this->page('sales.estimates.show', $estimate);
        $this->assertPageSays($html, $none, 'Tax-exempt. '.self::NOTE.'. Printed on the estimate.');
        $pdf = $this->pdfWords(app(StoredDocuments::class)->estimatePdf($estimate));
        $this->assertStringContainsString('Tax-exempt customer. '.self::NOTE, $pdf);
        $this->assertStringContainsString('Subtotal 360.00 Sales tax: exempt 0.00 Total $360.00', $pdf);
        $this->assertStringNotContainsString(InvoicePdfs::ESTIMATE_TAX_SENTENCE, $pdf);
        $this->assertSame($was, $charged->fresh()->getAttributes(), 'the one issued before keeps its own copy');

        // Accepted, copied whole, and issued: a customer now, exempt as they were, and the same to the cent.
        $this->post(route('sales.estimates.answer.store', $estimate), ['key' => md5('yes'), 'answer' => 'accepted', 'date' => '2027-02-03', 'note' => ''])->assertRedirect();
        $this->post(route('sales.estimates.copy.store', $estimate), ['key' => md5('copy'), 'lines' => ['1', '2']])->assertRedirect();
        $copied = InvoiceDraft::query()->sole();
        $this->assertPageSays($this->page('sales.drafts.edit', $copied), $none, 'Oxbrindle Town Hall is not a customer yet. Issuing this invoice makes them one.');
        $invoice = app(Invoices::class)->issue($copied->id);
        $same = ['contact_id', 'tax_exempt', 'tax_exempt_note', 'tax_rate_millionths', 'subtotal_minor', 'taxable_minor', 'exempt_minor', 'tax_minor', 'total_minor'];
        $this->assertSame($estimate->only($same), $invoice->only($same));
        $this->assertSame($estimate->lines()->pluck('amount_minor')->all(), $invoice->lines()->pluck('amount_minor')->all());
        $this->assertStringContainsString('Tax-exempt customer. '.self::NOTE, $this->pdfWords(app(StoredDocuments::class)->invoicePdf($invoice)));
        $this->assertSame([true, true, self::NOTE], [($now = $hall->fresh())->is_customer, $now->tax_exempt, $now->tax_exempt_note]);
        $this->assertNull($this->panel($this->page('contacts.show', $hall), 'Sales tax'), 'a customer\'s panel now');
        $this->assertSame([0, ''], $this->artisanCheck());
    }

    /** @return array{int, string} the documents' check, with what it found wrong */
    private function artisanCheck(): array
    {
        [$exit, $output] = $this->artisanRun('anvil:documents:check');

        return [$exit, $exit === 0 ? '' : $output];
    }
}
