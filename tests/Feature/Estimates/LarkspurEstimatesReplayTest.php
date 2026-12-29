<?php

namespace Tests\Feature\Estimates;

use Anvil\Core\Clock;
use App\Bills\Payables;
use App\Estimates\EstimateReader;
use App\Estimates\EstimateReading;
use App\Estimates\Estimates;
use App\Invoicing\DocumentNumbers;
use App\Invoicing\InvoicePdfs;
use App\Invoicing\Receivables;
use App\Invoicing\RequestKeys;
use App\Invoicing\SalesTaxSummary;
use App\Invoicing\StoredDocuments;
use App\Ledger\Dates;
use App\Ledger\Lock;
use App\Ledger\Refused;
use App\Ledger\Reports\BalanceSheet;
use App\Ledger\Reports\ByContact;
use App\Ledger\Reports\Earnings;
use App\Ledger\Reports\GeneralLedger;
use App\Ledger\Reports\IncomeStatement;
use App\Ledger\Reports\TrialBalance;
use App\Models\Estimate;
use App\Models\EstimateAnswer;
use App\Models\EstimateDraft;
use App\Models\EstimateDraftLine;
use App\Models\EstimateLine;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\ReadsPdfText;
use Tests\Support\ReplaysLarkspurEstimates;
use Tests\Support\SnapshotsBooks;
use Tests\TestCase;

/**
 * The estimates fixture (tests/Support/LarkspurEstimates) played through the
 * services and compared with its expected.json, to the cent: the drafts, the
 * issued estimates with their copies and figures, the numbers, the text of each
 * stored PDF, the answers, and what every estimate reads on each of its eleven
 * days; its attempts that can be made, refused or answered with what was there;
 * and, the centre of it, every report of the books the same
 * before and after each estimate event.
 *
 * What waits for a later step is named, not passed over in silence: the event
 * types in ReplaysLarkspurEstimates::WAITING, and the attempts in ATTEMPTS that
 * are not played. The figures of expected.json that need a copied line
 * (at_the_end, everything of estimates_by_day but "reads", estimate_invoicings,
 * copies, the estimates of after_each_event) are not compared: all of them wait
 * for order step 5.
 */
class LarkspurEstimatesReplayTest extends TestCase
{
    use ReadsPdfText;
    use ReplaysLarkspurEstimates;
    use RunsOnEngines;
    use SnapshotsBooks;

    /** Every attempt of the fixture: played here, or the plan's order step it waits for. */
    private const ATTEMPTS = [
        'draft-form-twice' => 'played', 'draft-saved-from-an-old-page' => 'played', 'est-0001-issued-twice' => 'played', 'est-0001-changed' => 'played',
        'est-0001-answered-before-its-date' => 'played', 'est-0001-accepted-once-replaced' => 'played', 'est-0001-invoiced-once-replaced' => 'step 5', 'est-0001-replaced-twice' => 'played',
        'accept-form-twice' => 'played', 'copy-form-twice' => 'step 5', 'parts-taken-while-in-a-draft' => 'step 5', 'parts-taken-once-invoiced' => 'step 5', 'whole-taken-once-the-parts-are' => 'step 5',
        // Nothing says yet that a line is invoiced, so this one is not refused today (EstimateDrafts::refusalsToReplace()).
        'est-0002-replaced-once-invoiced' => 'step 5',
        'no-line-chosen' => 'step 5', 'good-until-before-its-date' => 'played', 'est-0003-invoiced-once-declined' => 'step 5',
        'fennimore-invoice-dated-in-february' => 'step 5', 'est-0006-invoiced-once-withdrawn' => 'step 5', 'westbrook-issued-with-no-lines' => 'played',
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
        $this->assertSame(
            array_map(static fn (array $row): array => array_diff_key($row, ['at_the_end' => 0, 'invoiced_in_fact_before_tax' => 0]), $said['estimates']),
            $this->estimateRows($made),
        );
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
    }

    public function test_no_report_changes_at_any_estimate_event_and_none_posts(): void
    {
        $was = null;
        $entries = 0;
        $played = [];

        $this->replayLarkspurEstimates(
            function (array $event) use (&$was, &$entries): void {
                $isAnEstimates = in_array($event['type'], self::ESTIMATE_EVENTS, true);
                $was = $isAnEstimates ? $this->theReports($event['done_on']) : null;
                $entries = DB::table('ledger_entries')->count();
            },
            function (array $event) use (&$was, &$entries, &$played): void {
                if ($was === null) {
                    return;
                }

                foreach ($this->theReports($event['done_on']) as $report => $reads) {
                    $this->assertSame($was[$report], $reads, "{$report}, before and after {$event['key']}");
                }

                $this->assertSame($entries, DB::table('ledger_entries')->count(), $event['key']);
                $played[$event['type']][] = $event['key'];
            },
        );

        $waiting = array_diff_key($played, self::WAITING);
        ksort($waiting);
        $this->assertSame(['answer' => 5, 'change_estimate_draft' => 1, 'change_invoice_draft' => 1, 'discard_draft' => 2, 'estimate_draft' => 8, 'issue_estimate' => 7], array_map('count', $waiting));
        $this->assertSame(['copy_to_invoice' => 6], array_map('count', array_intersect_key($played, self::WAITING)), 'these wait for step 5');
        $this->assertSame(0, DB::table('ledger_entries')->where('source_type', 'like', '%estimate%')->count());
    }

