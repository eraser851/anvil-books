<?php

namespace Tests\Feature\Estimates;

use Anvil\Core\Money;
use App\Estimates\EstimateDrafts;
use App\Http\Books\Figures;
use App\Invoicing\InvoiceArithmetic;
use App\Invoicing\RequestKeys;
use App\Journal\JournalDrafts;
use App\Ledger\Dates;
use App\Models\Contact;
use App\Models\Estimate;
use App\Models\EstimateAnswer;
use App\Models\EstimateDraft;
use App\Models\EstimateInvoicing;
use App\Models\Invoice;
use App\Models\InvoiceDraft;
use App\Models\JournalDraft;
use App\Models\JournalDraftLine;
use DOMXPath;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\ReplaysLarkspurEstimates;
use Tests\Support\SendsTheMonthsForms;
use Tests\Support\SnapshotsBooks;
use Tests\TestCase;

/**
 * The two months of the estimates fixture done through the pages alone, as a
 * person would: the form, the question, the button. The estimates are written,
 * changed, issued, replaced and answered, their lines copied to invoice drafts,
 * and those changed, discarded and issued; and so is all the rest of the two
 * months, its two new contacts and its month close with it. Each form that has
 * a key is sent twice, the second time with nothing recorded, and every table
 * is then compared row by row with the same months replayed through the
 * services. The fixture's twenty attempts are made on the way, each refused or
 * answered in words, and write nothing. After it, the list and each estimate's
 * page say what expected.json says for the last day.
 *
 * Nothing of these months goes through a service. The months before them are
 * the earlier fixtures', which have tests like this one of their own.
 */
class EstimatesThroughThePagesTest extends TestCase
{
    use ReplaysLarkspurEstimates {
        estimateDraftFromTheFixture as private draftThroughTheService;
        changeEstimateDraftFromTheFixture as private changeThroughTheService;
        issueFromTheFixture as private issueThroughTheService;
        answerFromTheFixture as private answerThroughTheService;
        copyFromTheFixture as private copyThroughTheService;
        replayOfTheEstimates as private replayThroughTheServices;
        newContactFromTheFixture as private newContactThroughTheService;
        closeTheMonthFromTheFixture as private closeThroughTheService;
    }
    use RunsOnEngines;
    use SendsTheMonthsForms;
    use SnapshotsBooks;

    private bool $throughThePages = false;

    /** @var list<string> the events sent as forms */
    private array $sent = [];

    /** @var list<string> the attempts made on the pages */
    private array $tried = [];

    public function test_the_fixtures_estimates_done_through_the_pages_are_the_same_rows_and_the_pages_say_what_it_says(): void
    {
        $this->replayLarkspurEstimates();
        $this->assertSame([], $this->sent);
        $services = $this->everyTable();
        $this->migrateFreshOnTheSelectedEngine();

        $this->throughThePages = true;
        $attempts = [];

        foreach (self::estimatesFixture()['not_posted'] as $attempt) {
            $attempts[$attempt['after']][] = $attempt;
        }

        $this->replayLarkspurEstimates(after: function (array $event) use ($attempts): void {
            foreach ($attempts[$event['key']] ?? [] as $attempt) {
                $this->travelTo("{$attempt['attempted_on']} 12:00:00");
                $before = [$this->everyTable(), $this->filesKept()];
                $this->attempt($attempt);
                $this->assertSame($before, [$this->everyTable(), $this->filesKept()], "{$attempt['key']} writes nothing");
                $this->tried[] = $attempt['key'];
            }
        });
        $pages = $this->everyTable();
        $events = array_column(self::estimatesFixture()['events'], 'key');
        array_splice($events, (int) array_search('pay-rent-mar', $events, true) + 1, 0, ['close-feb-2028']);
        $this->assertSame($events, array_slice($this->sent, 2), 'every event, and the close, in the fixture\'s order, after the two new contacts');
        $this->assertCount(20, $this->tried);
        $this->assertEqualsCanonicalizing(array_column(self::estimatesFixture()['not_posted'], 'key'), $this->tried);
        $this->assertSame(array_keys($services), array_keys($pages));

        foreach ($services as $table => $rows) {
            $this->assertSame([[], []], [array_values(array_diff($rows, $pages[$table])), array_values(array_diff($pages[$table], $rows))], $table);
            $this->assertCount(count($rows), $pages[$table], $table);
        }

        $this->travelTo('2028-03-31 12:00:00');
        $this->assertTheListSaysTheFixture();
        $this->assertEachPageSaysTheFixture();
    }

