<?php

namespace Tests\Feature\Estimates;

use Anvil\Core\Clock;
use App\Estimates\CopiedDrafts;
use App\Estimates\EstimateLineReading;
use App\Estimates\EstimateReader;
use App\Estimates\EstimateReading;
use App\Estimates\Estimates;
use App\Estimates\LinePlace;
use App\History\Action;
use App\Invoicing\DocumentNumbers;
use App\Invoicing\InvoiceDrafts;
use App\Invoicing\InvoicePdfs;
use App\Invoicing\Invoices;
use App\Invoicing\RequestKeys;
use App\Invoicing\Settlements;
use App\Invoicing\StoredDocuments;
use App\Ledger\Dates;
use App\Ledger\Lock;
use App\Ledger\Refused;
use App\Models\Contact;
use App\Models\DocumentVoid;
use App\Models\Estimate;
use App\Models\EstimateAnswer;
use App\Models\EstimateDraft;
use App\Models\EstimateDraftLine;
use App\Models\EstimateInvoicing;
use App\Models\EstimateLine;
use App\Models\HistoryEntry;
use App\Models\Invoice;
use App\Models\InvoiceDraft;
use App\Models\InvoiceLine;
use App\Models\LedgerEntry;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\ReadsEveryReport;
use Tests\Support\ReadsPdfText;
use Tests\Support\ReplaysLarkspurEstimates;
use Tests\Support\SnapshotsBooks;
use Tests\TestCase;

/**
 * The estimates fixture (tests/Support/LarkspurEstimates) played through the
 * services and compared with its expected.json, to the cent: the drafts, the
 * issued estimates with their copies and figures, the numbers, the text of each
 * stored PDF, the answers, the lines copied to invoice drafts and what became
 * of those, who became a customer by which invoice, and what every estimate
 * reads, what is invoiced of it and what is left after each event and on each of
 * its eleven days; all twenty of its attempts, refused or answered with what was
 * there; and, the centre of it, every report of the books the same before and
 * after each estimate event.
 *
 * Nothing of the fixture waits for a later step.
 */
class LarkspurEstimatesReplayTest extends TestCase
{
    use ReadsEveryReport;
    use ReadsPdfText;
    use ReplaysLarkspurEstimates;
    use RunsOnEngines;
    use SnapshotsBooks;

    /** Every attempt of the fixture. */
    private const ATTEMPTS = [
        'draft-form-twice', 'draft-saved-from-an-old-page', 'est-0001-issued-twice', 'est-0001-changed',
        'est-0001-answered-before-its-date', 'est-0001-accepted-once-replaced', 'est-0001-invoiced-once-replaced', 'est-0001-replaced-twice',
        'accept-form-twice', 'copy-form-twice', 'parts-taken-while-in-a-draft', 'parts-taken-once-invoiced', 'whole-taken-once-the-parts-are',
        'est-0002-replaced-once-invoiced',
        'no-line-chosen', 'good-until-before-its-date', 'est-0003-invoiced-once-declined',
        'fennimore-invoice-dated-in-february', 'est-0006-invoiced-once-withdrawn', 'westbrook-issued-with-no-lines',
    ];

    /** The event types the fixture counts as an estimate's. */
    private const ESTIMATE_EVENTS = ['estimate_draft', 'change_estimate_draft', 'issue_estimate', 'answer', 'copy_to_invoice', 'change_invoice_draft', 'discard_draft'];

