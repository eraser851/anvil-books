<?php

namespace Tests\Feature\Estimates;

use App\Contacts\Contacts;
use App\Estimates\EstimateAnswers;
use App\Estimates\EstimateCopies;
use App\Estimates\EstimateDrafts;
use App\Estimates\Estimates;
use App\Invoicing\DocumentStore;
use App\Invoicing\DocumentVoids;
use App\Invoicing\InvoicePdfs;
use App\Invoicing\Invoices;
use App\Models\Contact;
use App\Models\Estimate;
use App\Models\EstimateAnswer;
use App\Models\EstimateDraft;
use App\Models\Item;
use App\Models\User;
use DOMXPath;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\ReadsBookPages;
use Tests\Support\ReadsPdfText;
use Tests\Support\SetsUpLarkspurInvoicing;
use Tests\Support\SnapshotsBooks;
use Tests\TestCase;

/**
 * The pages of estimates (mockups/books-0.13), on the invoicing fixture's
 * setup, February 2027: the tab, the list, the draft's form with every refusal
 * at its field, the question before issuing, an estimate's page in every state
 * with only the actions it takes, the answer's form, "Replace", and the stored
 * PDF. The fixture's own story through these pages is
 * EstimatesThroughThePagesTest's.
 */
class EstimatePagesTest extends TestCase
{
    use ReadsBookPages;
    use ReadsPdfText;
    use RunsOnEngines;
    use SetsUpLarkspurInvoicing;
    use SnapshotsBooks;