    // What the pages say on the last day ------------------------------------------------------------------

    private function assertTheListSaysTheFixture(): void
    {
        $said = self::estimatesFixture('expected');
        $reads = $said['estimates_by_day']['2028-03-31'];
        $rows = [];

        foreach ($said['estimates'] as $estimate) {
            $now = $reads[$estimate['number']];
            $offered = in_array($now['reads'], ['open', 'accepted', 'out of date'], true);
            $rows[] = [$estimate['estimate_date'], 0, $estimate['id'], [
                $estimate['number'], $estimate['contact'], Figures::short($estimate['estimate_date']), $estimate['good_until'] === null ? 'Not given' : Figures::short($estimate['good_until']),
                self::plainCents($estimate['total']), $offered ? self::plainCents($now['rest']) : 'None', ucfirst($now['reads']),
            ]];
        }

        foreach ($said['estimate_drafts'] as $draft) {
            if ($draft['ends_as'] === 'open') {
                $rows[] = [$draft['estimate_date'], 1, $draft['id'], ["Draft, {$draft['contact']}", $draft['contact'], Figures::short($draft['estimate_date']), 'Not given', 'No lines yet', 'Not issued', 'Draft']];
            }
        }

        rsort($rows);
        $html = $this->opened('sales.estimates');
        $shown = $this->tableRows($html, 'Estimates, newest first');
        $this->assertSame(array_column($rows, 3), $shown);
        $this->assertPageSays($html, '8 estimates', 'What each one reads on March 31, 2028.');

        // The figures the plan's section P names, read off the page.
        $left = array_column($shown, 5, 0);
        ksort($left);
        $this->assertSame(['Draft, Westbrook Community Choir' => 'Not issued', 'EST-0001' => 'None', 'EST-0002' => '0.00', 'EST-0003' => 'None', 'EST-0004' => '370.00', 'EST-0005' => '0.00', 'EST-0006' => 'None', 'EST-0007' => '270.00'], $left);
    }