    public function test_drafts_estimates_numbers_figures_and_pdfs_are_the_fixtures(): void
    {
        $said = self::estimatesFixture('expected');
        // One maker of PDFs for the whole story, so that it counts every render.
        $pdfs = $this->app->instance(InvoicePdfs::class, app(InvoicePdfs::class));
        $renders = 0;
        $made = [];
        $this->replayLarkspurEstimates(
            function () use ($pdfs, &$renders): void {
                $renders = $pdfs->renders;
            },
            function (array $event) use ($pdfs, &$renders, &$made): void {
                if ($event['type'] === 'issue_estimate') {
                    $made[$event['key']] = $pdfs->renders - $renders;
                }
            },
        );

        $this->assertSame($said['estimate_drafts'], $this->draftRows($said));
        $this->assertSame($said['estimates'], $this->estimateRows($made));
        $this->assertSame([$said['numbering']['estimate']['last_given'], sprintf('EST-%04d', $said['numbering']['estimate']['next_number'])], [Estimate::query()->orderByDesc('id')->value('number'), app(DocumentNumbers::class)->peek(DocumentNumbers::ESTIMATE)]);

        // Read as it was stored, against its checksum; nothing is made again.
        $renders = $pdfs->renders;
        $this->assertSame(array_keys($said['pdfs']), Estimate::query()->orderBy('id')->pluck('number')->all());

        foreach (Estimate::query()->orderBy('id')->get() as $estimate) {
            $this->assertThePdfSays($said['pdfs'][$estimate->number], app(StoredDocuments::class)->estimatePdf($estimate));
        }

        $this->assertSame($renders, $pdfs->renders);
        [$exit, $output] = $this->artisanRun('anvil:documents:check');
        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('PASS: 7 estimates checked;', $output);
        $this->assertStringContainsString('Every line copied to an invoice is an estimate\'s', $output);
    }

    public function test_no_report_changes_at_any_estimate_event_and_none_posts(): void
    {
        $was = null;
        $entries = 0;
        $played = [];

        $this->replayLarkspurEstimates(
            function (array $event) use (&$was, &$entries): void {
                $isAnEstimates = in_array($event['type'], self::ESTIMATE_EVENTS, true);
                $was = $isAnEstimates ? $this->everyReport('2028-01-01', '2028-03-31', $event['done_on']) : null;
                $entries = DB::table('ledger_entries')->count();
            },
            function (array $event) use (&$was, &$entries, &$played): void {
                if ($was === null) {
                    return;
                }

                foreach ($this->everyReport('2028-01-01', '2028-03-31', $event['done_on']) as $report => $reads) {
                    $this->assertSame($was[$report], $reads, "{$report}, before and after {$event['key']}");
                }

                $this->assertSame($entries, DB::table('ledger_entries')->count(), $event['key']);
                $played[$event['type']][] = $event['key'];
            },
        );

        ksort($played);
        $this->assertSame([], self::WAITING);
        $this->assertSame(['answer' => 5, 'change_estimate_draft' => 1, 'change_invoice_draft' => 1, 'copy_to_invoice' => 6, 'discard_draft' => 2, 'estimate_draft' => 8, 'issue_estimate' => 7], array_map('count', $played));
        $this->assertSame(0, DB::table('ledger_entries')->where('source_type', 'like', '%estimate%')->count());
    }

    public function test_the_answers_and_what_every_estimate_reads_and_has_left_on_each_day_are_the_fixtures(): void
    {
        $said = self::estimatesFixture('expected');
        $this->assertSame(['reads', 'invoiced_so_far', 'of_it_on_drafts', 'rest'], $said['after_each_event']['columns']);
        $afterEach = array_column($said['after_each_event']['events'], 'estimates', 'event');
        $then = [];
        $this->replayLarkspurEstimates(after: static function (array $event) use (&$then, $afterEach): void {
            // As it reads at that moment: the last event of a day leaves what the day ends with.
            $then[$event['done_on']] = $now = self::reads(app(EstimateReader::class)->now(Estimate::query()->orderBy('id')->get()));
            $short = static fn (array $reads): array => [$reads['reads'], $reads['invoiced_so_far'], $reads['of_it_on_drafts'], $reads['rest']];
            self::assertSame($afterEach[$event['key']], array_map($short, $now), "after {$event['key']}");
            self::assertSame($now, self::reads(app(EstimateReader::class)->on($event['done_on'], Estimate::query()->orderBy('id')->get())), "that day as it stands after {$event['key']}");
        });
        $this->assertCount(53, $afterEach);

        $numbers = Estimate::query()->pluck('number', 'id')->all();
        $keys = array_flip($this->replayedEstimateAnswers);
        $this->assertSame($said['estimate_answers'], EstimateAnswer::query()->orderBy('id')->get()->map(static fn (EstimateAnswer $row): array => [
            'estimate' => $numbers[$row->estimate_id], 'id' => $row->id, 'key' => $keys[$row->id], 'answer' => $row->answer, 'date' => Dates::plain((string) $row->answer_date), 'note' => $row->note,
            'request_key' => $row->request_key === md5($keys[$row->id]) ? $keys[$row->id] : $row->request_key, 'recorded_on' => Clock::local($row->recorded_at)->toDateString(),
        ])->all());

        $this->assertCount(11, $said['estimates_by_day']);
        $this->assertGreaterThan(5, count(array_intersect_key($then, $said['estimates_by_day'])), 'most of the days have an event');

        foreach ($said['estimates_by_day'] as $day => $estimates) {
            $this->assertSame($estimates, self::reads(app(EstimateReader::class)->on($day, Estimate::query()->orderBy('id')->get())), "read afterwards, for {$day}");
            $this->assertSame($estimates, $then[$day] ?? $estimates, "read on {$day}");
        }
    }

