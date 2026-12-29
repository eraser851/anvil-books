<?php

namespace Tests\Feature\Invoicing;

use App\Invoicing\InvoiceDrafts;
use App\Invoicing\InvoicingSettings;
use App\Invoicing\SalesTaxRates;
use App\Ledger\Lock;
use App\Models\Contact;
use App\Models\CreditNote;
use App\Models\Invoice;
use App\Models\InvoiceDraft;
use App\Models\Item;
use App\Models\SalesTaxRate;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\AssertsStrictMarkup;
use Tests\Support\ReadsBookPages;
use Tests\Support\SetsUpLarkspurInvoicing;
use Tests\TestCase;

/**
 * The Sales forms on the invoicing fixture's start (February 1, 2027, the
 * carried-in items entered): an invoice from a new draft to issued, and every
 * way the draft page refuses; Settings › Invoicing and the carried-in items;
 * the customer, item and sales tax rate forms. Each form keeps what was typed
 * when it refuses, and says every reason at once, each tied to its field.
 */
class SalesFormsTest extends TestCase
{
    use AssertsStrictMarkup;
    use ReadsBookPages;
    use RunsOnEngines;
    use SetsUpLarkspurInvoicing;

    private function on(string $day): void
    {
        $this->travelTo(CarbonImmutable::parse("{$day} 12:00:00", 'UTC'));
    }

