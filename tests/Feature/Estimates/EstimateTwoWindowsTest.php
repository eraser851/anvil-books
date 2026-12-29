<?php

namespace Tests\Feature\Estimates;

use App\Estimates\EstimateReader;
use App\Estimates\EstimatesCheck;
use App\Invoicing\InvoiceDrafts;
use App\Invoicing\Invoices;
use App\Models\Estimate;
use App\Models\EstimateDraft;
use App\Models\EstimateInvoicing;
use App\Models\Invoice;
use App\Models\InvoiceDraft;
use Closure;
use DOMXPath;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\SendsEstimateForms;
use Tests\Support\SetsUpLarkspurInvoicing;
use Tests\Support\SnapshotsBooks;
use Tests\TestCase;

/**
 * "No line is invoiced twice without a tick", through the pages: every way
 * there is to get a line of an estimate onto a second invoice draft without
 * ticking "Take a line again that is invoiced already" is tried, most of them
 * from a window opened before the first copy and sent after it. Each is refused
 * with nothing written, or gives the first draft again. With them, the other
 * pairs of windows an estimate has: an answer, a changed offer, a draft saved
 * twice and the question before an estimate is issued. In the manner of
 * Recurring\TwoWindowsTest; EstimatesTwoProcessTest sends pairs at one moment
 * from two processes, which needs a server.
 *
 * One way is known to get through, and it is older than estimates: a "Void and
 * copy" sent for an invoice that is void already (the last three tests).
 */
class EstimateTwoWindowsTest extends TestCase
{
    use RunsOnEngines;
    use SendsEstimateForms;
    use SetsUpLarkspurInvoicing;
    use SnapshotsBooks;