    public function test_the_lines_copied_and_what_became_of_them_are_the_fixtures(): void
    {
        $said = self::estimatesFixture('expected');
        [$copied, $drafts] = [[], []];
        $this->replayLarkspurEstimates(after: function (array $event) use (&$copied, &$drafts): void {
            if ($event['type'] !== 'copy_to_invoice' && ! ($event['type'] === 'make' && isset($event['draft']) && isset($this->replayedDrafts[$event['key']]))) {
                return;
            }

            $draft = InvoiceDraft::query()->find($this->replayedDrafts[$event['key']]);

            // A journal draft of a schedule is the recurring fixture's.
            if ($draft === null || $draft->id !== $event['draft']) {
                return;
            }

            $view = app(InvoiceDrafts::class)->view($draft);
            $from = app(CopiedDrafts::class)->estimateOf($draft);
            $drafts[$event['key']] = [
                'id' => $draft->id, 'key' => $event['key'], 'date' => Dates::plain((string) $draft->issue_date), 'contact' => $view->contact?->name, 'from_estimate' => $from?->number,
                'form_key' => $draft->form_key, 'made_on' => Clock::local($draft->created_at)->toDateString(),
            ];

            if ($event['type'] === 'copy_to_invoice') {
                $copied[$event['key']] = [
                    'key' => $event['key'], 'estimate' => $from?->number, 'lines' => $event['lines'], 'ticked' => $event['ticked'], 'copied_on' => Clock::local($draft->created_at)->toDateString(), 'invoice_draft' => $draft->id,
                    'as_copied' => ['rate_millionths' => (int) $view->rate?->rate_millionths, 'subtotal' => $view->figures->subtotalMinor, 'tax' => $view->figures->taxMinor, 'total' => $view->figures->totalMinor],
                ];
            }
        });

        $keys = [];

        foreach (array_keys($copied) as $key) {
            $keys[md5($key)] = $key;
        }

        $this->assertSame($said['estimate_invoicings'], EstimateInvoicing::query()->with('line.estimate')->orderBy('id')->get()->map(static fn (EstimateInvoicing $row): array => [
            'id' => $row->id, 'key' => $keys[$row->request_key], 'estimate' => $row->line->estimate->number, 'estimate_line_no' => $row->line->line_no,
            'invoice_draft' => $row->invoice_draft_id, 'draft_line_no' => $row->draft_line_no, 'recorded_on' => Clock::local($row->recorded_at)->toDateString(),
        ])->all());

        $this->assertSame($said['copies'], array_map(static function (array $copy): array {
            $draft = InvoiceDraft::query()->with('issuedInvoice')->find($copy['invoice_draft']);
            $invoice = $draft?->issuedInvoice;

            return $copy + [
                'ends_as' => $draft === null ? 'discarded' : ($invoice === null ? 'open' : 'issued'), 'invoice' => $invoice?->number, 'invoice_total' => $invoice?->total_minor,
                'invoice_is_void' => $invoice !== null && DocumentVoid::query()->where(['document_type' => 'invoice', 'document_id' => $invoice->id])->exists(),
            ];
        }, array_values($copied)));

        // A copy's form key is made from its request key, a schedule's from its date's.
        $this->assertSame(
            array_map(static fn (array $row): array => ['form_key' => RequestKeys::asFormKey(isset($copied[$row['key']]) ? md5($row['form_key']) : $row['form_key'])] + $row, $said['invoice_drafts']),
            array_map(static function (array $row): array {
                $draft = InvoiceDraft::query()->with('issuedInvoice.entry')->find($row['id']);

                return ['form_key' => $row['form_key']] + $row + ['ends_as' => $draft === null ? 'discarded' : ($draft->isIssued() ? 'issued' : 'open'), 'entry' => $draft?->issuedInvoice?->entry->number];
            }, array_values($drafts)),
        );
    }