    private int $nobodyYet;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpLarkspurInvoicing();
        $this->travelTo('2027-02-03 12:00:00');
        $this->nobodyYet = app(Contacts::class)->create(['name' => 'Oxbrindle Village Hall'])->id;
    }

    // What the tests make and read ------------------------------------------------------------------------

    /** The form of an estimate for the choir: labor of $340.00 and parts of $20.00, taxable at 8%. @param array<string, mixed> $typed @return array<string, mixed> */
    private function form(array $typed = []): array
    {
        return $typed + [
            'form_key' => (string) Str::uuid(), 'contact' => (string) $this->customerIds['westbrook'], 'estimate_date' => '2027-02-03', 'good_until' => '2027-02-20',
            'introduction' => 'Work on the hall piano.', 'notes' => 'It takes two days.', 'terms' => 'Invoiced when it is done.',
            'lines' => [
                1 => ['item' => '', 'shown_item' => '', 'description' => 'Action regulation', 'quantity' => '1', 'unit_price' => '340.00', 'account' => (string) $this->accountId('4020')],
                2 => ['item' => (string) $this->itemIds['parts'], 'shown_item' => (string) $this->itemIds['parts'], 'description' => 'Key bushings', 'quantity' => '2', 'unit_price' => '10.00', 'account' => (string) $this->accountId('4030'), 'taxable' => '1'],
            ],
        ];
    }

    /** @param array<string, mixed> $typed */
    private function draft(array $typed = []): EstimateDraft
    {
        $this->post(route('sales.estimates.drafts.store'), $this->form($typed) + ['action' => 'save'])->assertRedirect();

        return EstimateDraft::query()->orderByDesc('id')->firstOrFail();
    }

    /** @param array<string, mixed> $typed */
    private function estimate(array $typed = []): Estimate
    {
        return app(Estimates::class)->issue($this->draft($typed));
    }

    private function answer(Estimate $estimate, string $answer, string $date = '2027-02-03', ?string $note = null): EstimateAnswer
    {
        return app(EstimateAnswers::class)->record($estimate, ['answer' => $answer, 'date' => $date, 'note' => $note], md5((string) Str::uuid()));
    }

    private function replaced(Estimate $estimate): Estimate
    {
        return app(Estimates::class)->issue(app(EstimateDrafts::class)->replacing($estimate));
    }

    private function page(string $route, mixed $with = []): string
    {
        $html = (string) $this->get(route($route, $with))->assertOk()->getContent();
        $this->assertStrictMarkup($html, $route);
        $this->assertDoesNotMatchRegularExpression('/@(if|else|end|can|for|php)/', $html, 'no word of the template is left on the page');

        return $html;
    }

    /** @return array<string, string> the summary's links: field => words */
    private function refusals(TestResponse $response, string $title, int $status = 422): array
    {
        $html = (string) $response->assertStatus($status)->getContent();
        $this->assertStrictMarkup($html, $title);
        $xpath = new DOMXPath($this->loadHtml($html));
        $this->assertSame($title, $xpath->query('//div[contains(@class, "error-summary")]/strong')->item(0)?->textContent);
        $links = [];

        foreach ($xpath->query('//div[contains(@class, "error-summary")]//li/a') as $link) {
            /** @var \DOMElement $link */
            $field = substr($link->getAttribute('href'), 1);
            $links[$field] = $link->textContent;
            $on = $xpath->query("//*[@id='{$field}']")->item(0);
            $this->assertInstanceOf(\DOMElement::class, $on, "{$field} is on the page");
            $this->assertSame('true', $on->getAttribute('aria-invalid'), $field);
            $this->assertStringContainsString("{$field}-error", $on->getAttribute('aria-describedby'));
            $this->assertCount(1, $xpath->query("//*[@id='{$field}-error']"));
        }

        return $links;
    }

    /** What may be done on an estimate's page: the words of its buttons and links there. @return list<string> */
    private function actions(string $html): array
    {
        $words = [];

        foreach ((new DOMXPath($this->loadHtml($html)))->query('//section[@aria-labelledby="next"]//*[contains(@class, "button") or contains(@class, "action-off")]') as $button) {
            $words[] = trim($button->textContent);
        }

        return $words;
    }

    /** @return array<string, string> a list of facts or figures: name => words */
    private function facts(string $html, string $class = 'entry-facts', int $which = 0): array
    {
        $facts = [];
        $xpath = new DOMXPath($this->loadHtml($html));

        foreach ($xpath->query("(//dl[contains(@class, '{$class}')])[".($which + 1).']/div') as $row) {
            $facts[trim($xpath->query('dt', $row)->item(0)->textContent)] = trim((string) preg_replace('/\s+/', ' ', $xpath->query('dd', $row)->item(0)->textContent));
        }

        return $facts;
    }

    // The tab and the list --------------------------------------------------------------------------------

    public function test_estimates_is_the_tab_of_sales_after_invoices_and_starts_empty(): void
    {
        $html = $this->page('sales.estimates');
        $tabs = [];

        foreach ((new DOMXPath($this->loadHtml($html)))->query('//nav[@aria-label="Sales"]//a') as $tab) {
            /** @var \DOMElement $tab */
            $tabs[$tab->textContent] = $tab->getAttribute('aria-current');
        }

        $this->assertSame(['Invoices' => '', 'Estimates' => 'page', 'Customers' => '', 'Receivables' => '', 'Items' => '', 'Sales tax' => ''], $tabs);
        $this->assertPageSays($html, 'No estimates yet', 'An estimate puts nothing in the books.', 'New estimate');
        $this->assertMatchesRegularExpression('~<a href="[^"]*/sales"[^>]*aria-current="page"~', $html, 'Sales is current in the rail');
        $this->assertStringContainsString('href="'.route('sales.estimates').'"', $this->page('sales'));
    }

    public function test_the_list_says_what_each_reads_and_what_is_left_before_tax_and_filters(): void
    {
        $open = $this->estimate(['good_until' => '']);
        $accepted = $this->estimate();
        $this->answer($accepted, 'accepted');
        app(EstimateCopies::class)->toInvoiceDraft($accepted, [2], false, md5('copy'));
        $declined = $this->estimate(['contact' => (string) $this->nobodyYet]);
        $this->answer($declined, 'declined');
        $withdrawn = $this->estimate();
        $this->answer($withdrawn, 'withdrawn');
        $this->estimate(['estimate_date' => '2027-01-05', 'good_until' => '2027-02-02', 'lines' => [1 => ['description' => 'A visit', 'quantity' => '1', 'unit_price' => '50', 'account' => (string) $this->accountId('4020')]]]);
        $old = $this->estimate();
        $this->replaced($old);
        $this->draft(['contact' => '', 'estimate_date' => '', 'good_until' => '', 'lines' => []]);
        $this->draft(['estimate_date' => '2027-02-05', 'lines' => [1 => ['description' => 'Not priced yet', 'quantity' => '1']]]);

        $html = $this->page('sales.estimates');
        $choir = Contact::query()->findOrFail($this->customerIds['westbrook'])->name;
        $this->assertSame([
            ['Draft, for nobody yet', 'Nobody chosen yet', 'No date yet', 'Not given', 'No lines yet', 'Not issued', 'Draft'],
            ["Draft, {$choir}", $choir, 'Feb 5, 2027', 'Feb 20, 2027', 'Not worked out', 'Not issued', 'Draft'],
            ['EST-0007', $choir, 'Feb 3, 2027', 'Not given', '361.60', '360.00', 'Open'],
            ['EST-0006', $choir, 'Feb 3, 2027', 'Feb 20, 2027', '361.60', 'None', 'Replaced by EST-0007'],
            ['EST-0004', $choir, 'Feb 3, 2027', 'Feb 20, 2027', '361.60', 'None', 'Withdrawn'],
            ['EST-0003', 'Oxbrindle Village Hall', 'Feb 3, 2027', 'Feb 20, 2027', '361.60', 'None', 'Declined'],
            ['EST-0002', $choir, 'Feb 3, 2027', 'Feb 20, 2027', '361.60', '340.00', 'Accepted'],
            ['EST-0001', $choir, 'Feb 3, 2027', 'Not given', '361.60', '360.00', 'Open'],
            ['EST-0005', $choir, 'Jan 5, 2027', 'Feb 2, 2027', '50.00', '50.00', 'Out of date'],
        ], $this->tableRows($html, 'Estimates, newest first'));
        $this->assertPageSays($html, '9 estimates', 'What each one reads on February 3, 2027.');

        $numbers = fn (array $filter): array => array_column($this->tableRows($this->page('sales.estimates', $filter), 'Estimates, newest first'), 0);
        $this->assertSame(['EST-0007', 'EST-0001'], $numbers(['status' => 'open']));
        $this->assertSame(['EST-0005'], $numbers(['status' => 'out of date']));
        $this->assertSame(['EST-0006'], $numbers(['status' => 'replaced']));
        $this->assertCount(2, $numbers(['status' => 'draft']));
        $this->assertSame(['EST-0003'], $numbers(['contact' => $this->nobodyYet]));
        $this->assertSame(['EST-0005'], $numbers(['to' => '2027-01-31']));
        $this->assertSame(["Draft, {$choir}"], $numbers(['from' => '2027-02-04']));
        $this->assertCount(9, $numbers(['status' => 'no such status', 'contact' => 'x', 'from' => 'then', 'to' => 'later']), 'a filter that says nothing filters nothing');
        $this->assertPageSays($this->page('sales.estimates', ['status' => 'accepted', 'contact' => $this->nobodyYet]), '0 estimates', 'No estimate matches.');
        $this->assertSame($open->number, 'EST-0001');
    }

    // The draft's form ------------------------------------------------------------------------------------

    public function test_a_new_estimate_starts_with_today_no_last_day_and_everyone_who_is_not_retired(): void
    {
        app(Contacts::class)->retire(app(Contacts::class)->create(['name' => 'Gone Since']));
        $html = $this->page('sales.estimates.drafts.create');
        $xpath = new DOMXPath($this->loadHtml($html));
        $this->assertSame(['2027-02-03', ''], [$xpath->evaluate('string(//*[@id="d-date"]/@value)'), $xpath->evaluate('string(//*[@id="d-good"]/@value)')]);

        $groups = [];

        foreach ($xpath->query('//select[@id="d-for"]/optgroup') as $group) {
            /** @var \DOMElement $group */
            foreach ($xpath->query('option', $group) as $option) {
                $groups[$group->getAttribute('label')][] = $option->textContent;
            }
        }

        $names = static fn (bool $customer): array => Contact::query()->whereNull('retired_at')->where('is_customer', $customer)->orderBy('name')->pluck('name')->all();
        $this->assertSame(['Customers' => $names(true), 'Not customers yet' => $names(false)], $groups);
        $this->assertContains('Oxbrindle Village Hall', $groups['Not customers yet'], 'a contact of neither kind');
        $this->assertContains('Keyline Parts Supply', $groups['Not customers yet'], 'and a vendor');
        $this->assertNotContains('Gone Since', $groups['Not customers yet']);
        $this->assertSame('textarea', $xpath->query('//*[@id="d1-desc"]')->item(0)?->nodeName, 'a description wraps (R233)');
        $this->assertSame('input', (new DOMXPath($this->loadHtml($this->page('sales.drafts.create'))))->query('//*[@id="d1-desc"]')->item(0)?->nodeName, 'an invoice draft\'s is as it was');
    }

    public function test_a_draft_is_saved_with_the_servers_figures_and_drawn_as_saved(): void
    {
        $form = $this->form(['contact' => (string) $this->nobodyYet]);
        $form['lines'][1]['description'] = "Action regulation,\r\n  every key";
        $form['lines'][3] = ['item' => (string) $this->itemIds['tuning'], 'shown_item' => '', 'description' => '', 'quantity' => '', 'unit_price' => '', 'account' => ''];
        $response = $this->post(route('sales.estimates.drafts.store'), $form + ['action' => 'save']);
        $draft = EstimateDraft::query()->sole();
        $response->assertRedirect(route('sales.estimates.drafts.edit', $draft))->assertSessionHas('status', 'The draft is saved.');
        $this->assertSame([1, $this->nobodyYet, $form['form_key'], 'Work on the hall piano.', 'It takes two days.', 'Invoiced when it is done.'], [$draft->version, $draft->contact_id, $draft->form_key, $draft->introduction, $draft->notes, $draft->terms]);

        $tuning = Item::query()->findOrFail($this->itemIds['tuning']);
        $lines = $draft->lines()->get();
        $this->assertSame(['Action regulation, every key', 'Key bushings', $tuning->description], $lines->pluck('description')->all(), 'a line break is a space, and an item fills its line');
        $this->assertSame([34000, 1000, $tuning->unit_price_minor], $lines->pluck('unit_price_minor')->all());

        $html = $this->page('sales.estimates.drafts.edit', $draft);
        $this->assertSame(['Subtotal' => self::plainCents(36000 + $tuning->unit_price_minor), 'Sales tax 8% on $20.00' => '1.60', 'Total' => self::plainCents(36160 + $tuning->unit_price_minor)], $this->facts($html, 'doc-totals'));
        $this->assertPageSays($html, 'The draft is saved.', 'Oxbrindle Village Hall is not a customer yet. The first invoice issued to them makes them one; an estimate does not.', InvoicePdfs::ESTIMATE_TAX_SENTENCE);
        $this->assertStringContainsString('<option value="'.$this->nobodyYet.'" selected', $html);
    }

    public function test_the_same_new_form_sent_twice_makes_one_draft(): void
    {
        $form = $this->form() + ['action' => 'save'];
        $first = $this->post(route('sales.estimates.drafts.store'), $form)->assertRedirect();
        $before = $this->everyRow();
        $this->post(route('sales.estimates.drafts.store'), $form)->assertRedirect((string) $first->headers->get('Location'));
        $this->assertSame($before, $this->everyRow());
        $this->assertSame(1, EstimateDraft::query()->count());

        $estimate = app(Estimates::class)->issue(EstimateDraft::query()->sole());
        $this->post(route('sales.estimates.drafts.store'), $form)->assertRedirect(route('sales.estimates.show', $estimate))->assertSessionHas('issuedAlready', 'EST-0001');
    }

    public function test_an_empty_form_saves_nothing_and_adding_and_removing_lines_keeps_what_was_typed(): void
    {
        $empty = ['form_key' => (string) Str::uuid(), 'estimate_date' => '2027-02-03', 'lines' => [1 => ['description' => '']]];
        $store = route('sales.estimates.drafts.store');
        $this->assertSame(['d-for' => 'Choose who the estimate is for.', 'd1-desc' => 'The estimate has no lines. Add at least one.'], $this->refusals($this->post($store, $empty + ['action' => 'save']), 'Nothing was saved: the form is empty.'));
        $this->assertSame(['d-for', 'd1-desc'], array_keys($this->refusals($this->post($store, $empty + ['action' => 'issue']), 'This estimate wasn\'t issued.')));
        $this->post($store, $empty + ['action' => 'add'])->assertOk()->assertSee('id="d2-desc"', false);
        $this->post($store, $empty + ['action' => 'totals'])->assertOk()->assertSee('id="d1-desc"', false)->assertDontSee('id="d2-desc"', false);
        $this->post($store, $empty + ['remove' => '1'])->assertOk()->assertSee('id="d1-desc"', false);
        $this->post($store, ['action' => 'discard'] + $empty)->assertRedirect(route('sales.estimates'));
        $this->assertSame(0, EstimateDraft::query()->count());

        $draft = $this->draft();
        $form = $this->form(['version' => '1']);
        $this->post(route('sales.estimates.drafts.update', $draft), $form + ['remove' => '1'])->assertRedirect(route('sales.estimates.drafts.edit', $draft));
        $this->assertSame(['Key bushings'], $draft->lines()->pluck('description')->all());
        $this->post(route('sales.estimates.drafts.update', $draft), ['version' => '2'] + $form + ['action' => 'add'])->assertRedirect(route('sales.estimates.drafts.edit', ['estimateDraft' => $draft, 'blank' => 1]));
        $this->assertStringContainsString('id="d3-desc"', $this->page('sales.estimates.drafts.edit', ['estimateDraft' => $draft, 'blank' => 1]));
    }

    public function test_what_cannot_be_saved_is_said_at_its_field_and_what_was_typed_stays(): void
    {
        $long = str_repeat('a', 2001);
        $line = $this->form()['lines'][1];
        $tries = [
            [['estimate_date' => 'soon', 'good_until' => 'later'], ['d-date' => 'Enter the estimate date as a whole date, such as 2027-02-03.', 'd-good' => 'Enter the good-until date as a whole date, such as 2027-02-03.']],
            [['contact' => '999999'], ['d-for' => 'The contact chosen is not in the contacts. Choose another.']],
            [['introduction' => $long, 'notes' => $long, 'terms' => $long], ['d-intro' => 'The introduction is at most 2000 characters.', 'd-notes' => 'The notes are at most 2000 characters.', 'd-terms' => 'The terms are at most 2000 characters.']],
            // An empty line before it: the line is named as it is drawn.
            [['lines' => [1 => ['description' => ''], 2 => ['quantity' => 'two'] + $line]], ['d2-qty' => 'Line 2\'s quantity is not a number with at most 10 digits before the point and 4 after.']],
            [['lines' => [1 => ['unit_price' => 'a lot'] + $line]], ['d1-price' => null]],
            [['lines' => [1 => ['description' => $long] + $line]], ['d1-desc' => 'Line 1\'s description is at most 2000 characters.']],
            [['lines' => [1 => ['account' => '999999'] + $line]], ['d1-account' => 'Line 1 names an account that is not in the chart.']],
            [['lines' => [1 => ['item' => '999999', 'shown_item' => '999999'] + $line]], ['d1-item' => 'Line 1 names an item that is not in the items list.']],
        ];
        $draft = $this->draft();
        $before = $this->everyRow();

        foreach ($tries as [$typed, $links]) {
            foreach ([route('sales.estimates.drafts.store'), route('sales.estimates.drafts.update', $draft)] as $url) {
                $response = $this->post($url, $this->form($typed + ['version' => '1']) + ['action' => 'save']);
                $got = $this->refusals($response, 'This draft wasn\'t saved.');
                $this->assertSame(array_keys($links), array_keys($got));
                $this->assertSame(array_filter($links), array_intersect_key($got, array_filter($links)));
                $response->assertSee(isset($typed['notes']) ? 'Action regulation' : 'It takes two days.');
            }
        }

        $this->assertSame($before, $this->everyRow());
    }

    public function test_what_stops_an_issue_is_said_at_its_field_and_the_draft_is_saved(): void
    {
        $line = $this->form()['lines'][1];
        $retired = app(Contacts::class)->retire(app(Contacts::class)->create(['name' => 'Away For Good']));
        $tries = [
            [['good_until' => '2027-01-20'], ['d-good' => 'The good-until date, January 20, 2027, is before the estimate\'s date, February 3, 2027.']],
            [['lines' => []], ['d1-item' => 'The estimate has no lines. Add at least one.']],
            [['contact' => ''], ['d-for' => 'Choose who the estimate is for.']],
            [['contact' => (string) $retired->id], ['d-for' => 'Away For Good is retired, so it takes no new estimate. Restore the contact first.']],
            [['estimate_date' => ''], ['d-date' => 'The estimate needs a date.']],
            [['lines' => [1 => ['description' => 'Later', 'quantity' => '', 'unit_price' => '', 'account' => '']]], ['d1-qty' => 'Line 1 has no quantity.', 'd1-price' => 'Line 1 has no unit price.', 'd1-account' => 'Line 1 names no income account.']],
            [['lines' => [1 => ['description' => ''] + $line]], ['d1-desc' => 'Line 1 needs a description.']],
            [['estimate_date' => '2025-12-04', 'lines' => [1 => ['taxable' => '1'] + $line, 2 => ['taxable' => '1'] + $line]], ['d1-tax' => 'Lines 1 and 2 are taxable, and no sales tax rate is in force on December 4, 2025. Add the rate under Sales, Sales tax, or untick Taxable on lines 1 and 2.']],
            [['lines' => [1 => $line, 2 => ['description' => 'Given away', 'unit_price' => '-340.00'] + $line]], ['d2-desc' => 'The total is $0.00. An estimate must be for more than $0.00: change or remove the "Given away" line, or discard the draft.']],
        ];

        foreach ($tries as [$typed, $links]) {
            $response = $this->post(route('sales.estimates.drafts.store'), $this->form($typed) + ['action' => 'issue']);
            $this->assertSame($links, $this->refusals($response, 'This estimate wasn\'t issued.'));
            $response->assertSee('The draft is saved.');
            $draft = EstimateDraft::query()->orderByDesc('id')->firstOrFail();
            $this->get(route('sales.estimates.drafts.confirm', $draft))->assertRedirect(route('sales.estimates.drafts.edit', $draft));
            // Asked past the question page, the service refuses it in the same words.
            $this->assertSame($links, $this->refusals($this->post(route('sales.estimates.drafts.issue', $draft), ['version' => '1']), 'This estimate wasn\'t issued.'));
        }

        $this->assertSame([0, count($tries)], [Estimate::query()->count(), EstimateDraft::query()->count()]);
        $this->refusals($this->post(route('sales.estimates.drafts.store'), $this->form(['lines' => []]) + ['action' => 'issue']), 'This estimate wasn\'t issued.');
        $this->assertPageSays((string) $this->post(route('sales.estimates.drafts.store'), $this->form(['lines' => []]) + ['action' => 'issue'])->getContent(), 'Choose an item or type the line.');
    }

    public function test_a_draft_changed_in_another_tab_is_never_overwritten(): void
    {
        $draft = $this->draft();
        $this->post(route('sales.estimates.drafts.update', $draft), $this->form(['version' => '1', 'notes' => 'Three days.']) + ['action' => 'save'])->assertRedirect();
        $before = $this->everyRow();

        foreach ([['version' => '1'], []] as $version) {
            $html = (string) $this->post(route('sales.estimates.drafts.update', $draft), $this->form($version + ['notes' => 'From the old page.']) + ['action' => 'save'])->assertStatus(409)->getContent();
            $this->assertPageSays($html, 'This draft was changed in another tab or window.', 'Nothing you sent was saved.', 'Three days.');
            $this->assertStringNotContainsString('From the old page.', $html);
        }

        $this->post(route('sales.estimates.drafts.issue', $draft), ['version' => '1'])->assertStatus(409);
        $this->assertSame($before, $this->everyRow());
    }

    public function test_a_draft_is_discarded_and_a_discarded_or_an_issued_one_has_no_form(): void
    {
        $draft = $this->draft();
        $this->post(route('sales.estimates.drafts.update', $draft), ['action' => 'discard'])->assertRedirect(route('sales.estimates'))->assertSessionHas('status', 'The draft was discarded.');
        $this->assertPageSays($this->page('sales.estimates'), 'The draft was discarded.', 'No estimates yet');
        $this->assertSame(0, EstimateDraft::query()->count());
        $this->get(route('sales.estimates.drafts.edit', $draft->id))->assertNotFound();

        $draft = $this->draft();
        $estimate = app(Estimates::class)->issue($draft);

        foreach (['edit', 'confirm', 'preview'] as $page) {
            $this->get(route("sales.estimates.drafts.{$page}", $draft))->assertRedirect(route('sales.estimates.show', $estimate));
        }

        foreach (['save', 'discard', 'issue'] as $action) {
            $this->post(route('sales.estimates.drafts.update', $draft), $this->form(['version' => '1']) + ['action' => $action])->assertRedirect(route('sales.estimates.show', $estimate));
        }

        $this->assertSame([1, 1], [EstimateDraft::query()->count(), Estimate::query()->count()]);
    }

    public function test_the_preview_is_the_draft_with_its_band_and_is_not_kept(): void
    {
        $files = $this->filesKept();
        $response = $this->post(route('sales.estimates.drafts.store'), $this->form() + ['action' => 'preview']);
        $draft = EstimateDraft::query()->sole();
        $response->assertRedirect(route('sales.estimates.drafts.preview', $draft));
        $before = $this->everyRow();
        $pdf = $this->get(route('sales.estimates.drafts.preview', $draft))->assertOk()->assertHeader('Content-Type', 'application/pdf')->assertHeader('Content-Disposition', "inline; filename=\"estimate-draft-{$draft->id}.pdf\"");
        $words = $this->pdfWords((string) $pdf->getContent());
        $this->assertStringContainsString('Draft, not issued', $words);
        $this->assertStringContainsString('Action regulation', $words);
        $this->assertSame([$before, $files], [$this->everyRow(), $this->filesKept()]);
    }

    // Issuing ---------------------------------------------------------------------------------------------

    public function test_issuing_asks_once_with_the_number_and_twice_gives_the_same_estimate(): void
    {
        $response = $this->post(route('sales.estimates.drafts.store'), $this->form(['contact' => (string) $this->nobodyYet]) + ['action' => 'issue']);
        $draft = EstimateDraft::query()->sole();
        $response->assertRedirect(route('sales.estimates.drafts.confirm', $draft));
        $before = $this->everyRow();
        $html = $this->page('sales.estimates.drafts.confirm', $draft);
        $this->assertSame($before, $this->everyRow(), 'the question takes no number');
        $this->assertSame(['For' => 'Oxbrindle Village Hall', 'Estimate date' => 'February 3, 2027', 'Good until' => 'February 20, 2027', 'Total' => '$361.60'], $this->facts($html));
        $this->assertPageSays($html, 'Issue this estimate?', 'It takes the number EST-0001, the next in the estimate sequence.', 'It puts nothing in the books, and nothing is owed on it.', 'Issue as EST-0001');
        $this->assertStringNotContainsString('reads replaced', $html);

        $issue = route('sales.estimates.drafts.issue', $draft);
        $this->post($issue, ['version' => '1'])->assertSessionHas('issued', 'EST-0001');
        $estimate = Estimate::query()->sole();
        $this->assertPageSays($this->page('sales.estimates.show', $estimate), 'Issued as EST-0001. Its PDF is stored.');
        $before = [$this->everyRow(), $this->filesKept()];
        $this->post($issue, ['version' => '1'])->assertRedirect(route('sales.estimates.show', $estimate));
        $this->assertPageSays($this->page('sales.estimates.show', $estimate), 'This draft was issued already, as EST-0001.');
        $this->assertSame($before, [$this->everyRow(), $this->filesKept()]);
        $this->assertFalse(Contact::query()->findOrFail($this->nobodyYet)->is_customer, 'an estimate makes nobody a customer');
    }

    // An estimate's page ----------------------------------------------------------------------------------

    public function test_an_open_estimates_page_is_the_document_with_what_may_happen_next(): void
    {
        $estimate = $this->estimate(['contact' => (string) $this->nobodyYet]);
        $html = $this->page('sales.estimates.show', $estimate);
        $this->assertSame(['For' => 'Oxbrindle Village Hall Not a customer yet', 'Estimate date' => 'February 3, 2027', 'Good until' => 'February 20, 2027', 'Issued' => 'February 3, 2027 by Owner'], $this->facts($html));
        $this->assertStringContainsString('href="'.route('contacts.show', $this->nobodyYet).'"', $html);
        $this->assertStringContainsString('<span class="chip accent">Open</span>', $html);
        $this->assertSame([['Action regulation', '4020 Repairs and regulation', 'Not taxable', '1', '340.00', '340.00'], ['Key bushings', '4030 Parts sold', 'Taxable', '2', '10.00', '20.00']], array_map(static fn (array $row): array => [$row[0], preg_replace('/\s+/', ' ', $row[1]), ...array_slice($row, 2)], $this->tableRows($html, 'The lines of EST-0001')));
        $this->assertSame(['Subtotal' => '360.00', 'Sales tax 8% on $20.00' => '1.60', 'Total' => '361.60'], $this->facts($html, 'doc-totals'));
        $this->assertSame([['Action regulation', 'Not invoiced', '340.00'], ['Key bushings', 'Not invoiced', '20.00']], $this->tableRows($html, 'Each line of EST-0001'));
        $this->assertSame(['Total before tax' => '360.00', 'Invoiced so far' => '0.00', 'Left to invoice' => '360.00'], $this->facts($html, 'doc-totals', 1));
        $this->assertSame(['Record an answer', 'Replace'], $this->actions($html));
        $this->assertPageSays($html, 'Work on the hall piano.', 'Notes: It takes two days.', 'Terms: Invoiced when it is done.', InvoicePdfs::ESTIMATE_TAX_SENTENCE, 'nothing is sent to Oxbrindle Village Hall.', 'Issued estimates are final: nothing changes them.');
        $this->assertStringContainsString("Here is estimate EST-0001 for \$361.60, good until February 20, 2027. The PDF is attached.\n\nOwner\n", html_entity_decode($html));
        $this->assertStringNotContainsString('Make an invoice', $html, 'there is no page to choose lines on yet');
        $this->assertStringNotContainsString('Every answer recorded', $html);
    }

    public function test_an_estimate_with_nothing_optional_says_less(): void
    {
        $line = $this->form()['lines'][1];
        $html = $this->page('sales.estimates.show', $this->estimate(['good_until' => '', 'introduction' => '', 'notes' => '', 'terms' => '', 'lines' => [1 => $line]]));
        $this->assertSame('Not given', $this->facts($html)['Good until']);
        $this->assertStringNotContainsString(InvoicePdfs::ESTIMATE_TAX_SENTENCE, html_entity_decode($html, ENT_QUOTES));
        $this->assertStringNotContainsString('<strong>Notes</strong>', $html);
        $this->assertStringContainsString('for $340.00. The PDF is attached.', $html);
    }

    public function test_answers_are_all_kept_on_the_page_and_the_last_one_counts(): void
    {
        $estimate = $this->estimate();
        $this->answer($estimate, 'accepted', '2027-02-10', 'By phone');
        $html = $this->page('sales.estimates.show', $estimate);
        $this->assertSame('Accepted on February 10, 2027 By phone', $this->facts($html)['Answer']);
        $this->assertStringContainsString('<span class="chip ok">Accepted</span>', $html);
        $this->assertStringNotContainsString('Every answer recorded', $html);
        $this->assertPageSays($html, 'If the customer changes their mind. The answer recorded last counts, and the earlier one is kept.');

        // The one recorded last counts, though its date is earlier; while it stands, nothing is left to invoice.
        $this->answer($estimate, 'declined', '2027-02-05');
        $html = $this->page('sales.estimates.show', $estimate);
        $this->assertSame('Declined on February 5, 2027', $this->facts($html)['Answer']);
        $this->assertSame([['Accepted', 'Feb 10, 2027', 'By phone', 'Feb 3, 2027 by Owner'], ['Declined Counts', 'Feb 5, 2027', 'None', 'Feb 3, 2027 by Owner']], $this->tableRows($html, 'The answers to EST-0001'));
        $this->assertSame('None', $this->facts($html, 'doc-totals', 1)['Left to invoice']);
        $this->assertSame(['Record an answer', 'Replace'], $this->actions($html));

        $this->answer($estimate, 'withdrawn');
        $html = $this->page('sales.estimates.show', $estimate);
        $this->assertStringContainsString('<span class="chip off">Withdrawn</span>', $html);
        $this->assertPageSays($html, 'Nothing is left to invoice while it reads withdrawn.');
    }

    public function test_an_estimate_out_of_date_says_since_when_and_still_takes_everything(): void
    {
        $estimate = $this->estimate();
        $this->travelTo('2027-02-20 12:00:00');
        $this->assertStringNotContainsString('Out of date since', $this->page('sales.estimates.show', $estimate), 'it stands on its last day');
        $this->travelTo('2027-02-21 12:00:00');
        $html = $this->page('sales.estimates.show', $estimate);
        $this->assertPageSays($html, 'Out of date since February 21, 2027. It was good until February 20, 2027 and no answer is recorded. It can still be accepted: record the answer, or replace it with a new offer.');
        $this->assertStringContainsString('<span class="chip warn">Out of date</span>', $html);
        $this->assertSame(['Record an answer', 'Replace'], $this->actions($html));
        $this->assertSame('360.00', $this->facts($html, 'doc-totals', 1)['Left to invoice']);
    }

    public function test_a_replaced_estimate_names_the_other_and_takes_nothing_more(): void
    {
        $old = $this->estimate();
        $this->answer($old, 'accepted');
        $new = $this->replaced($old);
        $html = $this->page('sales.estimates.show', $old);
        $this->assertPageSays($html, 'Replaced by EST-0002 on February 3, 2027. It takes no answer and no invoice any more: use EST-0002. It keeps its number and its stored PDF.');
        $this->assertSame(['EST-0002', 'Accepted on February 3, 2027'], [$this->facts($html)['Replaced by'], $this->facts($html)['Answer']]);
        $this->assertStringContainsString('<span class="chip off">Replaced by EST-0002</span>', $html);
        $this->assertSame([], $this->actions($html));

        foreach (['Left to invoice', 'What can happen next', route('sales.estimates.answer', $old), route('sales.estimates.replace', $old)] as $not) {
            $this->assertStringNotContainsString($not, $html);
        }

        $this->assertStringContainsString('Download PDF', $html);
        $this->assertSame('EST-0001', $this->facts($this->page('sales.estimates.show', $new))['Replaces']);
        $this->get(route('sales.estimates.answer', $old))->assertRedirect(route('sales.estimates.show', $old));
    }

    public function test_the_lines_say_where_they_went_and_replace_is_off_while_one_is_invoiced(): void
    {
        $estimate = $this->estimate();
        $this->travelTo('2027-02-05 12:00:00');
        $draft = app(EstimateCopies::class)->toInvoiceDraft($estimate, [2], false, md5('parts'));
        $html = $this->page('sales.estimates.show', $estimate);
        $this->assertSame(['Key bushings', 'An invoice draft of February 5, 2027', '20.00'], $this->tableRows($html, 'Each line of EST-0001')[1]);
        $this->assertStringContainsString('href="'.route('sales.drafts.edit', $draft).'"', $html);
        $this->assertSame(['Total before tax' => '360.00', 'Invoiced so far' => '20.00', 'Of it on an invoice draft, not issued yet' => '20.00', 'Left to invoice' => '340.00'], $this->facts($html, 'doc-totals', 1));
        $this->assertSame(['Record an answer', 'Not available now'], $this->actions($html));
        $this->assertPageSays($html, 'Replace is not available: a line of EST-0001 is on an invoice draft. For more work, write a new estimate.');

        $first = app(Invoices::class)->issue($draft);
        $again = app(EstimateCopies::class)->toInvoiceDraft($estimate, [2], true, md5('parts again'));
        $second = app(Invoices::class)->issue($again);
        $html = $this->page('sales.estimates.show', $estimate);
        $this->assertSame("{$first->number}; {$second->number}", $this->tableRows($html, 'Each line of EST-0001')[1][1]);
        $this->assertPageSays($html, "a line of EST-0001 is on {$first->number} and {$second->number}.");
        $this->assertSame('20.00', $this->facts($html, 'doc-totals', 1)['Invoiced so far'], 'taken twice, it counts once');

        // Stale, the button is refused in the service's words, on the page as it now is.
        $before = $this->everyRow();
        $html = (string) $this->post(route('sales.estimates.replace', $estimate), ['form_key' => (string) Str::uuid()])->assertStatus(422)->getContent();
        $this->assertPageSays($html, 'EST-0001 wasn\'t replaced.', 'so it is not replaced. For more work, write a new estimate.');
        $this->assertSame($before, $this->everyRow());

        foreach ([$first, $second] as $index => $invoice) {
            app(DocumentVoids::class)->voidInvoice($invoice, '2027-02-05', 'A mistake', md5("void {$index}"));
        }

        $html = $this->page('sales.estimates.show', $estimate);
        $this->assertSame("Not invoiced {$first->number} is void since February 5, 2027: it no longer counts. {$second->number} is void since February 5, 2027: it no longer counts.", $this->tableRows($html, 'Each line of EST-0001')[1][1]);
        $this->assertSame('360.00', $this->facts($html, 'doc-totals', 1)['Left to invoice']);
        $this->assertSame(['Record an answer', 'Replace'], $this->actions($html));
    }

    public function test_a_rest_below_zero_is_in_brackets(): void
    {
        $line = $this->form()['lines'][1];
        $estimate = $this->estimate(['lines' => [1 => $line, 2 => ['description' => 'Less for the choir', 'unit_price' => '-40.00'] + $line]]);
        app(EstimateCopies::class)->toInvoiceDraft($estimate, [1], false, md5('all but the discount'));
        $this->assertSame('(40.00)', $this->facts($this->page('sales.estimates.show', $estimate), 'doc-totals', 1)['Left to invoice']);
        $this->assertSame('−40.00', $this->tableRows($this->page('sales.estimates'), 'Estimates, newest first')[0][5]);
    }

    public function test_an_exempt_contacts_estimate_says_why_there_is_no_tax(): void
    {
        $exempt = Contact::query()->where('tax_exempt', true)->whereNull('retired_at')->firstOrFail();
        $html = $this->page('sales.estimates.show', $this->estimate(['contact' => (string) $exempt->id]));
        $this->assertPageSays($html, "Sales tax: none, {$exempt->name} is tax-exempt", 'Tax-exempt.', 'Printed on the estimate.');
        $this->assertStringNotContainsString('An invoice for this work uses', $html);
    }

    // The answer's form -----------------------------------------------------------------------------------

    public function test_an_answer_is_recorded_at_once_and_the_same_form_sent_twice_records_one(): void
    {
        $estimate = $this->estimate();
        $html = $this->page('sales.estimates.answer', $estimate);
        $this->assertSame(['Estimate date' => 'February 3, 2027', 'Good until' => 'February 20, 2027', 'Total' => '$361.60'], array_slice($this->facts($html), 1));
        $xpath = new DOMXPath($this->loadHtml($html));
        $this->assertSame([3.0, 0.0, '2027-02-03'], [$xpath->evaluate('count(//input[@type="radio"])'), $xpath->evaluate('count(//input[@checked])'), $xpath->evaluate('string(//*[@id="an-date"]/@value)')]);
        // What the page itself holds is sent, and only what a person types over it.
        $key = $xpath->evaluate('string(//main//form[@aria-label="The answer"]//input[@name="key"]/@value)');
        $form = array_filter(['key' => $key]) + ['answer' => 'accepted', 'date' => '2027-02-03', 'note' => 'By phone'];

        $this->post(route('sales.estimates.answer.store', $estimate), $form)->assertRedirect(route('sales.estimates.show', $estimate));
        $this->assertPageSays($this->page('sales.estimates.show', $estimate), 'Recorded: accepted on February 3, 2027.');
        $before = $this->everyRow();
        $this->post(route('sales.estimates.answer.store', $estimate), $form)->assertRedirect(route('sales.estimates.show', $estimate));
        $this->assertPageSays($this->page('sales.estimates.show', $estimate), 'This form was sent already. The answer was recorded once; nothing new was recorded.');
        $this->assertSame($before, $this->everyRow());
        $this->assertSame(1, EstimateAnswer::query()->count());

        // Sent once more after it was replaced, it still gives the first answer (R253).
        $this->replaced($estimate);
        $this->post(route('sales.estimates.answer.store', $estimate), $form)->assertRedirect(route('sales.estimates.show', $estimate));
        $this->assertSame(1, EstimateAnswer::query()->count());
    }

    public function test_an_answer_that_is_refused_says_why_on_the_form_and_keeps_what_was_typed(): void
    {
        $estimate = $this->estimate();
        $url = route('sales.estimates.answer.store', $estimate);
        $before = $this->everyRow();
        $refused = fn (array $form): array => $this->refusals($this->post($url, $form + ['answer' => 'accepted', 'date' => '2027-02-03', 'note' => 'By post']), 'The answer wasn\'t recorded.');
        $this->assertSame(['an-answer' => 'Choose the answer: accepted, declined or withdrawn.', 'an-date' => 'The answer needs a date.'], $refused(['answer' => '', 'date' => '']));
        $this->assertSame(['an-date' => 'Give a date as YYYY-MM-DD.'], $refused(['date' => 'today']));
        $this->assertSame(['an-date' => 'The answer\'s date, February 2, 2027, is before the date of EST-0001, February 3, 2027.'], $refused(['date' => '2027-02-02']));
        $this->assertSame(['an-note' => 'The note is at most 500 characters.'], $refused(['note' => str_repeat('n', 501)]));
        $key = md5('kept');
        $html = (string) $this->post($url, ['answer' => 'withdrawn', 'date' => '2027-02-02', 'note' => 'By post', 'key' => $key])->getContent();
        $this->assertMatchesRegularExpression('/value="withdrawn"[^>]* checked/', $html);
        $this->assertStringContainsString('value="By post"', $html);
        $this->assertStringContainsString('value="'.$key.'"', $html);
        $this->assertSame($before, $this->everyRow());

        $this->replaced($estimate);
        $html = (string) $this->post($url, ['answer' => 'accepted', 'date' => '2027-02-03'])->assertStatus(422)->getContent();
        $this->assertPageSays($html, 'EST-0001 was replaced by EST-0002, so it takes no answer. Record the answer on EST-0002.');
        $this->assertSame(0, EstimateAnswer::query()->count());
    }

    public function test_an_estimate_dated_later_is_answered_on_its_own_date_at_the_earliest(): void
    {
        $this->assertStringContainsString('name="date" value="2027-02-18"', $this->page('sales.estimates.answer', $this->estimate(['estimate_date' => '2027-02-18'])));
    }

    // Replacing -------------------------------------------------------------------------------------------

    public function test_replace_starts_one_draft_filled_from_the_estimate_and_opens_its_form(): void
    {
        $old = $this->estimate();
        $xpath = new DOMXPath($this->loadHtml($this->page('sales.estimates.show', $old)));
        $key = $xpath->evaluate('string(//form[@action="'.route('sales.estimates.replace', $old).'"]//input[@name="form_key"]/@value)');
        $this->travelTo('2027-02-05 12:00:00');
        $this->post(route('sales.estimates.replace', $old), ['form_key' => $key])->assertRedirect();
        $draft = EstimateDraft::query()->whereNull('issued_estimate_id')->sole();
        $this->assertSame($old->id, $draft->replaces_estimate_id);
        $before = $this->everyRow();
        $this->post(route('sales.estimates.replace', $old), ['form_key' => $key])->assertRedirect(route('sales.estimates.drafts.edit', $draft));
        $this->post(route('sales.estimates.replace', $old), [])->assertRedirect(route('sales.estimates.show', $old));
        $this->post(route('sales.estimates.replace', $old), ['form_key' => ['x']])->assertRedirect(route('sales.estimates.show', $old));
        $this->assertSame($before, $this->everyRow(), 'twice, and without a key, nothing more is started');

        $html = $this->page('sales.estimates.drafts.edit', $draft);
        $this->assertPageSays($html, 'This estimate replaces EST-0001. It started with the customer, introduction, lines, notes and terms of EST-0001: change what is different. EST-0001 stays open until this one is issued, and then reads replaced.');
        $this->assertStringContainsString('name="estimate_date" value="2027-02-05"', $html);
        $this->assertStringContainsString('name="good_until" value=""', $html);
        $this->assertPageSays($html, 'Work on the hall piano.', 'Key bushings');

        // For someone else it is refused at the field, and what was saved stays.
        $form = $this->form(['version' => '1', 'contact' => (string) $this->nobodyYet]) + ['action' => 'save'];
        $this->assertSame(['d-for'], array_keys($this->refusals($this->post(route('sales.estimates.drafts.update', $draft), $form), 'This draft wasn\'t saved.')));

        $this->answer($old, 'declined');
        $this->assertPageSays($this->page('sales.estimates.drafts.edit', $draft), 'EST-0001 stays declined until this one is issued');
        $this->assertPageSays($this->page('sales.estimates.drafts.confirm', $draft), 'EST-0001 then reads replaced by EST-0002, and takes no answer and no invoice any more.');
        $this->post(route('sales.estimates.drafts.issue', $draft), ['version' => '1'])->assertSessionHas('issued', 'EST-0002');
        $this->assertPageSays($this->page('sales.estimates.show', $draft->fresh()->issued_estimate_id), 'Issued as EST-0002. Its PDF is stored. EST-0001 now reads replaced by EST-0002.');
    }

    public function test_the_second_of_two_drafts_for_one_estimate_is_refused_by_name_and_can_be_discarded(): void
    {
        $old = $this->estimate();
        $late = app(EstimateDrafts::class)->replacing($old);
        $this->replaced($old);
        $this->assertPageSays($this->page('sales.estimates.drafts.edit', $late), 'EST-0001 was replaced by EST-0002 since, so this draft can\'t be issued.');
        $html = (string) $this->post(route('sales.estimates.drafts.issue', $late), ['version' => '1'])->assertStatus(422)->getContent();
        $this->assertPageSays($html, 'This estimate wasn\'t issued.', 'EST-0001 was replaced by EST-0002 already. To change the offer again, replace EST-0002.');
        $html = (string) $this->post(route('sales.estimates.replace', $old), ['form_key' => (string) Str::uuid()])->assertStatus(422)->getContent();
        $this->assertPageSays($html, 'EST-0001 wasn\'t replaced.', 'To change the offer again, replace EST-0002.');
        $this->post(route('sales.estimates.drafts.update', $late), ['action' => 'discard'])->assertRedirect(route('sales.estimates'));
        $this->assertSame(2, EstimateDraft::query()->count());
    }

    // The PDF ---------------------------------------------------------------------------------------------

    public function test_the_pdf_is_the_stored_file_and_is_never_made_again(): void
    {
        $pdfs = $this->app->instance(InvoicePdfs::class, app(InvoicePdfs::class));
        $estimate = $this->estimate();
        $made = $pdfs->renders;
        $this->assertGreaterThan(0, $made);
        $print = $this->get(route('sales.estimates.pdf', $estimate))->assertOk()->assertHeader('Content-Type', 'application/pdf')->assertHeader('Content-Disposition', 'inline; filename="EST-0001.pdf"');
        $this->assertSame($estimate->pdf_sha256, hash('sha256', (string) $print->getContent()));
        $this->get(route('sales.estimates.pdf', ['estimate' => $estimate, 'download' => 1]))->assertOk()->assertHeader('Content-Disposition', 'attachment; filename="EST-0001.pdf"');
        $this->page('sales.estimates.show', $estimate);
        $this->assertSame($made, $pdfs->renders);
    }

    public function test_a_missing_pdf_is_said_and_nothing_is_offered_in_its_place(): void
    {
        $estimate = $this->estimate();
        $this->assertTrue(DocumentStore::store()->delete($estimate->pdf_sha256));
        $files = $this->filesKept();
        $this->get(route('sales.estimates.pdf', $estimate))->assertRedirect(route('sales.estimates.show', $estimate));
        $html = $this->page('sales.estimates.show', $estimate);
        $this->assertPageSays($html, 'The stored PDF of EST-0001 is missing or has changed.', 'Download and Print are off until the stored file is put back.');
        $this->assertStringNotContainsString(route('sales.estimates.pdf', $estimate), $html);
        $this->assertSame($files, $this->filesKept());
    }

    // Who may ---------------------------------------------------------------------------------------------

    /** @return list<array{string, string, mixed}> method, route, what it is opened with */
    private function addresses(): array
    {
        $estimate = $this->estimate();
        $draft = $this->draft();

        return [
            ['get', 'sales.estimates', []], ['get', 'sales.estimates.show', $estimate], ['get', 'sales.estimates.pdf', $estimate],
            ['get', 'sales.estimates.drafts.create', []], ['post', 'sales.estimates.drafts.store', []], ['get', 'sales.estimates.drafts.edit', $draft], ['post', 'sales.estimates.drafts.update', $draft],
            ['get', 'sales.estimates.drafts.confirm', $draft], ['post', 'sales.estimates.drafts.issue', $draft], ['get', 'sales.estimates.drafts.preview', $draft],
            ['get', 'sales.estimates.answer', $estimate], ['post', 'sales.estimates.answer.store', $estimate], ['post', 'sales.estimates.replace', $estimate],
        ];
    }

    public function test_every_address_asks_who_it_is_and_writes_nothing_for_anyone_else(): void
    {
        $addresses = $this->addresses();
        $before = $this->everyRow();
        $forms = $this->form(['version' => '1', 'action' => 'issue', 'answer' => 'accepted', 'date' => '2027-02-03']);
        $this->app['auth']->forgetGuards();
        $this->flushSession();

        foreach ($addresses as [$method, $route, $with]) {
            $this->{$method}(route($route, $with), ...($method === 'post' ? [$forms] : []))->assertRedirect(route('login'));
        }

        $this->assertSame($before, $this->everyRow());
        $this->actingAs(User::query()->forceCreate(['id' => 2, 'name' => 'Someone else', 'email' => 'else@example.test', 'password' => 'not-a-real-hash']));
        $before = $this->everyRow();

        foreach ($addresses as [$method, $route, $with]) {
            $this->{$method}(route($route, $with), ...($method === 'post' ? [$forms] : []))->assertForbidden();
        }

        $this->assertSame($before, $this->everyRow());
    }

    public function test_opening_every_page_writes_nothing(): void
    {
        $addresses = $this->addresses();
        $before = [$this->everyRow(), $this->filesKept()];

        foreach ($addresses as [$method, $route, $with]) {
            $method === 'post' ?: $this->get(route($route, $with))->assertOk();
        }

        $this->assertSame($before, [$this->everyRow(), $this->filesKept()]);
        $this->assertCount(13, $addresses);
        $this->assertSame(0, DB::table('ledger_entries')->where('source_type', 'like', '%estimate%')->count());
    }
}
