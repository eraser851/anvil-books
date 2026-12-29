<?php

namespace Tests\Feature\Estimates;

use Anvil\Core\Money;
use App\Estimates\EstimateDrafts;
use App\Http\Books\Figures;
use App\Invoicing\InvoiceArithmetic;
use App\Invoicing\RequestKeys;
use App\Models\Estimate;
use App\Models\EstimateAnswer;
use App\Models\EstimateDraft;
use App\Models\Invoice;
use DOMXPath;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\ReadsBookPages;
use Tests\Support\ReplaysLarkspurEstimates;
use Tests\TestCase;

/**
 * The estimates fixture with every estimate of it written, changed, issued,
 * replaced and answered through the pages, as a person would: the form, the
 * question, the button. Each form is sent twice, the second time with nothing
 * recorded, and every table is then compared row by row with the same months
 * replayed through the services. After it, the list and each estimate's page
 * say what expected.json says for the last day.
 *
 * The lines are copied to invoices through the service: that has no page yet.
 * The rest of the two months (rent, payments, invoices) is the earlier
 * fixtures', played through their pages by tests of their own.
 */
class EstimatesThroughThePagesTest extends TestCase
{
    use ReadsBookPages;
    use ReplaysLarkspurEstimates {
        estimateDraftFromTheFixture as private draftThroughTheService;
        changeEstimateDraftFromTheFixture as private changeThroughTheService;
        issueFromTheFixture as private issueThroughTheService;
        answerFromTheFixture as private answerThroughTheService;
    }
    use RunsOnEngines;

    private bool $throughThePages = false;

    /** @var array<string, int> how many of each were done through the pages */
    private array $done = ['drafts' => 0, 'replacing' => 0, 'changes' => 0, 'issues' => 0, 'answers' => 0];

    public function test_the_fixtures_estimates_done_through_the_pages_are_the_same_rows_and_the_pages_say_what_it_says(): void
    {
        $this->replayLarkspurEstimates();
        $this->assertSame(0, array_sum($this->done));
        $services = $this->everyTable();
        $this->migrateFreshOnTheSelectedEngine();

        $this->throughThePages = true;
        $this->replayLarkspurEstimates();
        $pages = $this->everyTable();
        $this->assertSame(['drafts' => 7, 'replacing' => 1, 'changes' => 1, 'issues' => 7, 'answers' => 5], $this->done);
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

    // The fixture's estimates, as a person does them ------------------------------------------------------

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

        $this->done['drafts']++;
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

        $this->done['replacing']++;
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

        $this->done['changes']++;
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

        $this->done['issues']++;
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

        $this->done['answers']++;
        $estimate = Estimate::query()->findOrFail($this->replayedEstimates[$of['estimate']]);
        $fields = $this->fieldsOf($this->opened('sales.estimates.answer', $estimate), 'The answer');
        $this->assertMatchesRegularExpression('/\A[0-9a-f]{32}\z/', $fields['key']);
        $this->sendTwice(route('sales.estimates.answer.store', $estimate), ['answer' => $of['answer'], 'date' => $of['date'], 'note' => (string) $of['note'], 'key' => md5($key)] + $fields);

        return EstimateAnswer::query()->where('request_key', md5($key))->sole();
    }

    /** What the fixture says, as it is typed on the form. @param array<string, mixed> $of @return array<string, mixed> */
    private function asTyped(array $of): array
    {
        $lines = [];

        foreach (array_map($this->draftLine(...), $of['lines']) as $index => $line) {
            $item = (string) ($line['item_id'] ?? '');
            $lines[$index + 1] = [
                'item' => $item, 'shown_item' => $item, 'description' => $line['description'], 'quantity' => $line['quantity'],
                'unit_price' => $line['unit_price_minor'] === null ? '' : Money::ofMinor($line['unit_price_minor'])->toPlainString(), 'account' => (string) $line['account_id'],
            ] + ($line['taxable'] ? ['taxable' => '1'] : []);
        }

        return [
            'contact' => (string) $this->customerIds[$of['contact']], 'estimate_date' => $of['date'], 'good_until' => (string) $of['good_until'],
            'introduction' => (string) $of['introduction'], 'notes' => (string) $of['notes'], 'terms' => (string) $of['terms'], 'lines' => $lines,
        ];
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

    /** @param array<string, mixed> $form */
    private function sendTwice(string $url, array $form): TestResponse
    {
        $first = $this->post($url, $form)->assertRedirect();
        $before = $this->everyTable();
        $this->post($url, $form)->assertRedirect((string) $first->headers->get('Location'));
        $this->assertSame($before, $this->everyTable(), "{$url}, sent twice");

        return $first;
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

    /** @return array<string, list<string>> every table's rows but those of sessions, jobs and the like, in one order */
    private function everyTable(): array
    {
        $tables = [];
        $batches = [];

        foreach (Schema::getTables(Schema::getCurrentSchemaName()) as $table) {
            if (! in_array($table['name'], ['sessions', 'cache', 'cache_locks', 'migrations', 'users', 'anvil_schema_fingerprint'], true) && ! str_starts_with($table['name'], 'sqlite_')) {
                $rows = DB::table($table['name'])->orderBy(Schema::getColumnListing($table['name'])[0])->get()->map(static function (object $row) use (&$batches): string {
                    // An action's batch is a mark made at random: its place among them is what counts.
                    $batch = isset($row->batch) ? ['batch' => $batches[$row->batch] ??= count($batches)] : [];

                    return json_encode($batch + (array) $row, JSON_THROW_ON_ERROR);
                })->all();
                sort($rows);
                $tables[$table['name']] = $rows;
            }
        }

        ksort($tables);

        return $tables;
    }
}