    private function assertEachPageSaysTheFixture(): void
    {
        $said = self::estimatesFixture('expected');
        $voids = [];

        foreach ($said['invoices'] as $invoice) {
            $invoice['void'] === null ?: $voids[$invoice['number']] = $invoice['void']['date'];
        }

        foreach ($said['estimates'] as $of) {
            $estimate = Estimate::query()->where('number', $of['number'])->sole();
            $now = $said['estimates_by_day']['2028-03-31'][$of['number']];
            $html = $this->opened('sales.estimates.show', $estimate);
            $facts = $this->figures($html, 'entry-facts');
            $this->assertStringContainsString($of['to_name'], $facts['For']);
            $this->assertSame([Figures::words($of['estimate_date']), $of['good_until'] === null ? 'Not given' : Figures::words($of['good_until']), Figures::words($of['issued_on']).' by Owner'], [$facts['Estimate date'], $facts['Good until'], $facts['Issued']]);
            $this->assertSame($of['replaces'], $facts['Replaces'] ?? null);
            $this->assertStringContainsString('>'.ucfirst($now['reads']).'</span>', $html);
            $this->assertPageSays($html, ...array_filter([$of['introduction'], $of['notes'], $of['terms']]));

            $this->assertSame(array_map(static fn (array $line): array => [$line['description'], $line['taxable'] ? 'Taxable' : 'Not taxable', InvoiceArithmetic::quantityText($line['quantity']), self::plainCents($line['unit_price']), self::plainCents($line['amount'])], $of['lines']),
                array_map(static fn (array $row): array => [$row[0], ...array_slice($row, 2)], $this->tableRows($html, "The lines of {$of['number']}")));
            $totals = $this->figures($html, 'doc-totals');
            $this->assertSame([self::plainCents($of['subtotal']), self::plainCents($of['total'])], [$totals['Subtotal'], $totals['Total']]);
            $this->assertSame($of['tax'] === 0 ? '0.00' : self::plainCents($of['tax']), array_values(array_filter($totals, static fn (string $name): bool => str_starts_with($name, 'Sales tax'), ARRAY_FILTER_USE_KEY))[0]);

            $answers = array_values(array_filter($said['estimate_answers'], static fn (array $answer): bool => $answer['estimate'] === $of['number']));
            $last = $answers === [] ? null : end($answers);
            $this->assertSame($last === null ? null : trim(ucfirst($last['answer']).' on '.Figures::words($last['date']).' '.$last['note']), $facts['Answer'] ?? null);

            if (str_starts_with($now['reads'], 'replaced')) {
                $this->assertStringNotContainsString('Invoiced and left', $html);

                continue;
            }

            $this->assertSame([self::plainCents($now['before_tax']), self::plainCents($now['invoiced_so_far']), in_array($now['reads'], ['declined', 'withdrawn'], true) ? 'None' : self::plainCents($now['rest'])], array_values($this->figures($html, 'doc-totals', 1)));

            foreach ($this->tableRows($html, "Each line of {$of['number']}") as $index => $row) {
                $line = $now['lines'][$index];
                $this->assertSame(self::plainCents($line['amount']), $row[2]);
                $line['on'] === [] ? $this->assertStringStartsWith('Not invoiced', $row[1]) : $this->assertSame(implode('; ', $line['on']), $row[1]);
            }

            if ($of['number'] === 'EST-0007') {
                $this->assertSame(['INV-1067' => '2028-03-22'], $voids);
                $this->assertPageSays($html, 'Not invoiced INV-1067 is void since March 22, 2028: it no longer counts.');
                $this->assertStringContainsString('href="'.route('sales.invoice', Invoice::query()->where('number', 'INV-1067')->sole()).'"', $html);
            }

            $pdf = $this->get(route('sales.estimates.pdf', $estimate))->assertOk();
            $this->assertSame($estimate->pdf_sha256, hash('sha256', (string) $pdf->getContent()));
        }
    }

    // The fixture's months, as a person does them ---------------------------------------------------------

    /** @param array<string, mixed> $event */
    private function replayOfTheEstimates(array $event): void
    {
        if (! $this->throughThePages) {
            if ($event['type'] === 'post_draft') {
                // "Post" on a journal draft's page saves the form and posts what was saved, so here the draft is saved first too.
                $draft = JournalDraft::query()->with('lines')->findOrFail($this->replayedDrafts[$event['draft_of']]);
                app(JournalDrafts::class)->update($draft, 1, Dates::plain((string) $draft->entry_date), $draft->memo, $draft->lines->map(static fn (JournalDraftLine $line): array => $line->only(['account_id', 'amount_minor', 'contact_id', 'memo']))->all());
            }

            $this->replayThroughTheServices($event);

            return;
        }

        $key = $event['key'];
        $this->sent[] = $key;

        match ($event['type']) {
            // Each of these is the trait's own case, and calls the methods below.
            'estimate_draft', 'change_estimate_draft', 'issue_estimate', 'answer', 'copy_to_invoice' => $this->replayThroughTheServices($event),
            'change_invoice_draft' => $this->changeTheInvoiceDraft($event),
            'discard_draft' => $this->discardOnItsPage($this->replayedDrafts[$event['draft_of']]),
            'issue_invoice' => $this->replayedInvoices[$key] = $this->issueOnItsQuestion($this->replayedDrafts[$event['draft_of']]),
            'post_draft' => $this->postOnItsPage($this->replayedDrafts[$event['draft_of']]),
            'make' => $this->makeFromTheList($event),
            'bill_payment' => $this->payOnItsForm($event),
            'transfer' => $this->transferOnItsForm($event),
            'payment' => $this->receiveOnItsForm($event),
            'tax_rate' => $this->addTheRate($event['rate']),
            'void' => $this->voidThroughThePages(route('sales.invoice.void', $this->replayedInvoices[$event['document']]), $event['date'], $event['reason'], md5($key)),
        };

        if ($event['type'] === 'make' && isset($event['draft'])) {
            $this->replayedDrafts[$key] = $this->replayedMakes[$key]->document->id;
        }
    }

