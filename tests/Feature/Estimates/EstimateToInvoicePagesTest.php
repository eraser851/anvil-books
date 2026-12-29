<?php

namespace Tests\Feature\Estimates;

use App\Contacts\Contacts;
use App\Estimates\EstimateCopies;
use App\Invoicing\CustomerPage;
use App\Invoicing\InvoiceDrafts;
use App\Invoicing\Invoices;
use App\Invoicing\StoredDocuments;
use App\Models\Contact;
use App\Models\Estimate;
use App\Models\EstimateInvoicing;
use App\Models\HistoryEntry;
use App\Models\Invoice;
use App\Models\InvoiceDraft;
use App\Models\User;
use DOMXPath;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\ReadsPdfText;
use Tests\Support\SendsEstimateForms;
use Tests\Support\SetsUpLarkspurInvoicing;
use Tests\Support\SnapshotsBooks;
use Tests\TestCase;

/**
 * From an estimate to an invoice through the pages (mockups/books-0.13:
 * choose-lines, choose-lines-refused, invoice-draft-from-estimate, customer),
 * on the invoicing fixture's setup, February 2027: the lines chosen, with where
 * each is already and the tick that takes one again; every refusal at its
 * place; the form sent twice; the draft that names its estimate, and the
 * invoice that does not; who becomes a customer; and a customer's estimates, in
 * no balance. With them, the contacts' pages for someone of neither kind.
 */
class EstimateToInvoicePagesTest extends TestCase
{
    use ReadsPdfText;
    use RunsOnEngines;
    use SendsEstimateForms;
    use SetsUpLarkspurInvoicing;
    use SnapshotsBooks;

    private const TICK = 'Take a line again that is invoiced already';