    /**
     * A new-invoice form as the page sends it: the Westbrook choir, one line of
     * two tunings, and one line of key bushings (taxable).
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function draftForm(array $overrides = []): array
    {
        return array_replace([
            'form_key' => (string) Str::uuid(),
            'customer' => (string) $this->customerIds['westbrook'],
            'issue_date' => '2027-02-03',
            'terms' => '', 'terms_shown' => '', 'due_date' => '', 'due_shown' => '',
            'note' => 'Thank you.', 'memo' => '',
            'lines' => [
                1 => ['item' => (string) $this->itemIds['tuning'], 'shown_item' => (string) $this->itemIds['tuning'], 'description' => 'Piano tuning', 'quantity' => '2', 'unit_price' => '165.00', 'account' => (string) $this->accountId('4010')],
                2 => ['item' => '', 'shown_item' => '', 'description' => 'Key bushings', 'quantity' => '3', 'unit_price' => '12.45', 'account' => (string) $this->accountId('4030'), 'taxable' => '1'],
            ],
            'action' => 'save',
        ], $overrides);
    }

    public function test_an_invoice_goes_from_a_new_draft_to_issued_once(): void
    {
        $this->setUpLarkspurInvoicing(withCarriedIn: true);
        $this->on('2027-02-03');

        $page = (string) $this->get(route('sales.drafts.create'))->assertOk()->getContent();
        $this->assertStrictMarkup($page, 'new invoice');
        $this->assertStringContainsString('value="2027-02-03"', $page, 'dated today');

        $form = $this->draftForm();
        $response = $this->post(route('sales.drafts.store'), $form);
        $draft = InvoiceDraft::query()->sole();
        $response->assertRedirect(route('sales.drafts.edit', $draft));
        $html = (string) $this->get(route('sales.drafts.edit', $draft))->assertOk()->getContent();
        $this->assertStrictMarkup($html, 'draft');
        $this->assertPageSays($html, 'The draft is saved.', 'Subtotal 367.35', 'Sales tax 8% on $37.35 2.99', 'Total 370.34');

        // The same form sent again makes no second draft.
        $this->post(route('sales.drafts.store'), $form)->assertRedirect(route('sales.drafts.edit', $draft));
        $this->assertSame(1, InvoiceDraft::query()->count());

        // Listed as a draft, with no number.
        $list = (string) $this->get(route('sales'))->assertOk()->getContent();
        $this->assertSame(['Draft, Westbrook Community Choir', 'Westbrook Community Choir', 'Feb 3, 2027', 'Mar 5, 2027', '370.34', 'Not issued', 'Draft'], $this->tableRows($list, 'Invoices, newest first')[0]);

        // Issue asks first, naming the number it will take.
        $this->post(route('sales.drafts.update', $draft), ['action' => 'issue', 'version' => (string) $draft->version] + $this->draftForm(['form_key' => $draft->form_key]))
            ->assertRedirect(route('sales.drafts.confirm', $draft));
        $confirm = (string) $this->get(route('sales.drafts.confirm', $draft->refresh()))->assertOk()->getContent();
        $this->assertPageSays($confirm, 'Issue as INV-1045');

        $response = $this->post(route('sales.drafts.issue', $draft), ['version' => (string) $draft->version]);
        $invoice = Invoice::query()->where('number', 'INV-1045')->sole();
        $response->assertRedirect(route('sales.invoice', $invoice));
        $issued = (string) $this->get(route('sales.invoice', $invoice))->assertOk()->getContent();
        $this->assertPageSays($issued, 'Issued as INV-1045.', 'posted it on February 3, 2027, and its PDF is stored.', 'Total 370.34', 'Nothing paid, credited or written off yet.');

        // A second Issue returns the first invoice and uses no number.
        $this->post(route('sales.drafts.issue', $draft), ['version' => (string) $draft->version])->assertRedirect(route('sales.invoice', $invoice));
        $again = (string) $this->get(route('sales.invoice', $invoice))->getContent();
        $this->assertPageSays($again, 'This draft was issued already, as INV-1045. Nothing new was issued and no number was used');
        $this->assertSame(1, Invoice::query()->where('kind', 'invoice')->count());
        $this->get(route('sales.drafts.edit', $draft))->assertRedirect(route('sales.invoice', $invoice));
    }

    public function test_a_form_key_the_app_would_not_make_is_replaced_and_an_upper_case_key_finds_its_draft(): void
    {
        $this->setUpLarkspurInvoicing();
        $this->on('2027-02-03');

        // Refused by MariaDB's uuid column; a version 1 UUID. Each makes a draft, under a key of the app's own.
        foreach (['0123abcd-0123-8123-0123-0123456789ab', '6ba7b810-9dad-11d1-80b4-00c04fd430c8'] as $index => $bad) {
            $this->post(route('sales.drafts.store'), $this->draftForm(['form_key' => $bad]))->assertRedirect();
            $this->flushSession();
            $kept = (string) InvoiceDraft::query()->orderByDesc('id')->value('form_key');
            $this->assertSame($index + 1, InvoiceDraft::query()->count());
            $this->assertNotSame($bad, $kept);
            $this->assertTrue(Str::isUuid($kept, 4), $kept);
        }

        $key = 'abcdef01-2345-4678-9abc-def012345678';

        foreach ([$key, strtoupper($key), $key] as $sent) {
            $this->post(route('sales.drafts.store'), $this->draftForm(['form_key' => $sent]))->assertRedirect();
            $this->flushSession();
        }

        $this->assertSame(1, InvoiceDraft::query()->where('form_key', $key)->count());
        $this->assertSame(3, InvoiceDraft::query()->count(), 'one draft for the three');
    }

    public function test_lines_are_added_and_removed_without_a_script_and_the_preview_is_a_pdf(): void
    {
        $this->setUpLarkspurInvoicing(withCarriedIn: true);
        $this->on('2027-02-03');

        $this->post(route('sales.drafts.store'), $this->draftForm(['action' => 'add']));
        $draft = InvoiceDraft::query()->sole();
        $html = (string) $this->followingRedirects()->get(route('sales.drafts.edit', ['draft' => $draft, 'blank' => 1]))->getContent();
        $this->assertStringContainsString('name="lines[3][description]"', $html, 'a third, empty line');

        $form = $this->draftForm(['form_key' => $draft->form_key, 'version' => (string) $draft->version, 'remove' => '1']);
        unset($form['action']);
        $this->post(route('sales.drafts.update', $draft), $form)->assertRedirect();
        $this->assertSame(['Key bushings'], array_column(app(InvoiceDrafts::class)->view($draft->refresh())->lines, 'description'));

        $preview = $this->post(route('sales.drafts.update', $draft), ['action' => 'preview', 'version' => (string) $draft->version] + $this->draftForm(['form_key' => $draft->form_key]));
        $preview->assertRedirect(route('sales.drafts.preview', $draft));
        $pdf = $this->get(route('sales.drafts.preview', $draft))->assertOk();
        $this->assertSame('application/pdf', $pdf->headers->get('Content-Type'));
        $this->assertStringStartsWith('%PDF', (string) $pdf->getContent());

        $this->post(route('sales.drafts.update', $draft), ['action' => 'discard', 'version' => (string) $draft->refresh()->version])->assertRedirect(route('sales'));
        $this->assertSame(0, InvoiceDraft::query()->count());
    }

    public function test_a_draft_keeps_what_was_typed_and_says_every_reason_it_was_not_saved(): void
    {
        $this->setUpLarkspurInvoicing(withCarriedIn: true);
        $this->on('2027-02-03');

        $form = $this->draftForm(['issue_date' => '2027-02-31', 'terms' => 'soon']);
        $form['lines'][2]['unit_price'] = '12.4.5';
        $html = (string) $this->post(route('sales.drafts.store'), $form)->assertStatus(422)->getContent();

        $this->assertPageSays($html, 'This draft wasn\'t saved.', 'Enter the issue date as a whole date', 'Payment terms are a whole number', 'Line 2\'s unit price can\'t be read as an amount');
        $this->assertStringContainsString('value="12.4.5"', $html, 'the typed price is kept');
        $this->assertStringContainsString('>Key bushings</textarea>', $html, 'the line is kept');
        $this->assertMatchesRegularExpression('~id="d2-price"[^>]*aria-invalid="true"~', $html);
        $this->assertSame(0, InvoiceDraft::query()->count());
    }

    public function test_issuing_is_refused_with_the_pages_words_and_no_number_is_used(): void
    {
        $this->setUpLarkspurInvoicing(withCarriedIn: true);
        $this->on('2027-02-03');

        // No lines.
        $this->post(route('sales.drafts.store'), $this->draftForm(['lines' => [1 => ['item' => '', 'shown_item' => '', 'description' => '', 'quantity' => '', 'unit_price' => '', 'account' => '']]]));
        $empty = InvoiceDraft::query()->sole();
        $html = (string) $this->post(route('sales.drafts.update', $empty), ['action' => 'issue', 'version' => (string) $empty->version, 'form_key' => $empty->form_key, 'customer' => (string) $this->customerIds['westbrook'], 'issue_date' => '2027-02-03'])->assertStatus(422)->getContent();
        $this->assertPageSays($html, 'This invoice wasn\'t issued.', 'The invoice has no lines. Add at least one.', 'The draft is saved.');

        // A total of $0.00.
        $form = $this->draftForm();
        $form['lines'][2] = ['item' => '', 'shown_item' => '', 'description' => 'Goodwill', 'quantity' => '1', 'unit_price' => '-367.35', 'account' => (string) $this->accountId('4010')];
        $form['lines'][1]['quantity'] = '2';
        $form['lines'][1]['unit_price'] = '165.00';
        $form['lines'][3] = ['item' => '', 'shown_item' => '', 'description' => 'Bushings', 'quantity' => '3', 'unit_price' => '12.45', 'account' => (string) $this->accountId('4010')];
        $html = (string) $this->post(route('sales.drafts.store'), ['action' => 'issue'] + $form)->assertStatus(422)->getContent();
        $this->assertPageSays($html, 'The total is $0.00. An invoice must be for more than $0.00: change or remove the "Goodwill" line, or discard the draft.', 'This line takes the total to $0.00.');

        // In closed books.
        $this->on('2027-03-12');
        app(Lock::class)->close('2027-02-28');
        $html = (string) $this->post(route('sales.drafts.store'), ['action' => 'issue'] + $this->draftForm(['issue_date' => '2027-02-20']))->assertStatus(422)->getContent();
        $this->assertPageSays($html, 'The books are closed through February 28, 2027, so an invoice can\'t be dated February 20, 2027. Date it after February 28, 2027.', 'No number was used: INV-1045 is still the next.');
        $this->assertSame(0, Invoice::query()->where('kind', 'invoice')->count());
    }

    public function test_a_taxable_line_with_no_rate_in_force_says_where_to_add_one(): void
    {
        $this->setUpLarkspurInvoicing(withCarriedIn: true);
        $this->on('2027-02-03');
        app(SalesTaxRates::class)->change(SalesTaxRate::query()->sole(), ['starts_on' => '2027-06-01']);

        $html = (string) $this->post(route('sales.drafts.store'), ['action' => 'issue'] + $this->draftForm())->assertStatus(422)->getContent();
        $this->assertPageSays($html, 'Line 2 is taxable, and no sales tax rate is in force on February 3, 2027. Add the rate under Sales, Sales tax, or untick Taxable on line 2.', 'No sales tax rate is in force on this date.');
    }

    public function test_a_draft_changed_in_another_tab_is_not_overwritten(): void
    {
        $this->setUpLarkspurInvoicing(withCarriedIn: true);
        $this->on('2027-02-03');
        $this->post(route('sales.drafts.store'), $this->draftForm());
        $draft = InvoiceDraft::query()->sole();
        $stale = (string) $draft->version;

        $this->post(route('sales.drafts.update', $draft), $this->draftForm(['form_key' => $draft->form_key, 'version' => $stale, 'memo' => 'First tab']))->assertRedirect();
        $html = (string) $this->post(route('sales.drafts.update', $draft), $this->draftForm(['form_key' => $draft->form_key, 'version' => $stale, 'memo' => 'Second tab']))->assertStatus(409)->getContent();

        $this->assertPageSays($html, 'This draft was changed in another tab or window');
        $this->assertSame('First tab', $draft->refresh()->memo);
    }

    public function test_settings_save_terms_note_and_numbers_and_refuse_a_number_moving_back(): void
    {
        $this->setUpLarkspurInvoicing(withCarriedIn: true);

        $html = (string) $this->get(route('invoicing-settings.edit'))->assertOk()->getContent();
        $this->assertStrictMarkup($html, 'settings');
        $this->assertStringContainsString('value="1045"', $html);
        $this->assertPageSays($html, 'February 1, 2027', 'Fixed: documents exist, so the start date can\'t change.');

        $this->post(route('invoicing-settings.update'), ['terms_days' => '14', 'note' => 'Thanks!', 'invoice_next' => '1100', 'credit_next' => '1', 'carried_in_next' => '2'])
            ->assertRedirect(route('invoicing-settings.edit'));
        $this->assertStringContainsString('value="1100"', (string) $this->get(route('invoicing-settings.edit'))->getContent());

        // Issue INV-1100, then try to move the number back: refused, with the date it was given, and nothing kept.
        $this->on('2027-02-03');
        $this->post(route('sales.drafts.store'), $this->draftForm());
        $draft = InvoiceDraft::query()->sole();
        $this->post(route('sales.drafts.issue', $draft), ['version' => (string) $draft->version]);

        $html = (string) $this->post(route('invoicing-settings.update'), ['terms_days' => '45', 'note' => 'Thanks!', 'invoice_next' => '1050', 'credit_next' => '1', 'carried_in_next' => '2'])->assertStatus(422)->getContent();
        $this->assertPageSays($html, 'The settings weren\'t saved.', 'Invoice numbers are given once and never again: INV-1100 was given on February 3, 2027, so the next number can be 1101 or higher.', 'INV-1100 has been given. The next number can be 1101 or higher.');
        $this->assertStringContainsString('value="45"', $html, 'what was typed is kept');
        $this->assertSame(14, app(InvoicingSettings::class)->termsDays(), 'nothing was kept');

        $html = (string) $this->post(route('invoicing-settings.update'), ['terms_days' => '400', 'note' => '', 'invoice_next' => 'next', 'credit_next' => '1', 'carried_in_next' => '2'])->assertStatus(422)->getContent();
        $this->assertPageSays($html, 'Next invoice number: give a whole number');
        $this->assertMatchesRegularExpression('~id="s-terms"[^>]*aria-invalid="true"~', $html);
    }

    public function test_before_a_start_date_every_sales_page_leads_to_setting_it(): void
    {
        $this->signInTheInvoicingOwner();
        $this->writeTheLarkspurLedger();
        $this->on('2027-02-01');

        foreach (['sales', 'sales.customers', 'sales.items', 'sales.tax'] as $name) {
            $html = (string) $this->get(route($name))->assertOk()->getContent();
            $this->assertPageSays($html, 'Invoicing has no start date yet. Nothing can be issued or carried in until it is set: set it in Settings, Invoicing.');
            $this->assertStringContainsString('href="'.route('invoicing-settings.edit').'"', $html, "{$name} links to the setting");
        }

        $empty = (string) $this->get(route('sales'))->getContent();
        $this->assertPageSays($empty, 'No invoices yet');

        $settings = (string) $this->get(route('invoicing-settings.edit'))->assertOk()->getContent();
        $this->assertStringContainsString('value="'.app(Lock::class)->booksStart().'"', $settings, 'offered as the books\' start date');
        $this->assertPageSays($settings, 'Set the invoicing start date to begin.');

        $carry = (string) $this->get(route('invoicing-settings.carry-in'))->assertOk()->getContent();
        $this->assertPageSays($carry, 'Invoicing has no start date yet.');

        $this->post(route('invoicing-settings.update'), ['terms_days' => '30', 'note' => '', 'start_date' => '2027-02-01', 'invoice_next' => '1', 'credit_next' => '1', 'carried_in_next' => '1'])->assertRedirect();
        $this->assertSame('2027-02-01', app(InvoicingSettings::class)->startDate());
        $this->assertStringNotContainsString('Invoicing has no start date yet', (string) $this->get(route('sales'))->getContent());
    }

    public function test_carried_in_items_are_entered_checked_against_receivables_and_refused_with_reasons(): void
    {
        $this->signInTheInvoicingOwner();
        $this->writeTheLarkspurLedger();
        $this->on('2027-02-01');
        $this->post(route('invoicing-settings.update'), ['terms_days' => '30', 'note' => '', 'start_date' => '2027-02-01', 'invoice_next' => '1045', 'credit_next' => '1', 'carried_in_next' => '1']);
        $westbrook = (int) Contact::query()->where('name', 'Westbrook Community Choir')->value('id');

        $first = (string) $this->get(route('invoicing-settings.carry-in'))->assertOk()->getContent();
        $this->assertStrictMarkup($first, 'carry-in');
        $this->assertPageSays($first, 'What a carried-in item is.', 'February 1, 2027');

        $key = bin2hex(random_bytes(16));
        $html = (string) $this->post(route('invoicing-settings.carry-in.store'), ['request_key' => $key, 'customer' => '', 'number' => '', 'issue_date' => '2027-02-05', 'due_date' => '2027-01-01', 'amount' => '0'])->assertStatus(422)->getContent();
        $this->assertPageSays($html, 'The invoice wasn\'t carried in.', 'Choose the customer', 'Invoicing starts on February 1, 2027: a carried-in invoice is from before it, so date it January 31, 2027 or earlier.', 'The amount still owed must be above $0.00.');
        $this->assertStringContainsString('value="2027-02-05"', $html);

        $this->post(route('invoicing-settings.carry-in.store'), ['request_key' => $key, 'customer' => (string) $westbrook, 'number' => '1041', 'issue_date' => '2026-12-31', 'due_date' => '2027-01-30', 'amount' => '660.00'])
            ->assertRedirect(route('invoicing-settings.carry-in'));
        $html = (string) $this->get(route('invoicing-settings.carry-in'))->getContent();
        $this->assertPageSays($html, 'Invoice 1041 is carried in for Westbrook Community Choir.');
        $this->assertSame([['1041', 'Westbrook Community Choir', 'Dec 31, 2026', 'Jan 30, 2027', '660.00']], $this->tableRows($html, 'Carried-in invoices'));
        $check = $this->tableRows($html, 'Carried-in items against receivables by customer');
        $this->assertContains(['Westbrook Community Choir', '660.00', '660.00', '0.00', 'Matches'], $check);

        // A credit, entered once however often its form is sent.
        $creditKey = bin2hex(random_bytes(16));
        $credit = ['request_key' => $creditKey, 'kind' => 'credit', 'customer' => (string) $westbrook, 'number' => 'Overpaid in December', 'issue_date' => '2027-01-15', 'due_date' => '', 'amount' => '20.00'];
        $this->post(route('invoicing-settings.carry-in.store'), $credit)->assertRedirect();
        $this->post(route('invoicing-settings.carry-in.store'), $credit)->assertRedirect();
        $this->assertSame(1, CreditNote::query()->where('kind', 'carried_in')->count());
        $html = (string) $this->get(route('invoicing-settings.carry-in'))->getContent();
        $this->assertContains(['Westbrook Community Choir', '640.00', '660.00', '20.00', 'Differs'], $this->tableRows($html, 'Carried-in items against receivables by customer'));
        $this->assertPageSays($html, 'Carried-in items don\'t yet match receivables.');
    }

    public function test_a_customer_is_added_and_changed_with_its_terms_and_exemption_saved_together(): void
    {
        $this->setUpLarkspurInvoicing(withCarriedIn: true);

        $this->assertStrictMarkup((string) $this->get(route('sales.customers.create'))->assertOk()->getContent(), 'customer form');
        $this->post(route('sales.customers.store'), ['name' => 'Elmwood School', 'customer' => '1', 'email' => 'office@elmwood.example', 'address' => '4 Elm Row', 'terms_days' => '15', 'tax_exempt' => '1', 'tax_exempt_note' => 'Certificate 22'])
            ->assertRedirect();
        $contact = Contact::query()->where('name', 'Elmwood School')->sole();
        $this->assertSame([15, true, 'Certificate 22'], [(int) $contact->terms_days, (bool) $contact->tax_exempt, $contact->tax_exempt_note]);

        // Every reason at once, from both parts of the form, and nothing kept.
        $html = (string) $this->post(route('sales.customers.update', $contact), ['name' => '', 'customer' => '1', 'terms_days' => '15', 'tax_exempt_note' => 'Still here'])->assertStatus(422)->getContent();
        $this->assertPageSays($html, 'The customer wasn\'t saved.', 'An exemption note is kept only for a customer marked tax-exempt.');
        $this->assertMatchesRegularExpression('~id="ct-name"[^>]*aria-invalid="true"~', $html);
        $this->assertSame('Elmwood School', $contact->refresh()->name);
        $this->assertTrue((bool) $contact->tax_exempt);

        $html = (string) $this->post(route('sales.customers.update', $contact), ['name' => 'Elmwood School', 'customer' => '1', 'terms_days' => 'a week'])->assertStatus(422)->getContent();
        $this->assertMatchesRegularExpression('~id="ct-terms"[^>]*aria-invalid="true"~', $html);
        $this->assertStringContainsString('value="a week"', $html);
    }

    public function test_an_item_is_added_changed_retired_and_brought_back(): void
    {
        $this->setUpLarkspurInvoicing(withCarriedIn: true);

        $html = (string) $this->post(route('sales.items.store'), ['name' => '', 'unit_price' => '1.2.3', 'account' => ''])->assertStatus(422)->getContent();
        $this->assertPageSays($html, 'The item wasn\'t saved.', 'The unit price can\'t be read as an amount');
        $html = (string) $this->post(route('sales.items.store'), ['name' => '', 'unit_price' => '', 'account' => ''])->assertStatus(422)->getContent();
        $this->assertPageSays($html, 'Give the item a name.');
        $this->assertMatchesRegularExpression('~id="it-account"[^>]*aria-invalid="true"~', $html);

        $this->post(route('sales.items.store'), ['name' => 'Humidity kit', 'unit_price' => '120', 'description' => 'Installed', 'account' => (string) $this->accountId('4030'), 'taxable' => '1'])->assertRedirect(route('sales.items'));
        $item = Item::query()->where('name', 'Humidity kit')->sole();
        $this->assertSame([12000, true], [(int) $item->unit_price_minor, (bool) $item->taxable]);

        $this->post(route('sales.items.retire', $item))->assertRedirect(route('sales.items.edit', $item));
        $this->assertNotNull($item->refresh()->retired_at);
        $this->assertPageSays((string) $this->get(route('sales.items'))->getContent(), 'Humidity kit Retired');
        $this->post(route('sales.items.restore', $item));
        $this->assertNull($item->refresh()->retired_at);
    }

    public function test_a_rate_is_added_from_a_date_and_one_an_invoice_used_is_not_removed(): void
    {
        $this->setUpLarkspurInvoicing(withCarriedIn: true);

        $this->assertStrictMarkup((string) $this->get(route('sales.tax.create'))->assertOk()->getContent(), 'rate form');
        $html = (string) $this->post(route('sales.tax.store'), ['name' => 'Sales tax', 'rate' => 'eight', 'starts_on' => ''])->assertStatus(422)->getContent();
        $this->assertPageSays($html, 'The rate wasn\'t added.', 'Give the rate as a percent above 0 and below 100', 'Give the date the rate starts.');

        $this->post(route('sales.tax.store'), ['name' => 'Sales tax', 'rate' => '8.875', 'starts_on' => '2027-07-01'])->assertRedirect(route('sales.tax'));
        $this->assertSame(88750, (int) SalesTaxRate::query()->where('starts_on', '2027-07-01')->value('rate_millionths'));
        $html = (string) $this->post(route('sales.tax.store'), ['name' => 'Sales tax', 'rate' => '9', 'starts_on' => '2027-07-01'])->assertStatus(422)->getContent();
        $this->assertPageSays($html, 'Another sales tax rate starts on July 1, 2027.');

        // An invoice issued at 8%: that rate stays; the unused one goes.
        $this->on('2027-02-03');
        $this->post(route('sales.drafts.store'), $this->draftForm());
        $draft = InvoiceDraft::query()->sole();
        $this->post(route('sales.drafts.issue', $draft), ['version' => (string) $draft->version]);

        $used = SalesTaxRate::query()->where('starts_on', '<=', '2027-02-03')->orderBy('starts_on', 'desc')->firstOrFail();
        $this->post(route('sales.tax.remove', $used))->assertRedirect(route('sales.tax'));
        $this->assertPageSays((string) $this->get(route('sales.tax'))->getContent(), 'The rate wasn\'t removed.', 'An invoice dated February 3, 2027 was issued at the rate in force then');
        $this->assertNotNull($used->fresh());

        $unused = SalesTaxRate::query()->where('starts_on', '2027-07-01')->sole();
        $this->post(route('sales.tax.remove', $unused))->assertRedirect(route('sales.tax'));
        $this->assertNull($unused->fresh());
    }
}