    public function test_the_invoices_and_who_became_a_customer_by_one_are_the_fixtures(): void
    {
        $said = self::estimatesFixture('expected');
        $this->replayLarkspurEstimates();
        $keys = array_flip($this->replayedInvoices);
        $drafts = InvoiceDraft::query()->whereNotNull('issued_invoice_id')->pluck('id', 'issued_invoice_id')->all();

        $this->assertSame($said['invoices'], Invoice::query()->with(['contact', 'entry', 'lines'])->where('id', '>=', $said['invoices'][0]['id'])->orderBy('id')->get()->map(function (Invoice $invoice) use ($keys, $drafts): array {
            $void = DocumentVoid::query()->where(['document_type' => 'invoice', 'document_id' => $invoice->id])->first();

            return [
                'id' => $invoice->id, 'key' => $keys[$invoice->id], 'number' => $invoice->number, 'customer' => $invoice->contact->name, 'draft' => $drafts[$invoice->id],
                'issue_date' => Dates::plain((string) $invoice->issue_date), 'due_date' => Dates::plain((string) $invoice->due_date), 'rate_millionths' => $invoice->tax_rate_millionths,
                'subtotal' => $invoice->subtotal_minor, 'tax' => $invoice->tax_minor, 'total' => $invoice->total_minor, 'entry' => $invoice->entry->number,
                'lines' => $invoice->lines->map(static fn (InvoiceLine $line): array => [
                    'line_no' => $line->line_no, 'description' => $line->description, 'quantity' => $line->quantity, 'unit_price' => $line->unit_price_minor, 'amount' => $line->amount_minor,
                    'account' => DB::table('ledger_accounts')->where('id', $line->account_id)->value('code'), 'taxable' => $line->taxable,
                ])->all(),
                'void' => $void === null ? null : ['id' => $void->id, 'date' => Dates::plain((string) $void->void_date), 'entry' => LedgerEntry::query()->findOrFail($void->reversal_entry_id)->number],
                'open_at_the_end' => app(Settlements::class)->openBalance($invoice, '2028-03-31'),
            ];
        })->all());

        $this->assertSame($said['contacts'], array_map(static function (array $of): array {
            $contact = Contact::query()->where('name', $of['name'])->sole();
            $since = HistoryEntry::query()->where(['action' => Action::CONTACT_BECAME_CUSTOMER, 'subject_id' => $contact->id])->first();

            return ['name' => $contact->name, 'is_customer' => $contact->is_customer, 'customer_since' => $since === null ? null : Clock::local($since->happened_at)->toDateString(), 'made_so_by' => $since?->new_values['number']];
        }, $said['contacts']));
        $this->assertSame(1, HistoryEntry::query()->where('action', Action::CONTACT_BECAME_CUSTOMER)->count());
    }

    /**
     * What each estimate reads, with its lines and what is invoiced and left, as the fixture writes it.
     *
     * @param  array<int, EstimateReading>  $readings
     * @return array<string, array<string, mixed>> by number
     */
    private static function reads(array $readings): array
    {
        $reads = [];

        foreach ($readings as $reading) {
            $reads[$reading->estimate->number] = [
                'reads' => $reading->words(), 'before_tax' => $reading->beforeTax(), 'invoiced_so_far' => $reading->invoicedSoFar(), 'of_it_on_drafts' => $reading->ofItOnDrafts(), 'rest' => $reading->rest(),
                'lines' => array_map(static fn (EstimateLineReading $line): array => [
                    'line_no' => $line->line->line_no, 'amount' => $line->line->amount_minor,
                    'on' => array_map(static fn (LinePlace $place): string => $place->invoice === null ? "invoice draft {$place->draftId}" : $place->invoice->number, $line->on),
                ], $reading->lines),
            ];
        }

        return $reads;
    }