    private Estimate $estimate;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpLarkspurInvoicing();
        $this->travelTo('2027-02-03 12:00:00');
        $this->estimate = $this->estimate();
    }

    /** The fields the form that is sent to $action holds, as a browser would send them. @return array<string, mixed> */
    private function fields(string $html, string $action): array
    {
        $xpath = new DOMXPath($this->loadHtml($html));
        $pairs = [];

        foreach ($xpath->query("//main//form[@action='{$action}']//*[@name][self::textarea or self::select or (self::input and (not(@type='checkbox' or @type='radio') or @checked))]") as $field) {
            /** @var \DOMElement $field */
            $value = match ($field->tagName) {
                'textarea' => $field->textContent,
                'select' => (string) $xpath->query('.//option[@selected]', $field)->item(0)?->getAttribute('value'),
                default => $field->getAttribute('value'),
            };
            $pairs[] = rawurlencode($field->getAttribute('name')).'='.rawurlencode($value);
        }

        parse_str(implode('&', $pairs), $fields);
        unset($fields['_token']);
        $this->assertNotSame([], $fields, "a form for {$action} is on the page");

        return $fields;
    }

    /**
     * Open a window as far as its last button, which is what is returned.
     *
     * @param  array<string, mixed>  $typed
     * @return Closure(): TestResponse<Response>
     */
    private function window(string $what, Estimate|EstimateDraft|Invoice $of, array $typed = []): Closure
    {
        [$page, $url] = match ($what) {
            'copy' => ['sales.estimates.copy', route('sales.estimates.copy.store', $of)],
            'answer' => ['sales.estimates.answer', route('sales.estimates.answer.store', $of)],
            'replace' => ['sales.estimates.show', route('sales.estimates.replace', $of)],
            'draft' => ['sales.estimates.drafts.edit', route('sales.estimates.drafts.update', $of)],
            'issue' => ['sales.estimates.drafts.confirm', route('sales.estimates.drafts.issue', $of)],
            'void' => ['sales.invoice.void', route('sales.invoice.void.store', $of)],
        };
        $form = array_replace($this->fields($this->page($page, $of), $url), $typed);

        if ($what === 'void') {
            $question = (string) $this->post($url, $form + ['step' => 'check'])->assertOk()->getContent();
            $form = $this->fields($question, $url) + ['step' => 'confirm'];
        }

        return fn (): TestResponse => $this->post($url, $form);
    }

    /** @param Closure(): mixed $does */
    private function writesNothing(Closure $does): void
    {
        $before = [$this->everyRow(), $this->filesKept()];
        $does();
        $this->assertSame($before, [$this->everyRow(), $this->filesKept()], 'it wrote something');
    }

    /** The first copy of a line, through the page. */
    private function firstCopy(int $line = 1): InvoiceDraft
    {
        $this->window('copy', $this->estimate, ['lines' => [(string) $line]])()->assertRedirect();

        return InvoiceDraft::query()->orderByDesc('id')->firstOrFail();
    }

    /** Each line is on this many drafts and invoices that stand, and the check of the estimates finds nothing. @param list<int> $places */
    private function assertPlaces(array $places): void
    {
        $this->assertSame($places, array_map(static fn ($line): int => count($line->on), app(EstimateReader::class)->of($this->estimate->refresh())->lines));
        $this->assertSame([], app(EstimatesCheck::class)->run());
    }

    // A line taken once ------------------------------------------------------------------------------------

    public function test_two_choosing_pages_opened_before_the_first_copy_give_one(): void
    {
        [$one, $two] = [$this->window('copy', $this->estimate), $this->window('copy', $this->estimate)];
        $one()->assertRedirect();
        $draft = InvoiceDraft::query()->sole();

        $this->writesNothing(function () use ($one, $two, $draft): void {
            $one()->assertRedirect(route('sales.drafts.edit', $draft));

            // The second asks for the tick. It is on the page drawn again, not ticked, and without it nothing is ever made.
            for ($sent = 1; $sent <= 2; $sent++) {
                $this->assertPageSays((string) $two()->assertStatus(422)->getContent(), 'No draft was made.', 'Tick this to invoice "Action regulation" and "Key bushings" a second time, or leave those lines out.');
            }

            $again = $this->fields((string) $two()->getContent(), route('sales.estimates.copy.store', $this->estimate));
            $this->assertArrayNotHasKey('again', $again);
            $this->post(route('sales.estimates.copy.store', $this->estimate), $again)->assertStatus(422);
        });
        $this->assertPlaces([1, 1]);
    }

    public function test_a_line_stays_taken_whatever_becomes_of_its_draft_and_invoice(): void
    {
        // Opened now, sent after each thing that may happen to the first copy.
        $old = $this->window('copy', $this->estimate, ['lines' => ['1']]);
        $draft = $this->firstCopy();
        $this->writesNothing(fn () => $old()->assertStatus(422));

        // Its line typed over, and then the other one's words put in its place.
        foreach ([['description' => 'Something else', 'quantity' => '3', 'unit_price' => '1.00'], ['description' => 'Key bushings', 'quantity' => '2', 'unit_price' => '10.00']] as $line) {
            $form = $this->fields($this->page('sales.drafts.edit', $draft), route('sales.drafts.update', $draft));
            $form['lines'][1] = $line + $form['lines'][1];
            $this->post(route('sales.drafts.update', $draft), $form + ['action' => 'save'])->assertRedirect();
            $this->writesNothing(fn () => $old()->assertStatus(422));
        }

        $this->post(route('sales.drafts.issue', $draft), ['version' => (string) $draft->refresh()->version])->assertRedirect();
        $invoice = Invoice::query()->orderByDesc('id')->firstOrFail();
        $this->writesNothing(fn () => $old()->assertStatus(422));

        // "Void and copy" keeps the line, on the copy; and sent again it makes no second one.
        $void = $this->window('void', $invoice, ['date' => '2027-02-03', 'reason' => 'A wrong price', 'copy' => '1']);
        $void()->assertRedirect();
        $copy = InvoiceDraft::query()->where('copied_from_invoice_id', $invoice->id)->sole();
        $this->writesNothing(function () use ($old, $void, $copy): void {
            $old()->assertStatus(422);
            $void()->assertRedirect(route('sales.drafts.edit', $copy));
        });
        $corrected = app(Invoices::class)->issue($copy);
        $this->writesNothing(function () use ($old, $void): void {
            $old()->assertStatus(422);
            $void()->assertRedirect();
        });
        $this->assertPlaces([1, 0]);

        // Only a void with no copy leaves the line to be taken, once, and by one window.
        $this->window('void', $corrected, ['date' => '2027-02-03', 'reason' => 'Not to be done', 'copy' => '0'])()->assertRedirect();
        $this->assertPlaces([0, 0]);
        [$one, $two] = [$this->window('copy', $this->estimate, ['lines' => ['1']]), $old];
        $one()->assertRedirect();
        $this->writesNothing(fn () => $two()->assertStatus(422));
        $this->assertPlaces([1, 0]);
    }

    public function test_the_form_of_a_discarded_draft_makes_no_second_one_even_once_the_line_is_taken_again(): void
    {
        $first = $this->window('copy', $this->estimate, ['lines' => ['1']]);
        $first()->assertRedirect();
        $draft = InvoiceDraft::query()->sole();
        $edit = $this->fields($this->page('sales.drafts.edit', $draft), route('sales.drafts.update', $draft));
        $this->post(route('sales.drafts.update', $draft), ['action' => 'discard'] + $edit)->assertRedirect();
        $this->assertPlaces([0, 0]);
        $this->writesNothing(fn () => $first()->assertStatus(422));

        $this->firstCopy();
        $this->writesNothing(function () use ($first, $draft, $edit): void {
            $first()->assertStatus(422);
            // The discarded draft's own page, still open: there is nothing left to save, unless its number was given again.
            InvoiceDraft::query()->whereKey($draft->id)->exists() ?: $this->post(route('sales.drafts.update', $draft), ['action' => 'save'] + $edit)->assertNotFound();
        });
        $this->assertPlaces([1, 0]);
    }

    public function test_forged_lines_take_nothing_twice(): void
    {
        $this->firstCopy();
        $url = route('sales.estimates.copy.store', $this->estimate);
        $form = $this->fields($this->page('sales.estimates.copy', $this->estimate), $url);
        $this->assertSame(['2'], $form['lines'], 'only the line that is left is chosen');

        $this->writesNothing(function () use ($url, $form): void {
            foreach ([['1'], ['01'], ['2', '1'], ['1', '1'], ['2', '001']] as $lines) {
                $this->assertPageSays((string) $this->post($url, ['lines' => $lines] + $form)->assertStatus(422)->getContent(), '"Action regulation" is on an invoice draft of February 3, 2027 already.');
            }

            // What is no line's number, and a tick that is not the tick's own value.
            foreach ([['0'], ['3'], ['-1'], ['1.0'], [' 1'], ['1e0'], [['1']], '1'] as $lines) {
                $this->post($url, ['lines' => $lines] + $form)->assertStatus(422);
            }

            foreach (['0', 'on', 'true', ['1']] as $tick) {
                $this->post($url, ['lines' => ['1'], 'again' => $tick] + $form)->assertStatus(422);
            }
        });

        // A line named twice in one form is copied once.
        $this->post($url, ['lines' => ['2', '2', '02']] + $form)->assertRedirect();
        $this->assertSame([2, 1], [EstimateInvoicing::query()->count(), InvoiceDraft::query()->orderByDesc('id')->firstOrFail()->lines()->count()]);
        $this->assertPlaces([1, 1]);
    }

    // Two windows on an answer, an offer and a draft --------------------------------------------------------

    public function test_an_answers_form_or_a_copys_sent_after_the_estimate_was_replaced_is_refused(): void
    {
        $answer = $this->window('answer', $this->estimate, ['answer' => 'accepted']);
        $copy = $this->window('copy', $this->estimate);
        $replace = $this->window('replace', $this->estimate);
        $this->replaced($this->estimate);

        $this->writesNothing(function () use ($answer, $copy, $replace): void {
            $answer()->assertStatus(422)->assertSee('EST-0001 was replaced by EST-0002');
            $copy()->assertStatus(422)->assertSee('EST-0001 was replaced by EST-0002');
            $replace()->assertStatus(422)->assertSee('EST-0001 was replaced by EST-0002');
        });
        $this->assertPlaces([0, 0]);
    }

    public function test_a_changed_offer_is_not_issued_once_a_line_of_the_old_one_is_copied(): void
    {
        $this->window('replace', $this->estimate)()->assertRedirect();
        $draft = EstimateDraft::query()->orderByDesc('id')->firstOrFail();
        [$issue, $save] = [$this->window('issue', $draft), $this->window('draft', $draft, ['notes' => 'It takes three days.', 'action' => 'issue'])];
        $this->firstCopy();

        $this->writesNothing(fn () => $issue()->assertStatus(422)->assertSee('is on an invoice draft of February 3, 2027'));
        $save()->assertStatus(422)->assertSee('The draft is saved.');
        $this->assertSame([1, 'It takes three days.'], [Estimate::query()->count(), $draft->refresh()->notes]);
        $this->assertPlaces([1, 0]);
    }

    public function test_an_estimates_draft_open_in_two_windows_keeps_what_was_saved_first(): void
    {
        $draft = $this->draft();
        [$one, $two] = [$this->window('draft', $draft, ['notes' => 'From one window', 'action' => 'save']), $this->window('draft', $draft, ['notes' => 'From the other', 'action' => 'save'])];
        $one()->assertRedirect();
        $this->writesNothing(function () use ($one, $two): void {
            $two()->assertStatus(409)->assertDontSee('From the other');
            $one()->assertStatus(409);
        });
        $this->assertSame(['From one window', 2], [$draft->refresh()->notes, $draft->version]);
    }

    public function test_an_estimate_is_issued_only_as_its_question_showed_it_and_once(): void
    {
        $draft = $this->draft();
        $asked = $this->window('issue', $draft);
        $this->window('draft', $draft, ['notes' => 'Changed since', 'action' => 'save'])()->assertRedirect();
        $this->writesNothing(fn () => $asked()->assertStatus(409));
        $this->assertSame(1, Estimate::query()->count());

        [$one, $two] = [$this->window('issue', $draft->refresh()), $this->window('issue', $draft)];
        $one()->assertRedirect();
        $second = Estimate::query()->orderByDesc('id')->firstOrFail();
        $this->writesNothing(fn () => $two()->assertRedirect(route('sales.estimates.show', $second)));
        $this->assertSame(['EST-0002', 'Changed since'], [$second->number, $second->notes]);
    }

    // What is known to get through --------------------------------------------------------------------------

    /**
     * Known, and not a rule of estimates: DocumentVoids::voidAndCopy() (0.7)
     * makes its draft when an invoice was voided without one, if it is asked for
     * with the same date and reason. A window opened before a plain void and sent
     * after it does that. When a line of that invoice was copied again in the
     * meantime, the line is then on two drafts and no tick was asked. Both show
     * on the estimate and on the page that chooses lines; the line counts once.
     */
    public function test_a_void_and_copy_sent_after_a_void_makes_a_draft_as_it_always_has(): void
    {
        $invoice = app(Invoices::class)->issue($this->firstCopy());
        $typed = ['date' => '2027-02-03', 'reason' => 'A wrong price'];
        $old = $this->window('void', $invoice, $typed + ['copy' => '1']);
        $this->window('void', $invoice, $typed + ['copy' => '0'])()->assertRedirect();
        $this->assertPlaces([0, 0]);
        $this->firstCopy();
        $this->assertPlaces([1, 0]);

        $old()->assertRedirect();
        $this->assertPlaces([2, 0]);
        $this->assertSame(34000, app(EstimateReader::class)->of($this->estimate)->invoicedSoFar(), 'counted once');

        // With another reason it is refused, as a void of a void invoice is.
        $this->writesNothing(fn () => $this->post(route('sales.invoice.void.store', $invoice), ['key' => md5('another'), 'reason' => 'Another reason', 'copy' => '1', 'step' => 'confirm', 'date' => '2027-02-03'])->assertStatus(422));
    }

    /** The same, once the draft of a "Void and copy" was discarded and its form is sent again. */
    public function test_a_void_and_copy_sent_again_after_its_draft_was_discarded_makes_another_as_it_always_has(): void
    {
        $invoice = app(Invoices::class)->issue($this->firstCopy());
        $void = $this->window('void', $invoice, ['date' => '2027-02-03', 'reason' => 'A wrong price', 'copy' => '1']);
        $void()->assertRedirect();
        app(InvoiceDrafts::class)->discard(InvoiceDraft::query()->where('copied_from_invoice_id', $invoice->id)->sole());
        $this->assertPlaces([0, 0]);
        $this->firstCopy();
        $void()->assertRedirect();
        $this->assertPlaces([2, 0]);
    }

    /** And once the estimate was replaced, a line of it stands on a draft: `anvil:documents:check` says so. */
    public function test_a_void_and_copy_sent_after_a_void_and_a_replacement_is_found_by_the_check(): void
    {
        $invoice = app(Invoices::class)->issue($this->firstCopy());
        $typed = ['date' => '2027-02-03', 'reason' => 'A wrong price'];
        $old = $this->window('void', $invoice, $typed + ['copy' => '1']);
        $this->window('void', $invoice, $typed + ['copy' => '0'])()->assertRedirect();
        $this->replaced($this->estimate);
        $this->assertSame([], app(EstimatesCheck::class)->run());
        $old()->assertRedirect();
        $this->assertCount(1, app(EstimatesCheck::class)->run());
    }
}