    /** "Add a contact", with neither box ticked. @param array<string, mixed> $contact */
    protected function newContactFromTheFixture(array $contact): int
    {
        if (! $this->throughThePages) {
            return $this->newContactThroughTheService($contact);
        }

        $this->sent[] = $contact['name'];
        $form = array_map(strval(...), array_intersect_key($contact, array_flip(['name', 'email', 'phone', 'address', 'note']))) + $this->fieldsOf($this->opened('contacts.create'), 'The contact');
        $this->assertSame([false, false], [isset($form['customer']), isset($form['vendor'])]);
        $this->post(route('contacts.store'), $form)->assertRedirect();

        return Contact::query()->where('name', $contact['name'])->sole()->id;
    }

    /** @param array<string, mixed> $change */
    protected function closeTheMonthFromTheFixture(array $change): void
    {
        if (! $this->throughThePages) {
            $this->closeThroughTheService($change);

            return;
        }

        $this->sent[] = $change['key'];
        $this->post(route('close.store'), ['through' => $change['closed_through']])->assertRedirect(route('close'))->assertSessionHas('status', 'The books are closed through February 29, 2028.');
    }

    /** @param array<string, mixed> $rate */
    private function addTheRate(array $rate): void
    {
        $form = ['name' => $rate['name'], 'rate' => InvoiceArithmetic::percent($rate['rate_millionths']), 'starts_on' => $rate['starts_on']];
        $this->post(route('sales.tax.store'), $form)->assertRedirect(route('sales.tax'));
        $before = $this->everyTable();
        $this->post(route('sales.tax.store'), $form)->assertStatus(422);
        $this->assertNothingSince($before);
    }

    /** The copied draft's form, with the lines typed over. @param array<string, mixed> $event */
    private function changeTheInvoiceDraft(array $event): void
    {
        $draft = InvoiceDraft::query()->findOrFail($this->replayedDrafts[$event['draft_of']]);
        $html = $this->opened('sales.drafts.edit', $draft);
        $this->assertPageSays($html, 'Copied from the estimate EST-0005, for $222.05.', 'Fennimore Dance Studio is not a customer yet. Issuing this invoice makes them one.');
        $form = ['action' => 'save', 'lines' => $this->typedLines($event['changes']['lines'])] + $this->fieldsOf($html, 'Invoice draft');
        $url = route('sales.drafts.update', $draft);
        $this->post($url, $form)->assertRedirect(route('sales.drafts.edit', $draft));
        // Sent again it names the version before it, and is refused.
        $before = $this->everyTable();
        $this->post($url, $form)->assertStatus(409);
        $this->assertNothingSince($before);
    }

    /** "Make an invoice" on the estimate's page, the lines ticked, and the draft's form. @param array<string, mixed> $of */
    protected function copyFromTheFixture(array $of, string $key): InvoiceDraft
    {
        if (! $this->throughThePages) {
            return $this->copyThroughTheService($of, $key);
        }

        $estimate = Estimate::query()->findOrFail($this->replayedEstimates[$of['estimate']]);
        $url = route('sales.estimates.copy', $estimate);
        $this->assertStringContainsString('href="'.$url.'"', $this->opened('sales.estimates.show', $estimate));
        $response = $this->sendTwice($url, $this->copyForm($estimate, $of, $key));
        $draft = InvoiceDraft::query()->findOrFail(EstimateInvoicing::query()->where('request_key', md5($key))->firstOrFail()->invoice_draft_id);
        $response->assertRedirect(route('sales.drafts.edit', $draft));

        return $draft;
    }