    public function test_every_attempt_is_refused_or_answered_with_what_was_there_and_write_nothing(): void
    {
        $attempts = [];

        foreach (self::estimatesFixture()['not_posted'] as $attempt) {
            $attempts[$attempt['after']][] = $attempt;
        }

        $all = array_merge(...array_values($attempts));
        $this->assertEqualsCanonicalizing(self::ATTEMPTS, array_column($all, 'key'), 'every attempt of the fixture is played');
        $returns = array_column(self::estimatesFixture('expected')['not_posted'], 'returns', 'key');
        $played = [];

        $this->replayLarkspurEstimates(after: function (array $event) use ($attempts, $returns, &$played): void {
            foreach ($attempts[$event['key']] ?? [] as $attempt) {
                $this->travelTo("{$attempt['attempted_on']} 12:00:00");
                $before = [$this->everyRow(), $this->filesKept()];

                try {
                    $got = $this->attempted($attempt);
                    $this->assertSame('returns_existing', $attempt['outcome'], $attempt['key']);
                    $this->assertSame($returns[$attempt['key']], $got, $attempt['key']);
                } catch (Refused $refused) {
                    $this->assertSame($attempt['refused_because'], $refused->reasons(), $attempt['key']);
                }

                $this->assertSame($before, [$this->everyRow(), $this->filesKept()], "{$attempt['key']} writes nothing");
                $played[] = $attempt['key'];
            }
        });

        $this->assertCount(20, $played);
        $this->assertEqualsCanonicalizing(self::ATTEMPTS, $played);
    }

    public function test_the_estimate_dated_in_the_closed_month_was_issued_after_the_close(): void
    {
        $this->replayLarkspurEstimates(after: function (array $event): void {
            if ($event['key'] === 'est-0006') {
                $estimate = Estimate::query()->findOrFail($this->replayedEstimates['est-0006']);
                $closed = app(Lock::class)->closedThrough();
                $this->assertSame(['2028-02-29', '2028-02-28', '2028-03-07'], [$closed, Dates::plain((string) $estimate->estimate_date), Clock::local($estimate->issued_at)->toDateString()]);
                $this->assertSame([82500, 512], [$estimate->tax_rate_millionths, $estimate->tax_minor], 'the rate of its own date, not the 8.5% of the day it was issued');
            }
        });
        $this->assertArrayHasKey('est-0006', $this->replayedEstimates);
    }

    /** @param array<string, mixed> $attempt @return string what came back, as the fixture names it */
    private function attempted(array $attempt): string
    {
        $fixture = array_column(self::estimatesFixture()['events'], null, 'key');

        return match ($attempt['action']) {
            'repeat' => match ($fixture[$attempt['of']]['type']) {
                'estimate_draft' => 'estimate draft '.$this->estimateDraftFromTheFixture($fixture[$attempt['of']])->id,
                'issue_estimate' => $this->issueFromTheFixture($fixture[$attempt['of']]['draft_of'])->number,
                'answer' => sprintf('answer %d to %s', ($answer = $this->answerFromTheFixture($fixture[$attempt['of']], $attempt['of']))->id, $answer->estimate->number),
                'copy_to_invoice' => sprintf('invoice draft %d and invoicing %d', ($draft = $this->copyFromTheFixture($fixture[$attempt['of']], $attempt['of']))->id, EstimateInvoicing::query()->where('invoice_draft_id', $draft->id)->sole()->id),
            },
            'copy_to_invoice' => 'invoice draft '.$this->copyFromTheFixture($attempt['copy_to_invoice'], $attempt['key'])->id,
            // The date typed on the draft's page and the invoice issued in one step, so a refusal leaves the draft as it was.
            'issue_invoice' => DB::transaction(function () use ($attempt): string {
                $draft = InvoiceDraft::query()->with('lines')->findOrFail($this->replayedDrafts[$attempt['issue_invoice']['draft_of']]);
                $lines = $draft->lines->map->only(['item_id', 'description', 'quantity', 'unit_price_minor', 'account_id', 'taxable'])->all();
                app(InvoiceDrafts::class)->update($draft, $draft->version, ['contact_id' => $draft->contact_id, 'issue_date' => $attempt['issue_invoice']['date'], 'lines' => $lines]);

                return app(Invoices::class)->issue($draft->id)->number;
            }),
            'answer' => 'answer '.$this->answerFromTheFixture($attempt['answer'], $attempt['key'])->id,
            'estimate_draft' => 'estimate draft '.$this->estimateDraftFromTheFixture($attempt['estimate_draft'] + ['key' => $attempt['key']])->id,
            'change_estimate_draft' => 'version '.$this->changeEstimateDraftFromTheFixture($attempt['change_estimate_draft'])->version,
            'issue_estimate' => $this->issueFromTheFixture($attempt['issue_estimate']['draft_of'])->number,
            // Written and issued in one step, so a refusal leaves no draft either.
            'estimate' => DB::transaction(fn (): string => app(Estimates::class)->issue($this->estimateDraftFromTheFixture($attempt['estimate'] + ['key' => $attempt['key']]))->number),
        };
    }