    private int $nobodyYet;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpLarkspurInvoicing();
        $this->travelTo('2027-02-03 12:00:00');
        $this->nobodyYet = app(Contacts::class)->create(['name' => 'Oxbrindle Village Hall'])->id;
    }

    /** What the choosing page's form would send as it is drawn. @return array<string, mixed> */
    private function chosen(string $html): array
    {
        $xpath = new DOMXPath($this->loadHtml($html));
        $form = ['lines' => []];

        foreach ($xpath->query('//main//form[@aria-label="Which lines"]//input[not(@type="checkbox") or @checked]') as $input) {
            /** @var \DOMElement $input */
            $input->getAttribute('name') === 'lines[]' ? $form['lines'][] = $input->getAttribute('value') : $form[$input->getAttribute('name')] = $input->getAttribute('value');
        }

        unset($form['_token']);

        return $form;
    }

    /** @param list<int> $lines */
    private function copy(Estimate $estimate, array $lines, bool $again = false): InvoiceDraft
    {
        return app(EstimateCopies::class)->toInvoiceDraft($estimate, $lines, $again, md5((string) Str::uuid()));
    }

    /** The words of a page's main part, without its tags. */
    private function said(string $html): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', (new DOMXPath($this->loadHtml($html)))->query('//main')->item(0)->textContent));
    }

    // Choosing the lines ----------------------------------------------------------------------------------

    public function test_the_page_opens_with_every_line_left_chosen_and_says_what_the_draft_will_be(): void
    {
        $estimate = $this->estimate();
        $before = [$this->everyRow(), $this->filesKept()];
        $html = $this->page('sales.estimates.copy', $estimate);
        $this->assertSame($before, [$this->everyRow(), $this->filesKept()], 'opening it writes nothing');
        $this->assertStringContainsString('<title>Make an invoice from EST-0001', $html);
        $this->assertSame(['For' => 'Westbrook Community Choir', 'Total before tax' => '$360.00', 'Invoiced so far' => '$0.00', 'Left to invoice' => '$360.00'], $this->facts($html));
        $this->assertSame([['Action regulation 1 at 340.00, not taxable', '340.00'], ['Key bushings 2 at 10.00, taxable', '20.00']], $this->tableRows($html, 'The lines of EST-0001, each with a tick to copy it'));
        $this->assertSame(['1', '2'], $this->chosen($html)['lines']);
        $this->assertMatchesRegularExpression('/\A[0-9a-f]{32}\z/', $this->chosen($html)['key']);
        $this->assertPageSays($html, 'Choose the lines to copy to an invoice draft. The draft can be changed before it is issued.', 'The draft is dated today, February 3, 2027, and works out its sales tax at the rate on its own date.', 'The introduction, notes and terms of EST-0001 are not copied.', 'Make the invoice draft', 'Back to EST-0001');
        $this->assertStringNotContainsString(self::TICK, $html, 'no line is invoiced, so no tick is asked');
        $this->assertStringNotContainsString('This line is on', $html);
    }

    public function test_the_sentence_on_the_tax_is_there_only_when_the_estimate_has_any(): void
    {
        $html = $this->page('sales.estimates.copy', $this->estimate(['lines' => [1 => $this->form()['lines'][1]]]));
        $this->assertPageSays($html, 'The draft is dated today, February 3, 2027. The introduction');
        $this->assertStringNotContainsString('works out its sales tax', $html);
    }

    public function test_the_lines_chosen_become_one_draft_whose_form_opens_and_the_form_sent_twice_gives_it_again(): void
    {
        $estimate = $this->estimate();
        $form = $this->chosen($this->page('sales.estimates.copy', $estimate));
        $url = route('sales.estimates.copy.store', $estimate);
        $response = $this->post($url, $form);
        $draft = InvoiceDraft::query()->sole();
        $response->assertRedirect(route('sales.drafts.edit', $draft));
        $before = $this->everyRow();
        $this->post($url, $form)->assertRedirect(route('sales.drafts.edit', $draft));
        $this->assertSame($before, $this->everyRow(), 'its lines are taken by now, and no tick is asked of the same form');
        $this->assertSame([1, 2], EstimateInvoicing::query()->orderBy('id')->with('line')->get()->pluck('line.line_no')->all());
        $this->assertSame(['Action regulation', 'Key bushings'], $draft->lines->pluck('description')->all());

        // Issued since, it opens the invoice: still nothing more is made.
        $invoice = app(Invoices::class)->issue($draft);
        $this->post($url, $form)->assertRedirect(route('sales.drafts.edit', $draft));
        $this->get(route('sales.drafts.edit', $draft))->assertRedirect(route('sales.invoice', $invoice));
        $this->assertSame([1, 2], [InvoiceDraft::query()->count(), EstimateInvoicing::query()->count()]);
    }

    public function test_a_line_already_taken_says_where_and_is_taken_again_only_with_the_tick(): void
    {
        $estimate = $this->estimate();
        $this->travelTo('2027-02-05 12:00:00');
        $first = $this->copy($estimate, [2]);
        $html = $this->page('sales.estimates.copy', $estimate);
        $this->assertSame(['1'], $this->chosen($html)['lines'], 'only what is left is chosen');
        $this->assertSame('$340.00', $this->facts($html)['Left to invoice']);
        $this->assertPageSays($html, 'This line is on an invoice draft of February 5, 2027 already.', self::TICK, 'Needed only if you choose a line marked as being on an invoice: for the same parts a second time, for example.');
        $this->assertStringContainsString('href="'.route('sales.drafts.edit', $first).'"', $html);
        $this->assertStringNotContainsString('name="again" value="1" checked', $html);

        $invoice = app(Invoices::class)->issue($first);
        $form = $this->chosen($html);
        $url = route('sales.estimates.copy.store', $estimate);
        $before = $this->everyRow();
        $response = $this->post($url, ['lines' => ['1', '2']] + $form);
        $drawn = (string) $response->assertStatus(422)->getContent();
        $this->assertStrictMarkup($drawn, 'refused');
        $xpath = new DOMXPath($this->loadHtml($drawn));
        $this->assertSame('No draft was made.', $xpath->query('//div[contains(@class, "error-summary")]/strong')->item(0)?->textContent);
        $links = [];

        foreach ($xpath->query('//div[contains(@class, "error-summary")]//a') as $link) {
            /** @var \DOMElement $link */
            $links[$link->getAttribute('href')] = $link->textContent;
        }

        $this->assertSame(['#ch-2' => "\"Key bushings\" is on {$invoice->number} already. Leave it out, or tick \"".self::TICK.'".'], $links);
        $this->assertSame(['', 'true', 'ch-again-error', 'true', 'ch-again-help ch-again-error'], [
            $xpath->evaluate('string(//*[@id="ch-1"]/@aria-invalid)'), $xpath->evaluate('string(//*[@id="ch-2"]/@aria-invalid)'), $xpath->evaluate('string(//*[@id="ch-2"]/@aria-describedby)'),
            $xpath->evaluate('string(//*[@id="ch-again"]/@aria-invalid)'), $xpath->evaluate('string(//*[@id="ch-again"]/@aria-describedby)'),
        ]);
        $this->assertPageSays($drawn, 'Tick this to invoice "Key bushings" a second time, or leave that line out.', "This line is on {$invoice->number} of February 5, 2027 already.");
        $this->assertSame(['1', '2'], $this->chosen($drawn)['lines'], 'what was chosen is kept');
        $this->assertSame($form['key'], $this->chosen($drawn)['key']);
        $this->assertSame($before, $this->everyRow());

        // With the tick it is taken, and the page then names both places.
        $this->post($url, ['lines' => ['1', '2'], 'again' => '1'] + $form)->assertRedirect();
        $this->assertSame(['Action regulation', 'Key bushings'], InvoiceDraft::query()->whereNull('issued_invoice_id')->sole()->lines->pluck('description')->all());
        $html = $this->page('sales.estimates.copy', $estimate);
        $this->assertPageSays($html, "This line is on {$invoice->number} of February 5, 2027 and an invoice draft of February 5, 2027 already.");
        $this->assertSame([], $this->chosen($html)['lines']);
        $this->assertPageSays($this->page('sales.estimates.show', $estimate), 'Every line is invoiced. A line can be taken again, with a tick.');

        // Two taken lines are both named, each at its line.
        $drawn = (string) $this->post($url, ['key' => md5('both'), 'lines' => ['1', '2']])->assertStatus(422)->getContent();
        $this->assertPageSays($drawn, 'Tick this to invoice "Action regulation" and "Key bushings" a second time, or leave those lines out.');
        $this->assertSame(2, substr_count($drawn, '<tr class="bad">'));
    }

    public function test_nothing_chosen_and_a_line_that_is_not_the_estimates_are_refused_and_nothing_is_written(): void
    {
        $estimate = $this->estimate();
        $url = route('sales.estimates.copy.store', $estimate);
        $before = $this->everyRow();

        foreach ([[], ['lines' => []], ['lines' => '1'], ['lines' => [], 'again' => '1']] as $sent) {
            $drawn = (string) $this->post($url, $sent + ['key' => md5('none')])->assertStatus(422)->getContent();
            $this->assertStrictMarkup($drawn, 'nothing chosen');
            $this->assertStringContainsString('<a href="#ch-1">Choose at least one line.</a>', $drawn);
            $this->assertStringContainsString('<p class="error" id="ch-lines-error">Choose at least one line.</p>', $drawn);
            $this->assertSame([], $this->chosen($drawn)['lines']);
        }

        foreach (['3', '0', '-1', 'x', '1.5', ['1'], ''] as $line) {
            $this->assertPageSays((string) $this->post($url, ['key' => md5('no line'), 'lines' => ['1', $line]])->assertStatus(422)->getContent(), 'A line chosen is not a line of EST-0001.');
        }

        $this->assertSame($before, $this->everyRow());

        // A form whose key can't be one gets another, and works.
        $this->post($url, ['lines' => ['1'], 'key' => 'x'])->assertRedirect(route('sales.drafts.edit', InvoiceDraft::query()->sole()));
    }

    public function test_the_first_forms_draft_discarded_the_form_makes_no_second_one(): void
    {
        $estimate = $this->estimate();
        $form = $this->chosen($this->page('sales.estimates.copy', $estimate));
        $url = route('sales.estimates.copy.store', $estimate);
        $this->post($url, $form)->assertRedirect();
        $this->post(route('sales.drafts.update', InvoiceDraft::query()->sole()), ['action' => 'discard'])->assertRedirect(route('sales'));

        for ($times = 0; $times < 2; $times++) {
            $drawn = (string) $this->post($url, $form)->assertStatus(422)->getContent();
            $this->assertPageSays($drawn, 'No draft was made.', 'The invoice draft this form made was discarded. To copy the lines again, open the estimate and choose them there.');
            $this->assertSame(0, InvoiceDraft::query()->count());
            $form = $this->chosen($drawn);
        }

        // From the estimate again, no tick is asked: a discarded draft holds nothing.
        $html = $this->page('sales.estimates.copy', $estimate);
        $this->assertStringNotContainsString(self::TICK, $html);
        $this->post($url, $this->chosen($html))->assertRedirect();
        $this->assertSame(1, InvoiceDraft::query()->count());
    }

    public function test_a_declined_withdrawn_or_replaced_estimate_has_no_page_to_choose_and_a_stale_form_is_refused(): void
    {
        $estimate = $this->estimate();
        $form = $this->chosen($this->page('sales.estimates.copy', $estimate));

        foreach (['declined', 'withdrawn'] as $answer) {
            $this->answer($estimate, $answer);
            $before = $this->everyRow();
            $this->get(route('sales.estimates.copy', $estimate))->assertRedirect(route('sales.estimates.show', $estimate));
            $drawn = (string) $this->post(route('sales.estimates.copy.store', $estimate), $form)->assertStatus(422)->getContent();
            $this->assertStrictMarkup($drawn, $answer);
            $this->assertPageSays($drawn, "EST-0001 was {$answer}, so it is not copied to an invoice. Record a new answer first.");
            $this->assertSame('None', $this->facts($drawn)['Left to invoice']);
            $this->assertPageSays($this->page('sales.estimates.show', $estimate), "Make an invoice is not available: EST-0001 was {$answer}. Record a new answer first.");
            $this->assertSame($before, $this->everyRow());
        }

        $this->replaced($estimate);
        $this->get(route('sales.estimates.copy', $estimate))->assertRedirect(route('sales.estimates.show', $estimate));
        $this->assertPageSays((string) $this->post(route('sales.estimates.copy.store', $estimate), $form)->assertStatus(422)->getContent(), 'EST-0001 was replaced by EST-0002, so it is not copied to an invoice. Make the invoice from EST-0002.');
        $this->assertSame(0, InvoiceDraft::query()->count());
    }

    // The invoice draft and the invoice -------------------------------------------------------------------

    public function test_a_copied_draft_names_its_estimate_on_its_form_and_question_and_nowhere_after(): void
    {
        $estimate = $this->estimate();
        $draft = $this->copy($estimate, [1, 2]);
        $html = $this->page('sales.drafts.edit', $draft);
        $this->assertPageSays($html, 'Copied from the estimate EST-0001, for $361.60. Its lines count as invoiced while this draft, or the invoice issued from it, stands. Change anything here: EST-0001 keeps its own figures. The invoice does not name the estimate.');
        $this->assertStringContainsString('<a class="entry-no" href="'.route('sales.estimates.show', $estimate).'">EST-0001</a>', $html);
        $this->assertStringNotContainsString('is not a customer yet', $html);

        $question = $this->page('sales.drafts.confirm', $draft);
        $this->assertPageSays($question, 'It was copied from the estimate EST-0001. The invoice does not name the estimate.');
        $this->assertStringNotContainsString('is not a customer yet', $question);
        $this->assertStringNotContainsString('estimate', strtolower($this->pdfWords((string) $this->get(route('sales.drafts.preview', $draft))->assertOk()->getContent())));

        // The same invoice typed by hand is the same page and the same PDF, but for its own numbers.
        $byHand = app(InvoiceDrafts::class)->create(['contact_id' => $draft->contact_id, 'issue_date' => '2027-02-03', 'lines' => $draft->lines->map->only(['item_id', 'description', 'quantity', 'unit_price_minor', 'account_id', 'taxable'])->all()]);

        foreach (['sales.drafts.edit', 'sales.drafts.confirm'] as $route) {
            $this->assertStringNotContainsString('estimate', strtolower($this->said($this->page($route, $byHand))));
        }

        $reads = function (InvoiceDraft $draft): array {
            $this->post(route('sales.drafts.issue', $draft), ['version' => (string) $draft->version])->assertRedirect();
            $this->flushSession();
            $this->actingAs(User::query()->findOrFail(1));
            $invoice = Invoice::query()->findOrFail($draft->refresh()->issued_invoice_id);
            $entry = DB::table('ledger_entries')->where('id', $invoice->entry_id)->value('number');
            $own = [$invoice->number => 'INV', "Entry {$entry}" => 'Entry', (string) $entry => 'its entry'];

            return [strtr($this->said($this->page('sales.invoice', $invoice)), $own), strtr($this->pdfWords(app(StoredDocuments::class)->invoicePdf($invoice)), $own)];
        };
        [$page, $pdf] = $reads($draft);
        $this->assertSame([$page, $pdf], $reads($byHand));
        $this->assertStringNotContainsString('EST-', $page.$pdf);
        $this->assertStringNotContainsString('estimate', strtolower($page.$pdf));
    }

    public function test_the_first_invoice_makes_a_contact_a_customer_and_the_draft_says_so_before(): void
    {
        $says = 'Oxbrindle Village Hall is not a customer yet. Issuing this invoice makes them one.';
        $estimate = $this->estimate(['contact' => (string) $this->nobodyYet]);
        $this->assertPageSays($this->page('sales.estimates.copy', $estimate), 'Oxbrindle Village Hall Not a customer yet');
        $this->post(route('sales.estimates.copy.store', $estimate), $this->chosen($this->page('sales.estimates.copy', $estimate)))->assertRedirect();
        $draft = InvoiceDraft::query()->sole();
        $html = $this->page('sales.drafts.edit', $draft);
        $xpath = new DOMXPath($this->loadHtml($html));
        $this->assertPageSays($html, $says);
        $this->assertSame(['Oxbrindle Village Hall', 'd-customer-help'], [$xpath->evaluate('string(//select[@id="d-customer"]/option[@selected])'), $xpath->evaluate('string(//*[@id="d-customer"]/@aria-describedby)')]);
        $this->assertPageSays($this->page('sales.drafts.confirm', $draft), $says);

        // A form that is refused still says it of the one chosen on it, and not of a customer chosen instead.
        $form = ['form_key' => $draft->form_key, 'version' => (string) $draft->version, 'customer' => (string) $this->nobodyYet, 'issue_date' => 'soon', 'lines' => $this->form()['lines'], 'action' => 'save'];
        $this->assertPageSays((string) $this->post(route('sales.drafts.update', $draft), $form)->assertStatus(422)->getContent(), $says);
        $this->assertStringNotContainsString('is not a customer yet', (string) $this->post(route('sales.drafts.update', $draft), ['customer' => (string) $this->customerIds['westbrook']] + $form)->assertStatus(422)->getContent());

        // A new invoice does not offer them until then.
        $this->assertStringNotContainsString('Oxbrindle Village Hall', $this->page('sales.drafts.create'));
        $this->get(route('sales.customer', $this->nobodyYet))->assertRedirect(route('contacts.show', $this->nobodyYet));
        $this->post(route('sales.drafts.issue', $draft), ['version' => (string) $draft->version])->assertRedirect();
        $this->assertTrue(Contact::query()->findOrFail($this->nobodyYet)->is_customer);
        $this->assertPageSays($this->page('sales.customers'), 'Oxbrindle Village Hall');
        $this->assertStringContainsString('Oxbrindle Village Hall', $this->page('sales.drafts.create'));
        $html = $this->page('sales.customer', $this->nobodyYet);
        $this->assertSame(['EST-0001', 'Feb 3, 2027', 'Feb 20, 2027', '361.60', '0.00', 'Open'], $this->tableRows($html, 'estimates, the newest first')[0]);
        $this->assertStringNotContainsString('Not a customer yet', $this->page('sales.estimates.show', $estimate));
    }

    public function test_an_invoice_drafts_description_wraps_and_saves_what_it_did(): void
    {
        $line = ['item' => '', 'shown_item' => '', 'description' => '  "Regulation" & <voicing>, 3/4 size  ', 'quantity' => '1', 'unit_price' => '340.00', 'account' => (string) $this->accountId('4020')];
        $form = ['form_key' => (string) Str::uuid(), 'customer' => (string) $this->customerIds['westbrook'], 'issue_date' => '2027-02-03', 'lines' => [1 => $line], 'action' => 'save'];
        $this->post(route('sales.drafts.store'), $form)->assertRedirect();
        $draft = InvoiceDraft::query()->sole();
        $this->assertSame('"Regulation" & <voicing>, 3/4 size', $draft->lines[0]->description, 'as the one-line field saved it');

        $html = $this->page('sales.drafts.edit', $draft);
        $box = (new DOMXPath($this->loadHtml($html)))->query('//textarea[@id="d1-desc"]')->item(0);
        $this->assertSame('"Regulation" & <voicing>, 3/4 size', $box?->textContent, 'nothing is added around the words');

        // Saved again as drawn, the lines are the same.
        $lines = static fn (): array => InvoiceDraft::query()->sole()->lines->map->only(['line_no', 'item_id', 'description', 'quantity', 'unit_price_minor', 'account_id', 'taxable'])->all();
        $before = $lines();
        $this->post(route('sales.drafts.update', $draft), ['version' => '1', 'lines' => [1 => ['description' => $box->textContent] + $line]] + $form)->assertRedirect();
        $this->assertSame($before, $lines());

        // It is one paragraph still: a line break is a space.
        $this->post(route('sales.drafts.update', $draft), ['version' => '2', 'lines' => [1 => ['description' => "Regulation,\r\n  every key\n"] + $line]] + $form)->assertRedirect();
        $this->assertSame('Regulation, every key', $lines()[0]['description']);

        // A schedule's lines keep their one-line field.
        $this->assertMatchesRegularExpression('/<input id="d1-desc"/', $this->page('recurring.schedules.create', 'invoice'));
    }

    // A customer's page -----------------------------------------------------------------------------------

    public function test_a_customers_estimates_are_a_list_of_their_own_and_in_no_figure(): void
    {
        $contact = $this->customerIds['westbrook'];
        $figures = fn (): array => array_diff_key(app(CustomerPage::class)->on($contact, '2027-02-03', false), ['actions' => true]);
        $statement = fn (): string => $this->said($this->page('sales.statement', ['customer' => $contact, 'from' => '2027-02-01', 'to' => '2027-02-28']));
        $strip = fn (string $html): string => trim((string) (new DOMXPath($this->loadHtml($html)))->query('//div[@class="stat-strip"]')->item(0)?->textContent);
        $html = $this->page('sales.customer', $contact);
        $this->assertStringNotContainsString('id="cu-est"', $html);
        $this->assertStringContainsString('<a class="button secondary" href="'.route('sales.estimates.drafts.create', ['contact' => $contact]).'">New estimate</a>', $html);
        $was = [$figures(), $statement(), $strip($html)];

        $first = $this->estimate();
        $this->answer($first, 'accepted');
        $second = $this->replaced($first);
        $other = $this->estimate(['good_until' => '']);
        $this->copy($other, [2]);
        $this->draft();
        $this->estimate(['contact' => (string) $this->nobodyYet]);
        $before = $this->everyRow();
        $html = $this->page('sales.customer', $contact);
        $this->assertSame($before, $this->everyRow());
        $this->assertSame([
            ['EST-0003', 'Feb 3, 2027', 'Not given', '361.60', '340.00', 'Open'],
            ['EST-0002', 'Feb 3, 2027', 'Not given', '361.60', '360.00', 'Open'],
            ['EST-0001', 'Feb 3, 2027', 'Feb 20, 2027', '361.60', 'None', 'Replaced by EST-0002'],
        ], $this->tableRows($html, 'estimates, the newest first'));
        $this->assertStringContainsString('href="'.route('sales.estimates.show', $second).'"', $html);
        $this->assertPageSays($html, 'An estimate is an offer. It is not part of what Westbrook Community Choir owes, and not on its statement.');
        $this->assertSame($was, [$figures(), $statement(), $strip($html)], 'what is owed, and the statement, are as they were');
        $this->assertStringNotContainsString('EST-', $statement());
        $this->assertStringNotContainsString('Every estimate of', $html);

        // Someone who may only read sees the list, and no button.
        Gate::before(static fn (User $user, string $ability): ?bool => $ability === 'manage-sales' ? false : null);
        $html = $this->page('sales.customer', $contact);
        $this->assertStringContainsString('EST-0003', $html);
        $this->assertStringNotContainsString('New estimate', $html);
        $this->assertStringNotContainsString('Make an invoice', $this->page('sales.estimates.show', $other));
        $this->get(route('sales.estimates.copy', $other))->assertForbidden();
    }

    public function test_a_customers_page_lists_the_latest_estimates_and_links_to_every_one(): void
    {
        for ($made = 0; $made <= CustomerPage::LIST_LIMIT; $made++) {
            $this->estimate();
        }

        $html = $this->page('sales.customer', $this->customerIds['westbrook']);
        $rows = $this->tableRows($html, 'estimates, the newest first');
        $this->assertSame([CustomerPage::LIST_LIMIT, 'EST-0021', 'EST-0002'], [count($rows), $rows[0][0], end($rows)[0]]);
        $this->assertPageSays($html, 'The latest 20 of 21, the newest first. Every estimate of Westbrook Community Choir');
        $this->assertStringContainsString('href="'.route('sales.estimates', ['contact' => $this->customerIds['westbrook']]).'"', $html);
    }

    // Contacts --------------------------------------------------------------------------------------------

    public function test_add_a_customer_always_makes_a_customer_and_the_contacts_own_form_need_not(): void
    {
        $xpath = new DOMXPath($this->loadHtml($this->page('sales.customers.create')));
        $this->assertCount(1, $xpath->query('//input[@id="ct-customer" and @checked and @disabled]'));
        $this->assertCount(1, $xpath->query('//input[@id="ct-vendor" and not(@checked) and not(@disabled)]'));

        foreach (['Ashgrove Chapel' => [], 'Hartwell Theater' => ['customer' => '0'], 'Dunmore Recital Room' => ['vendor' => '1']] as $name => $boxes) {
            $this->post(route('sales.customers.store'), ['name' => $name] + $boxes)->assertRedirect(route('sales.customer', $contact = Contact::query()->where('name', $name)->sole()));
            $this->assertSame([true, isset($boxes['vendor'])], [$contact->is_customer, $contact->is_vendor], $name);
        }

        // Refused, the box is still ticked.
        $html = (string) $this->post(route('sales.customers.store'), ['name' => ''])->assertStatus(422)->getContent();
        $this->assertStrictMarkup($html, 'a customer with no name');
        $this->assertMatchesRegularExpression('/id="ct-customer"[^>]* checked/', $html);

        // Its own form, and the contacts' form, still take the mark off (R234).
        $chapel = Contact::query()->where('name', 'Ashgrove Chapel')->sole();
        $this->assertDoesNotMatchRegularExpression('/id="ct-customer"[^>]* disabled/', $this->page('sales.customers.edit', $chapel));
        $this->post(route('contacts.update', $chapel), ['name' => 'Ashgrove Chapel'])->assertRedirect(route('contacts.show', $chapel));
        $this->assertFalse($chapel->refresh()->is_customer);
        $this->assertSame(0, HistoryEntry::query()->where('action', 'contact.became_customer')->count());
        $rows = array_column($this->tableRows($this->page('contacts'), 'Contacts and what they owe'), 1, 0);
        $this->assertSame(['Neither', 'Neither', 'Customer', 'Customer Vendor'], [$rows['Ashgrove Chapel'], $rows['Oxbrindle Village Hall'], $rows['Hartwell Theater'], $rows['Dunmore Recital Room']]);
    }

    public function test_the_list_says_that_a_line_on_a_draft_is_not_left(): void
    {
        $this->estimate();
        $this->assertPageSays($this->page('sales.estimates'), '"Left" is what is not on an invoice or an invoice draft yet.');
    }
}