    /** @param array<string, mixed> $of @return array<string, mixed> */
    private function copyForm(Estimate $estimate, array $of, string $key): array
    {
        $html = $this->opened('sales.estimates.copy', $estimate);
        $fields = $this->fieldsOf($html, 'Which lines');
        $this->assertMatchesRegularExpression('/\A[0-9a-f]{32}\z/', $fields['key']);
        $this->assertArrayNotHasKey('again', $fields, 'the tick is never given beforehand');
        ! $of['ticked'] ?: $this->assertStringContainsString('id="ch-again"', $html);

        return ['key' => md5($key), 'lines' => array_map(strval(...), $of['lines'])] + ($of['ticked'] ? ['again' => '1'] : []) + $fields;
    }

    // What the pages refuse, or answer with what is there --------------------------------------------------

    /** @param array<string, mixed> $attempt */
    private function attempt(array $attempt): void
    {
        $fixture = array_column(self::estimatesFixture()['events'], null, 'key');
        $of = isset($attempt['of']) ? $fixture[$attempt['of']] : null;
        $estimate = fn (string $key): Estimate => Estimate::query()->findOrFail($this->replayedEstimates[$key]);

        if ($attempt['outcome'] === 'returns_existing') {
            $returns = array_column(self::estimatesFixture('expected')['not_posted'], 'returns', 'key')[$attempt['key']];
            $this->assertSame($returns, match ($of['type']) {
                'estimate_draft' => 'estimate draft '.$this->estimateDraftFromTheFixture($of)->id,
                'issue_estimate' => $this->issuedAgain($this->replayedEstimateDrafts[$of['draft_of']]),
                'answer' => sprintf('answer %d to %s', ($answer = $this->answerFromTheFixture($of, $of['key']))->id, $answer->estimate->number),
                'copy_to_invoice' => sprintf('invoice draft %d and invoicing %d', ($draft = $this->copyFromTheFixture($of, $of['key']))->id, EstimateInvoicing::query()->where('invoice_draft_id', $draft->id)->sole()->id),
            }, $attempt['key']);

            return;
        }

        [$status, $words] = [
            'draft-saved-from-an-old-page' => [409, 'This draft was changed in another tab or window. Nothing you sent was saved.'],
            'est-0001-changed' => [302, 'This draft was issued already, as EST-0001. Nothing new was issued'],
            'est-0001-answered-before-its-date' => [422, 'The answer\'s date, February 2, 2028, is before the date of EST-0001, February 3, 2028.'],
            'est-0001-accepted-once-replaced' => [422, 'EST-0001 was replaced by EST-0002, so it takes no answer. Record the answer on EST-0002.'],
            'est-0001-invoiced-once-replaced' => [422, 'EST-0001 was replaced by EST-0002, so it is not copied to an invoice. Make the invoice from EST-0002.'],
            'est-0001-replaced-twice' => [422, 'EST-0001 was replaced by EST-0002 already. To change the offer again, replace EST-0002.'],
            'parts-taken-while-in-a-draft' => [422, '"Hammers and dampers, per piano" is on an invoice draft of February 11, 2028 already. Leave it out, or tick "Take a line again that is invoiced already".'],
            'parts-taken-once-invoiced' => [422, '"Hammers and dampers, per piano" is on INV-1062 already. Leave it out, or tick "Take a line again that is invoiced already".'],
            'whole-taken-once-the-parts-are' => [422, '"Hammers and dampers, per piano" is on INV-1062 already. Leave it out, or tick "Take a line again that is invoiced already".'],
            'est-0002-replaced-once-invoiced' => [422, 'so it is not replaced. For more work, write a new estimate.'],
            'no-line-chosen' => [422, 'Choose at least one line.'],
            'good-until-before-its-date' => [422, 'January 28, 2028, is before'],
            'est-0003-invoiced-once-declined' => [422, 'EST-0003 was declined, so it is not copied to an invoice. Record a new answer first.'],
            'fennimore-invoice-dated-in-february' => [422, 'The books are closed through February 29, 2028'],
            'est-0006-invoiced-once-withdrawn' => [422, 'EST-0006 was withdrawn, so it is not copied to an invoice. Record a new answer first.'],
            'westbrook-issued-with-no-lines' => [422, 'The estimate has no lines. Add at least one.'],
        ][$attempt['key']];

        // An estimate written and issued, and an invoice draft dated and issued, are saved by the button that is refused, as a draft is: that is undone here, so the months go on as the fixture has them.
        $saves = in_array($attempt['key'], ['good-until-before-its-date', 'fennimore-invoice-dated-in-february'], true);
        $before = $this->everyTable();
        DB::beginTransaction();
        $issued = [Estimate::query()->count(), Invoice::query()->count(), DB::table('ledger_entries')->count()];

        $response = match ($attempt['action']) {
            'change_estimate_draft' => $this->post(route('sales.estimates.drafts.update', $this->replayedEstimateDrafts[$attempt['change_estimate_draft']['draft_of']]),
                ['action' => 'save', 'version' => (string) $attempt['change_estimate_draft']['from_version'], 'good_until' => $attempt['change_estimate_draft']['changes']['good_until']] + $this->asTyped($fixture[$attempt['change_estimate_draft']['draft_of']])),
            'answer' => $this->post(route('sales.estimates.answer.store', $estimate($attempt['answer']['estimate'])), ['answer' => $attempt['answer']['answer'], 'date' => $attempt['answer']['date'], 'note' => '', 'key' => md5($attempt['key'])]),
            'copy_to_invoice' => $this->tryToCopy($estimate($attempt['copy_to_invoice']['estimate']), $attempt['copy_to_invoice'], $attempt['key']),
            'estimate_draft' => $this->post(route('sales.estimates.replace', $estimate($attempt['estimate_draft']['replaces'])), ['form_key' => RequestKeys::asFormKey(md5($attempt['key']))]),
            'estimate' => $this->post(route('sales.estimates.drafts.store'), ['action' => 'issue'] + $this->asTyped($attempt['estimate']) + $this->fieldsOf($this->opened('sales.estimates.drafts.create'), 'Estimate draft')),
            'issue_estimate' => $this->post(route('sales.estimates.drafts.issue', $this->replayedEstimateDrafts[$attempt['issue_estimate']['draft_of']]), ['version' => '1']),
            'issue_invoice' => $this->post(route('sales.drafts.update', $draft = $this->replayedDrafts[$attempt['issue_invoice']['draft_of']]), ['action' => 'issue', 'issue_date' => $attempt['issue_invoice']['date']] + $this->fieldsOf($this->opened('sales.drafts.edit', $draft), 'Invoice draft')),
        };

        $this->assertSame($saves, $before !== $this->everyTable(), "{$attempt['key']} writes nothing, but for the draft its button saves");
        $html = (string) ($status === 302 ? $this->get((string) $response->assertRedirect()->headers->get('Location'))->assertOk() : $response->assertStatus($status))->getContent();
        $this->assertStrictMarkup($html, $attempt['key']);
        $this->assertPageSays($html, $words);
        $this->assertSame($issued, [Estimate::query()->count(), Invoice::query()->count(), DB::table('ledger_entries')->count()], $attempt['key']);
        $this->assertFalse($attempt['key'] === 'fennimore-invoice-dated-in-february' && Contact::query()->findOrFail($this->customerIds['fennimore'])->is_customer, 'refused, the studio is still no customer');
        DB::rollBack();
    }