    /** @param array<string, mixed> $said @return list<array<string, mixed>> every estimate draft, as the fixture writes one */
    private function draftRows(array $said): array
    {
        $names = DB::table('contacts')->pluck('name', 'id')->all();
        $numbers = Estimate::query()->pluck('number', 'id')->all();
        $keys = array_flip($this->replayedEstimateDrafts);
        $forms = [];

        foreach ($said['estimate_drafts'] as $draft) {
            $forms[RequestKeys::asFormKey(md5($draft['form_key']))] = $draft['form_key'];
        }

        return EstimateDraft::query()->with('lines')->orderBy('id')->get()->map(fn (EstimateDraft $draft): array => [
            'id' => $draft->id, 'key' => $keys[$draft->id], 'contact' => $names[$draft->contact_id], 'estimate_date' => Dates::plain((string) $draft->estimate_date), 'good_until' => $draft->good_until === null ? null : Dates::plain((string) $draft->good_until),
            'introduction' => $draft->introduction, 'notes' => $draft->notes, 'terms' => $draft->terms, 'replaces' => $draft->replaces_estimate_id === null ? null : $numbers[$draft->replaces_estimate_id],
            'version' => $draft->version, 'form_key' => $forms[$draft->form_key], 'made_on' => Clock::local($draft->created_at)->toDateString(), 'ends_as' => $draft->isIssued() ? 'issued' : 'open',
            'estimate' => $draft->issued_estimate_id === null ? null : $numbers[$draft->issued_estimate_id],
            'lines' => $draft->lines->map(fn (EstimateDraftLine $line): array => $this->lineRow($line))->all(),
        ])->all();
    }

    /** @param array<string, int> $made @return list<array<string, mixed>> every estimate, as the fixture writes one */
    private function estimateRows(array $made): array
    {
        $names = DB::table('contacts')->pluck('name', 'id')->all();
        $numbers = Estimate::query()->pluck('number', 'id')->all();
        $drafts = EstimateDraft::query()->whereNotNull('issued_estimate_id')->pluck('id', 'issued_estimate_id')->all();
        $keys = array_flip($this->replayedEstimates);

        return Estimate::query()->with('lines')->orderBy('id')->get()->map(fn (Estimate $q): array => [
            'id' => $q->id, 'key' => $keys[$q->id], 'number' => $q->number, 'draft' => $drafts[$q->id], 'contact' => $names[$q->contact_id],
            'estimate_date' => Dates::plain((string) $q->estimate_date), 'good_until' => $q->good_until === null ? null : Dates::plain((string) $q->good_until), 'issued_on' => Clock::local($q->issued_at)->toDateString(),
            'replaces' => $q->replaces_estimate_id === null ? null : $numbers[$q->replaces_estimate_id], 'to_name' => $q->to_name, 'to_address' => $q->to_address, 'to_email' => $q->to_email,
            'seller_name' => $q->seller_name, 'seller_address' => $q->seller_address, 'tax_exempt' => $q->tax_exempt, 'tax_exempt_note' => $q->tax_exempt_note,
            'introduction' => $q->introduction, 'notes' => $q->notes, 'terms' => $q->terms,
            'lines' => $q->lines->map(fn (EstimateLine $line): array => [...array_slice($this->lineRow($line), 0, 5), 'amount' => $line->amount_minor, ...array_slice($this->lineRow($line), 5)])->all(),
            'rate_millionths' => $q->tax_rate_millionths, 'subtotal' => $q->subtotal_minor, 'taxable' => $q->taxable_minor, 'exempt' => $q->exempt_minor, 'non_taxable' => $q->subtotal_minor - $q->taxable_minor - $q->exempt_minor,
            'tax' => $q->tax_minor, 'total' => $q->total_minor, 'pdfs_made' => $made[$keys[$q->id]],
            'at_the_end' => self::reads([app(EstimateReader::class)->of($q)])[$q->number], 'invoiced_in_fact_before_tax' => $this->invoicedInFact($q),
        ])->all();
    }