    public function test_the_answers_and_what_every_estimate_reads_on_each_day_are_the_fixtures(): void
    {
        $said = self::estimatesFixture('expected');
        $then = [];
        $this->replayLarkspurEstimates(after: static function (array $event) use (&$then): void {
            // As it reads at that moment: the last event of a day leaves what the day ends with.
            $then[$event['done_on']] = self::reads(app(EstimateReader::class)->now(Estimate::query()->orderBy('id')->get()));
        });

        $numbers = Estimate::query()->pluck('number', 'id')->all();
        $keys = array_flip($this->replayedEstimateAnswers);
        $this->assertSame($said['estimate_answers'], EstimateAnswer::query()->orderBy('id')->get()->map(static fn (EstimateAnswer $row): array => [
            'estimate' => $numbers[$row->estimate_id], 'id' => $row->id, 'key' => $keys[$row->id], 'answer' => $row->answer, 'date' => Dates::plain((string) $row->answer_date), 'note' => $row->note,
            'request_key' => $row->request_key === md5($keys[$row->id]) ? $keys[$row->id] : $row->request_key, 'recorded_on' => Clock::local($row->recorded_at)->toDateString(),
        ])->all());

        $this->assertCount(11, $said['estimates_by_day']);
        $this->assertGreaterThan(5, count(array_intersect_key($then, $said['estimates_by_day'])), 'most of the days have an event');

        foreach ($said['estimates_by_day'] as $day => $estimates) {
            $reads = array_map(static fn (array $estimate): string => $estimate['reads'], $estimates);
            $this->assertSame($reads, self::reads(app(EstimateReader::class)->on($day, Estimate::query()->orderBy('id')->get())), "read afterwards, for {$day}");
            $this->assertSame($reads, $then[$day] ?? $reads, "read on {$day}");
        }
    }

    /** @param array<int, EstimateReading> $readings @return array<string, string> number => what it reads */
    private static function reads(array $readings): array
    {
        $reads = [];

        foreach ($readings as $reading) {
            $reads[$reading->estimate->number] = $reading->words();
        }

        return $reads;
    }

    public function test_the_attempts_that_can_be_made_are_refused_or_answered_with_what_was_there_and_write_nothing(): void
    {
        $attempts = [];

        foreach (self::estimatesFixture()['not_posted'] as $attempt) {
            $attempts[$attempt['after']][] = $attempt;
        }

        $all = array_merge(...array_values($attempts));
        $this->assertEqualsCanonicalizing(array_keys(self::ATTEMPTS), array_column($all, 'key'), 'every attempt of the fixture is played or waits by name');
        $returns = array_column(self::estimatesFixture('expected')['not_posted'], 'returns', 'key');
        $played = [];

        $this->replayLarkspurEstimates(after: function (array $event) use ($attempts, $returns, &$played): void {
            foreach ($attempts[$event['key']] ?? [] as $attempt) {
                if (self::ATTEMPTS[$attempt['key']] !== 'played') {
                    continue;
                }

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

        $this->assertEqualsCanonicalizing(array_keys(self::ATTEMPTS, 'played', true), $played);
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
            },
            'answer' => 'answer '.$this->answerFromTheFixture($attempt['answer'], $attempt['key'])->id,
            'estimate_draft' => 'estimate draft '.$this->estimateDraftFromTheFixture($attempt['estimate_draft'] + ['key' => $attempt['key']])->id,
            'change_estimate_draft' => 'version '.$this->changeEstimateDraftFromTheFixture($attempt['change_estimate_draft'])->version,
            'issue_estimate' => $this->issueFromTheFixture($attempt['issue_estimate']['draft_of'])->number,
            // Written and issued in one step, so a refusal leaves no draft either.
            'estimate' => DB::transaction(fn (): string => app(Estimates::class)->issue($this->estimateDraftFromTheFixture($attempt['estimate'] + ['key' => $attempt['key']]))->number),
        };
    }

    /** @return array<string, mixed> the ten reports, on a day and on March 31, 2028, as plain values */
    private function theReports(string $day): array
    {
        [$from, $to] = ['2028-01-01', '2028-03-31'];
        $reports = [
            'the income statement' => app(IncomeStatement::class)->between($from, $to),
            'the sales tax summary' => app(SalesTaxSummary::class)->between($from, $to),
            'the general ledger' => app(GeneralLedger::class)->between($from, $to),
        ];

        foreach ([$day, $to] as $on) {
            $byContact = app(ByContact::class)->on($on);
            $reports += [
                "the trial balance on {$on}" => app(TrialBalance::class)->on($on),
                "the balance sheet on {$on}" => app(BalanceSheet::class)->on($on),
                "retained earnings on {$on}" => app(Earnings::class)->on($on),
                "receivables by contact on {$on}" => $byContact->receivables,
                "payables by contact on {$on}" => $byContact->payables,
                "receivables by age on {$on}" => app(Receivables::class)->agingOn($on),
                "what is owed by age on {$on}" => app(Payables::class)->owedOn($on),
            ];
        }

        return array_map(self::plain(...), $reports);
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
        ])->all();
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