    /** "Issue" pressed again on the question's page that is still open. @return string the estimate it leads to */
    private function issuedAgain(int $draft): string
    {
        $url = (string) $this->post(route('sales.estimates.drafts.issue', $draft), ['version' => '1'])->assertRedirect()->headers->get('Location');
        $this->assertPageSays((string) $this->get($url)->assertOk()->getContent(), 'This draft was issued already, as EST-0001.');

        return Estimate::query()->findOrFail((int) basename($url))->number;
    }

    /** The choosing form sent; where its page is not offered any more, one still open from before. @param array<string, mixed> $of */
    private function tryToCopy(Estimate $estimate, array $of, string $key): TestResponse
    {
        $offered = $this->get(route('sales.estimates.copy', $estimate))->isOk();

        return $this->post(route('sales.estimates.copy.store', $estimate), $offered ? $this->copyForm($estimate, $of, $key) : ['key' => md5($key), 'lines' => array_map(strval(...), $of['lines'])]);
    }

    /** @param array<string, mixed> $event */
    protected function estimateDraftFromTheFixture(array $event): EstimateDraft
    {
        $key = RequestKeys::asFormKey(md5($event['key']));

        if ($event['replaces'] !== null) {
            return $this->replaceFromTheFixture($event, $key);
        }

        if (! $this->throughThePages) {
            return $this->draftThroughTheService($event);
        }

        // Everything the page's form holds, with the fixture's key and what the fixture says typed over it.
        $fields = $this->fieldsOf($this->opened('sales.estimates.drafts.create'), 'Estimate draft');
        $this->assertNotNull(RequestKeys::postedFormKey($fields['form_key']));
        $this->sendTwice(route('sales.estimates.drafts.store'), ['form_key' => $key, 'action' => 'save'] + $this->asTyped($event) + $fields);

        return EstimateDraft::query()->where('form_key', $key)->sole();
    }