    /** What the invoices that stand charge before tax for the copies of an estimate, whatever was typed over in them. */
    private function invoicedInFact(Estimate $estimate): int
    {
        $invoices = [];

        foreach (app(EstimateReader::class)->of($estimate)->lines as $line) {
            foreach ($line->on as $place) {
                $invoices[$place->invoice?->id] = $place->invoice?->subtotal_minor ?? 0;
            }
        }

        return array_sum($invoices);
    }

    /** @return array<string, mixed> */
    private function lineRow(EstimateDraftLine|EstimateLine $line): array
    {
        return [
            'line_no' => $line->line_no, 'item' => array_search($line->item_id, $this->itemIds, true), 'description' => $line->description, 'quantity' => $line->quantity, 'unit_price' => $line->unit_price_minor,
            'account' => DB::table('ledger_accounts')->where('id', $line->account_id)->value('code'), 'taxable' => $line->taxable,
        ];
    }

    /**
     * The PDF's text, in the order it is drawn, is what the fixture says and
     * nothing else but the labels of the approved sheet and its footer.
     *
     * @param  array<string, mixed>  $said
     */
    private function assertThePdfSays(array $said, string $pdf): void
    {
        $address = static fn (?string $text): array => $text === null ? [] : explode("\n", $text);
        $words = [
            $said['from']['name'].' · '.$said['number'], 'Page 1 of 1',
            $said['from']['name'], ...$address($said['from']['address']), $said['heading'], $said['number'],
            'FOR', $said['to']['name'], ...$address($said['to']['address']), $said['to']['email'],
            'DETAILS', 'Date', $said['date'], ...($said['good_until'] === null ? [] : ['Good until', $said['good_until']]),
            ...($said['introduction'] === null ? [] : [$said['introduction']]), 'DESCRIPTION', 'QUANTITY', 'UNIT PRICE', 'AMOUNT',
        ];

        foreach ($said['lines'] as $line) {
            array_push($words, $line['description'].($line['taxable'] ? ' (taxable)' : ''), $line['quantity'], $line['unit_price'], $line['amount']);
        }

        array_push($words, 'Subtotal', $said['subtotal'], ...($said['tax'] === null ? [] : [$said['tax']['label'], $said['tax']['amount']]));
        array_push($words, 'Total', $said['total'], ...($said['tax_sentence'] === null ? [] : [$said['tax_sentence']]));
        array_push($words, ...($said['exempt_note'] === null ? [] : ['Tax-exempt customer. '.$said['exempt_note']]));
        array_push($words, ...($said['notes'] === null ? [] : ['NOTES', $said['notes']]), ...($said['terms'] === null ? [] : ['TERMS', $said['terms']]));

        $sorted = static function (string $text): array {
            $pieces = preg_split('/\s+/', trim($text)) ?: [];
            sort($pieces, SORT_STRING);

            return $pieces;
        };
        $text = $this->pdfWords($pdf);
        $this->assertSame($sorted(implode(' ', $words)), $sorted($text), "{$said['number']}: every word of it, and no other");

        foreach (array_filter([$said['tax']['label'] ?? null, $said['tax_sentence'], $said['introduction'], $said['notes'], $said['terms'], 'Total '.$said['total']]) as $phrase) {
            $this->assertStringContainsString($phrase, $text, $said['number']);
        }

        foreach ($said['does_not_say'] as $never) {
            $this->assertStringNotContainsStringIgnoringCase($never, $text, $said['number']);
        }

        $this->assertSame([$said['title'], 1], [$this->pdfTitle($pdf), $this->pdfPageCount($pdf)]);
    }
}