    /** "Replace" on the old one's page starts the draft; its form is then typed over. @param array<string, mixed> $event */
    private function replaceFromTheFixture(array $event, string $key): EstimateDraft
    {
        $old = Estimate::query()->findOrFail($this->replayedEstimates[$event['replaces']]);

        if (! $this->throughThePages) {
            $drafts = app(EstimateDrafts::class);

            return $drafts->update($drafts->replacing($old, $key), 1, $this->estimateFields($event));
        }

        $this->sendTwice(route('sales.estimates.replace', $old), ['form_key' => $key] + $this->fieldsOf($this->opened('sales.estimates.show', $old), null, route('sales.estimates.replace', $old)));
        $draft = EstimateDraft::query()->where('form_key', $key)->sole();
        $html = $this->opened('sales.estimates.drafts.edit', $draft);
        $this->assertPageSays($html, "This estimate replaces {$old->number}.");
        $this->post(route('sales.estimates.drafts.update', $draft), ['action' => 'save'] + $this->asTyped($event) + $this->fieldsOf($html, 'Estimate draft'))->assertRedirect(route('sales.estimates.drafts.edit', $draft));

        return $draft->refresh();
    }

    /** @param array<string, mixed> $change */
    protected function changeEstimateDraftFromTheFixture(array $change): EstimateDraft
    {
        if (! $this->throughThePages) {
            return $this->changeThroughTheService($change);
        }

        $draft = EstimateDraft::query()->findOrFail($this->replayedEstimateDrafts[$change['draft_of']]);
        $fields = $this->fieldsOf($this->opened('sales.estimates.drafts.edit', $draft), 'Estimate draft');
        $this->assertSame((string) $change['from_version'], $fields['version']);
        $typed = array_intersect_key($this->asTyped($change['changes'] + ['contact' => 'pinecrest', 'date' => null, 'good_until' => null, 'introduction' => null, 'notes' => null, 'terms' => null, 'lines' => []]), array_flip(array_map(static fn (string $name): string => $name === 'date' ? 'estimate_date' : $name, array_keys($change['changes']))));
        $form = ['action' => 'save'] + $typed + $fields;
        $this->post(route('sales.estimates.drafts.update', $draft), $form)->assertRedirect(route('sales.estimates.drafts.edit', $draft));

        // The same page sent again names the version before it, and is refused.
        $before = $this->everyTable();
        $this->post(route('sales.estimates.drafts.update', $draft), $form)->assertStatus(409);
        $this->assertSame($before, $this->everyTable());

        return $draft->refresh();
    }

    protected function issueFromTheFixture(string $draftOf): Estimate
    {
        if (! $this->throughThePages) {
            return $this->issueThroughTheService($draftOf);
        }

        $draft = EstimateDraft::query()->findOrFail($this->replayedEstimateDrafts[$draftOf]);
        $question = $this->opened('sales.estimates.drafts.confirm', $draft);
        $next = sprintf('EST-%04d', Estimate::query()->count() + 1);
        $this->assertPageSays($question, "Issue as {$next}", Money::ofMinor(app(EstimateDrafts::class)->view($draft)->figures->totalMinor)->format());
        $this->sendTwice(route('sales.estimates.drafts.issue', $draft), $this->fieldsOf($question, null, route('sales.estimates.drafts.issue', $draft)));
        $estimate = Estimate::query()->findOrFail($draft->refresh()->issued_estimate_id);
        $this->assertSame($next, $estimate->number);

        return $estimate;
    }

    /** @param array<string, mixed> $of */
    protected function answerFromTheFixture(array $of, string $key): EstimateAnswer
    {
        if (! $this->throughThePages) {
            return $this->answerThroughTheService($of, $key);
        }

        $estimate = Estimate::query()->findOrFail($this->replayedEstimates[$of['estimate']]);
        $fields = $this->fieldsOf($this->opened('sales.estimates.answer', $estimate), 'The answer');
        $this->assertMatchesRegularExpression('/\A[0-9a-f]{32}\z/', $fields['key']);
        $this->sendTwice(route('sales.estimates.answer.store', $estimate), ['answer' => $of['answer'], 'date' => $of['date'], 'note' => (string) $of['note'], 'key' => md5($key)] + $fields);

        return EstimateAnswer::query()->where('request_key', md5($key))->sole();
    }

    /** What the fixture says, as it is typed on the form. @param array<string, mixed> $of @return array<string, mixed> */
    private function asTyped(array $of): array
    {
        return [
            'contact' => (string) $this->customerIds[$of['contact']], 'estimate_date' => $of['date'], 'good_until' => (string) $of['good_until'],
            'introduction' => (string) $of['introduction'], 'notes' => (string) $of['notes'], 'terms' => (string) $of['terms'], 'lines' => $this->typedLines($of['lines']),
        ];
    }

    /** @param list<array<string, mixed>> $of @return array<int, array<string, string>> an estimate's or an invoice's, as typed */
    private function typedLines(array $of): array
    {
        $lines = [];

        foreach (array_map($this->draftLine(...), $of) as $index => $line) {
            $item = (string) ($line['item_id'] ?? '');
            $lines[$index + 1] = [
                'item' => $item, 'shown_item' => $item, 'description' => $line['description'], 'quantity' => $line['quantity'],
                'unit_price' => $line['unit_price_minor'] === null ? '' : Money::ofMinor($line['unit_price_minor'])->toPlainString(), 'account' => (string) $line['account_id'],
            ] + ($line['taxable'] ? ['taxable' => '1'] : []);
        }

        return $lines;
    }

    // Reading and sending ---------------------------------------------------------------------------------

    private function opened(string $route, mixed $with = []): string
    {
        $html = (string) $this->get(route($route, $with))->assertOk()->getContent();
        $this->assertStrictMarkup($html, $route);

        return $html;
    }

    /** Every field of a form as a browser sends it, but for the page's token. @return array<string, mixed> */
    private function fieldsOf(string $html, ?string $label, ?string $action = null): array
    {
        $xpath = new DOMXPath($this->loadHtml($html));
        $which = $label === null ? "@action='{$action}'" : "@aria-label='{$label}'";
        $pairs = [];
        $this->assertCount(1, $xpath->query("//main//form[{$which}]"));

        foreach ($xpath->query("//main//form[{$which}]//*[@name][self::textarea or self::select or (self::input and (not(@type='checkbox' or @type='radio') or @checked))]") as $field) {
            /** @var \DOMElement $field */
            $value = match ($field->tagName) {
                'textarea' => $field->textContent,
                'select' => (string) $xpath->evaluate('string(.//option[@selected]/@value)', $field),
                default => $field->getAttribute('value'),
            };
            $pairs[] = rawurlencode($field->getAttribute('name')).'='.rawurlencode($value);
        }

        parse_str(implode('&', $pairs), $fields);
        unset($fields['_token']);

        return $fields;
    }

    /** @return array<string, string> a list of facts or figures: name => words */
    private function figures(string $html, string $class, int $which = 0): array
    {
        $facts = [];
        $xpath = new DOMXPath($this->loadHtml($html));

        foreach ($xpath->query("(//dl[contains(@class, '{$class}')])[".($which + 1).']/div') as $row) {
            $facts[trim($xpath->query('dt', $row)->item(0)->textContent)] = trim((string) preg_replace('/\s+/', ' ', $xpath->query('dd', $row)->item(0)->textContent));
        }

        return $facts;
    }
}
