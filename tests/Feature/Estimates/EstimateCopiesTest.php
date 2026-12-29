<?php

namespace Tests\Feature\Estimates;

use App\Contacts\Contacts;
use App\Estimates\CopiedDrafts;
use App\Estimates\EstimateAnswers;
use App\Estimates\EstimateCopies;
use App\Estimates\EstimateDrafts;
use App\Estimates\EstimateLineReading;
use App\Estimates\EstimateReader;
use App\Estimates\Estimates;
use App\Estimates\EstimatesCheck;
use App\Estimates\LinePlace;
use App\History\Action;
use App\Invoicing\DocumentVoids;
use App\Invoicing\InvoiceDrafts;
use App\Invoicing\Invoices;
use App\Invoicing\InvoicingSettings;
use App\Invoicing\RequestKeys;
use App\Ledger\Dates;
use App\Ledger\LedgerFault;
use App\Ledger\Lock;
use App\Ledger\Reasons;
use App\Ledger\Refusal;
use App\Ledger\Refused;
use App\Models\Contact;
use App\Models\Estimate;
use App\Models\EstimateInvoicing;
use App\Models\HistoryEntry;
use App\Models\Invoice;
use App\Models\InvoiceDraft;
use App\Models\InvoiceDraftLine;
use App\Models\LedgerEntry;
use Closure;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\ReadsEveryReport;
use Tests\Support\SetsUpLarkspurInvoicing;
use Tests\Support\ShowsLocksInQueries;
use Tests\Support\SnapshotsBooks;
use Tests\TestCase;

/**
 * An estimate's lines copied to an invoice draft (the plan for 0.13, order step
 * 5): what the draft holds, every refusal, which writes nothing,
 * and the form sent twice; what counts as invoiced and what is left, now and on
 * an earlier day; an estimate with an invoiced line not replaced (R216); a new
 * contact made a customer by the invoice and by nothing else (R214), with a
 * draft that came from no estimate treated as before; and what
 * anvil:documents:check says of all this.
 *
 * On top of the ledger fixture and the invoicing fixture's setup (February 1,
 * 2027). The estimates fixture is LarkspurEstimatesReplayTest's.
 */
class EstimateCopiesTest extends TestCase
{
    use ReadsEveryReport;
    use RunsOnEngines;
    use SetsUpLarkspurInvoicing;
    use ShowsLocksInQueries;
    use SnapshotsBooks;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpLarkspurInvoicing(withCarriedIn: true);
        $this->travelTo('2027-02-03 12:00:00');
    }

    /** An issued estimate for the choir, dated today: labor of $340.00, bushings of $20.00 and felts of $15.00, both taxable. @param array<string, mixed> $fields */
    private function estimate(array $fields = []): Estimate
    {
        return app(Estimates::class)->issue(app(EstimateDrafts::class)->create($fields + ['contact_id' => $this->customerIds['westbrook'], 'introduction' => 'The choir\'s piano.', 'notes' => 'Weekdays only.', 'terms' => 'Half now.', 'lines' => [
            ['description' => 'Action regulation', 'quantity' => '1', 'unit_price_minor' => 34000, 'account_id' => $this->accountId('4020'), 'taxable' => false],
            ['item_id' => $this->itemIds['parts'], 'description' => 'Key bushings', 'quantity' => '2', 'unit_price_minor' => 1000],
            ['item_id' => $this->itemIds['parts'], 'description' => 'Damper felts', 'quantity' => '1.5', 'unit_price_minor' => 1000],
        ]]));
    }

    private function contactOfNeitherKind(): Contact
    {
        return app(Contacts::class)->create(['name' => 'Fennimore Dance Studio', 'is_customer' => false, 'is_vendor' => false]);
    }

    /** @param list<int> $lines */
    private function copy(Estimate $estimate, array $lines, bool $again = false, ?string $form = null): InvoiceDraft
    {
        static $forms = 0;

        return app(EstimateCopies::class)->toInvoiceDraft($estimate, $lines, $again, md5($form ?? 'copy '.++$forms));
    }

    private function answer(Estimate $estimate, string $answer): void
    {
        static $forms = 0;
        app(EstimateAnswers::class)->record($estimate, ['answer' => $answer, 'date' => '2027-02-03'], md5('answer '.++$forms));
    }

    /** @return array{int, int, int, list<list<string>>} invoiced so far, of it on drafts, the rest, and what each line is on */
    private function counts(Estimate $estimate, ?string $day = null): array
    {
        $reading = $day === null ? app(EstimateReader::class)->of($estimate) : app(EstimateReader::class)->on($day, [$estimate])[$estimate->id];
        $this->assertSame(37500, $reading->beforeTax());

        return [$reading->invoicedSoFar(), $reading->ofItOnDrafts(), $reading->rest(), array_map(
            static fn (EstimateLineReading $line): array => array_map(static fn (LinePlace $place): string => $place->words(), $line->on), $reading->lines,
        )];
    }

    /** @return list<string> the reasons, after checking the refusal wrote nothing and left no file */
    private function refusedBy(Closure $attempt, ?string $sentence = null): array
    {
        $before = [$this->everyRow(), $this->filesKept()];

        try {
            $attempt();
        } catch (Refused $refused) {
            $this->assertSame($before, [$this->everyRow(), $this->filesKept()], 'a refusal writes nothing and uses no number');
            $sentence === null ?: $this->assertStringContainsString($sentence, $refused->getMessage());

            return $refused->reasons();
        }

        $this->fail('It was not refused.');
    }

    /** @return list<array<string, mixed>> */
    private function linesOf(InvoiceDraft $draft): array
    {
        return InvoiceDraftLine::query()->where('draft_id', $draft->id)->orderBy('line_no')->get()
            ->map(static fn (InvoiceDraftLine $line): array => $line->only(['line_no', 'item_id', 'description', 'quantity', 'unit_price_minor', 'account_id', 'taxable']))->all();
    }

    /** A draft's page saved with other lines. @param list<array<string, mixed>> $lines @param array<string, mixed> $fields */
    private function changed(InvoiceDraft $draft, array $lines, array $fields = []): InvoiceDraft
    {
        $draft = $draft->fresh();

        return app(InvoiceDrafts::class)->update($draft, $draft->version, $fields + ['contact_id' => $draft->contact_id, 'issue_date' => Dates::plain((string) $draft->issue_date), 'lines' => $lines]);
    }

    /** @return list<string> */
    private static function reasons(array $refusals): array
    {
        return array_map(static fn (Refusal $refusal): string => $refusal->reason, $refusals);
    }

    // The copy ----------------------------------------------------------------------------------------------

    public function test_a_copy_is_a_draft_its_lines_a_row_for_each_and_two_history_lines_and_nothing_else(): void
    {
        $estimate = $this->estimate();
        $this->travelTo('2027-02-09 12:00:00');
        $before = $this->everyRow();
        $draft = $this->copy($estimate, [1, 2, 3], form: 'one form');
        $after = $this->everyRow();

        $fresh = $draft->fresh();
        $this->assertSame(
            [$estimate->contact_id, '2027-02-09', app(InvoicingSettings::class)->note(), null, null, 1, null, RequestKeys::asFormKey(md5('one form'))],
            [$fresh->contact_id, Dates::plain((string) $fresh->issue_date), $fresh->note, $fresh->memo, $fresh->due_date, $fresh->version, $fresh->copied_from_invoice_id, $fresh->form_key],
            'dated the day of the copy, with the install\'s note and none of the estimate\'s words',
        );
        $this->assertSame($estimate->lines->map->only(['line_no', 'item_id', 'description', 'quantity', 'unit_price_minor', 'account_id', 'taxable'])->all(), $this->linesOf($draft));
        $this->assertSame([[$draft->id, 1], [$draft->id, 2], [$draft->id, 3]], EstimateInvoicing::query()->orderBy('id')->get()->map(static fn (EstimateInvoicing $row): array => [$row->invoice_draft_id, $row->draft_line_no])->all());

        $grown = ['invoice_drafts' => 1, 'invoice_draft_lines' => 3, 'estimate_invoicings' => 3, 'activity_history' => 2];

        foreach ($grown as $table => $by) {
            $this->assertCount(count($before[$table]) + $by, $after[$table], $table);
        }

        $this->assertSame(array_diff_key($before, $grown), array_diff_key($after, $grown), 'no other table has another row, or a changed one');

        [$copied, $created] = HistoryEntry::query()->orderByDesc('id')->limit(2)->get()->all();
        $this->assertSame([Action::INVOICE_DRAFT_CREATED, $draft->id], [$created->action, $created->subject_id]);
        $this->assertSame([Action::ESTIMATE_COPIED_TO_INVOICE, Action::SUBJECT_ESTIMATE, $estimate->id, null], [$copied->action, $copied->subject_type, $copied->subject_id, $copied->old_values]);
        $this->assertEquals(['number' => 'EST-0001', 'invoice_draft_id' => $draft->id, 'lines' => [1, 2, 3]], $copied->new_values);
        $this->assertSame([$estimate->id, false], [app(CopiedDrafts::class)->estimateOf($fresh)?->id, app(InvoiceDrafts::class)->view($draft->id)->makesCustomer]);
    }

    public function test_chosen_lines_are_copied_in_the_estimates_order_each_once(): void
    {
        $estimate = $this->estimate();
        $draft = $this->copy($estimate, [3, 1, 3]);
        $this->assertSame([[1, 'Action regulation'], [2, 'Damper felts']], array_map(static fn (array $line): array => [$line['line_no'], $line['description']], $this->linesOf($draft)));
        $this->assertSame([[1, 1], [3, 2]], EstimateInvoicing::query()->with('line')->orderBy('id')->get()->map(static fn (EstimateInvoicing $row): array => [$row->line->line_no, $row->draft_line_no])->all());
        $this->assertSame([35500, 35500, 2000, [['an invoice draft of February 3, 2027'], [], ['an invoice draft of February 3, 2027']]], $this->counts($estimate));
    }

    public function test_every_reason_a_copy_is_refused_is_named_and_writes_nothing(): void
    {
        $estimate = $this->estimate();
        $this->assertSame([Reasons::NO_LINES_CHOSEN], $this->refusedBy(fn () => $this->copy($estimate, []), 'Choose at least one line.'));
        $this->assertSame([Reasons::UNKNOWN_ESTIMATE_LINE], $this->refusedBy(fn () => $this->copy($estimate, [1, 4]), 'A line chosen is not a line of EST-0001.'));
        $this->assertSame([Reasons::UNKNOWN_ESTIMATE_LINE], $this->refusedBy(fn () => $this->copy($estimate, [0], again: true)));

        $draft = $this->copy($estimate, [2]);
        $says = '"Key bushings" is on an invoice draft of February 3, 2027 already. Leave it out, or tick "Take a line again that is invoiced already".';
        $this->assertSame([Reasons::LINE_TAKEN], $this->refusedBy(fn () => $this->copy($estimate, [2]), $says));
        $number = app(Invoices::class)->issue($draft->id)->number;
        $this->assertSame([Reasons::LINE_TAKEN], $this->refusedBy(fn () => $this->copy($estimate, [1, 2, 3]), "\"Key bushings\" is on {$number} already."));
        $this->assertSame([2], array_map(static fn (Refusal $refusal): ?int => $refusal->line, app(EstimateCopies::class)->preview($estimate, [1, 2, 3])->refusals), 'the refusal says which line');

        foreach (['declined', 'withdrawn'] as $answer) {
            $this->answer($estimate, $answer);
            $this->assertSame([Reasons::ESTIMATE_DECLINED_OR_WITHDRAWN], $this->refusedBy(fn () => $this->copy($estimate, [1]), "EST-0001 was {$answer}, so it is not copied to an invoice. Record a new answer first."));
        }

        $this->assertSame([Reasons::ESTIMATE_DECLINED_OR_WITHDRAWN, Reasons::UNKNOWN_ESTIMATE_LINE, Reasons::LINE_TAKEN], $this->refusedBy(fn () => $this->copy($estimate, [2, 9])), 'all of them at once');
        $this->answer($estimate, 'accepted');
        $this->assertSame(1, $this->copy($estimate, [1])->version, 'a new answer lets it');

        $old = $this->estimate();
        app(Estimates::class)->issue(app(EstimateDrafts::class)->replacing($old));
        $this->assertSame([Reasons::ESTIMATE_REPLACED], $this->refusedBy(fn () => $this->copy($old, [1]), 'EST-0002 was replaced by EST-0003, so it is not copied to an invoice. Make the invoice from EST-0003.'));
    }

    public function test_an_estimate_with_no_answer_or_out_of_date_is_copied(): void
    {
        $estimate = $this->estimate(['good_until' => '2027-02-04']);
        $this->assertCount(1, $this->linesOf($this->copy($estimate, [1])));
        $this->travelTo('2027-02-20 12:00:00');
        $this->assertSame('out of date', app(EstimateReader::class)->of($estimate)->words());
        $this->assertCount(1, $this->linesOf($this->copy($estimate, [2])));
    }

    public function test_the_preview_opens_with_what_is_left_says_what_the_copy_would_and_writes_nothing(): void
    {
        $estimate = $this->estimate();
        $copies = app(EstimateCopies::class);
        $this->assertSame([[1, 2, 3], '2027-02-03', true, false], [($opens = $copies->preview($estimate))->chosen, $opens->date, $opens->canCopy(), $opens->offersTheTick()]);
        $this->copy($estimate, [2]);

        $rows = $this->everyRow();
        $opens = $copies->preview($estimate->id);
        $this->assertSame([[1, 3], [], true, true], [$opens->chosen, $opens->refusals, $opens->canCopy(), $opens->offersTheTick()]);
        $this->assertSame([[], [Reasons::NO_LINES_CHOSEN]], [($none = $copies->preview($estimate, []))->chosen, self::reasons($none->refusals)]);
        $this->assertSame([[1, 2], [Reasons::LINE_TAKEN], false], [($taken = $copies->preview($estimate, [2, 1]))->chosen, self::reasons($taken->refusals), $taken->canCopy()]);
        $this->assertTrue($copies->preview($estimate, [2, 1], again: true)->canCopy());
        $this->assertSame($rows, $this->everyRow());

        $this->copy($estimate, [1, 3]);
        $this->assertSame([[], [], false], [($all = $copies->preview($estimate))->chosen, $all->refusals, $all->canCopy()], 'nothing is left to choose, and nothing is wrong');
        $this->answer($estimate, 'declined');
        $this->assertSame([Reasons::ESTIMATE_DECLINED_OR_WITHDRAWN], self::reasons($copies->preview($estimate)->refusals));
    }

    public function test_the_same_form_gives_the_first_draft_before_any_tick_is_asked(): void
    {
        $estimate = $this->estimate();
        $first = $this->copy($estimate, [1, 2], form: 'one form');
        $rows = $this->everyRow();
        $this->assertSame([$first->id, $rows], [$this->copy($estimate, [1, 2], form: 'one form')->id, $this->everyRow()]);

        app(Invoices::class)->issue($first->id);
        $this->answer($estimate, 'declined');
        $rows = $this->everyRow();
        $this->assertSame([$first->id, $rows], [$this->copy($estimate, [3], form: 'one form')->id, $this->everyRow()], 'also once it is issued and the estimate is declined');

        foreach ([[$this->estimate(), md5('one form')], [$estimate, 'one form']] as [$of, $key]) {
            try {
                app(EstimateCopies::class)->toInvoiceDraft($of, [1], false, $key);
                $this->fail('That key is not this copy\'s.');
            } catch (InvalidArgumentException) {
                $this->assertSame(2, EstimateInvoicing::query()->count());
            }
        }

        // A key a hand-made draft has is not a copy's, and gives nobody's draft back.
        $other = $this->estimate();
        app(InvoiceDrafts::class)->create(['contact_id' => $other->contact_id], RequestKeys::asFormKey(md5('typed')));

        try {
            $this->copy($other, [1], form: 'typed');
            $this->fail('That draft was not copied from the estimate.');
        } catch (InvalidArgumentException) {
            $this->assertSame(2, EstimateInvoicing::query()->count());
        }
    }

    public function test_a_form_whose_draft_was_discarded_makes_no_second_one(): void
    {
        $estimate = $this->estimate();
        app(InvoiceDrafts::class)->discard($this->copy($estimate, [1], form: 'one form'));
        $this->assertSame([Reasons::COPIED_DRAFT_DISCARDED], $this->refusedBy(fn () => $this->copy($estimate, [1], form: 'one form')));
        $this->assertSame([0, 0], array_slice($this->counts($estimate), 0, 2));
        $this->copy($estimate, [1], form: 'another form');
        $this->assertSame([34000, 34000], array_slice($this->counts($estimate), 0, 2), 'a new form does');
    }

    public function test_a_copy_locks_the_contact_the_estimate_and_the_ledger_and_no_draft_that_is_there(): void
    {
        $this->showLocksInQueries();
        $estimate = $this->estimate();
        $copy = fn (): InvoiceDraft => $this->copy($estimate, [1], form: 'one form');
        $held = [['contacts', $estimate->contact_id], ['estimates', $estimate->id], ['sequences', 'journal']];
        $locks = static fn (array $locks): array => array_map(static fn (array $lock): array => [$lock[0], is_numeric($lock[1]) ? (int) $lock[1] : $lock[1]], $locks);
        $this->assertSame([...$held, ['invoice_drafts', RequestKeys::asFormKey(md5('one form'))]], $locks($this->locksOf($copy)), 'the last looks for a draft of its own key, and finds none');
        $this->assertSame($held, $locks($this->locksOf($copy)), 'the form sent again reads the first draft plainly');
    }

    // What counts -------------------------------------------------------------------------------------------

    public function test_a_line_counts_from_its_copy_until_the_draft_is_discarded_or_the_invoice_void(): void
    {
        $estimate = $this->estimate();
        $this->assertSame([0, 0, 37500, [[], [], []]], $this->counts($estimate));

        $this->travelTo('2027-02-05 12:00:00');
        $draft = $this->copy($estimate, [1, 2]);
        $on = ['an invoice draft of February 5, 2027'];
        $this->assertSame($asDraft = [36000, 36000, 1500, [$on, $on, []]], $this->counts($estimate));

        $this->travelTo('2027-02-08 12:00:00');
        $invoice = app(Invoices::class)->issue($draft->id);
        $this->assertSame($asInvoice = [36000, 0, 1500, [[$invoice->number], [$invoice->number], []]], $this->counts($estimate));

        $this->travelTo('2027-02-10 12:00:00');
        app(DocumentVoids::class)->voidInvoice($invoice, '2027-02-10', 'The work is put off.', md5('void'));
        $this->assertSame($nothing = [0, 0, 37500, [[], [], []]], $this->counts($estimate));
        $line = app(EstimateReader::class)->of($estimate)->lines[0];
        $this->assertSame([$invoice->number, '2027-02-10', false], [$line->void[0]->invoice?->number, Dates::plain((string) $line->void[0]->void?->void_date), $line->isInvoiced()], 'the void one is still told of');

        $this->travelTo('2027-02-12 12:00:00');
        $second = $this->copy($estimate, [1, 2]);
        $this->travelTo('2027-02-15 12:00:00');
        app(InvoiceDrafts::class)->discard($second);
        $this->assertSame($nothing, $this->counts($estimate));

        // And each day as it stood at its end.
        $again = ['an invoice draft of February 12, 2027'];
        $this->assertSame([$nothing, $asDraft, $asDraft, $asInvoice, $asInvoice, $nothing, [36000, 36000, 1500, [$again, $again, []]], [36000, 36000, 1500, [$again, $again, []]], $nothing], array_map(
            fn (string $day): array => $this->counts($estimate, $day), ['2027-02-04', '2027-02-05', '2027-02-07', '2027-02-08', '2027-02-09', '2027-02-10', '2027-02-12', '2027-02-14', '2027-02-15'],
        ));
    }

    public function test_a_line_taken_is_taken_whole_whatever_becomes_of_it_in_the_draft(): void
    {
        $estimate = $this->estimate();
        $draft = $this->copy($estimate, [1, 2]);
        $felts = ['description' => 'Something else', 'quantity' => '1', 'unit_price_minor' => 500, 'account_id' => $this->accountId('4020'), 'taxable' => false];
        $bushings = array_diff_key($this->linesOf($draft)[1], ['line_no' => 0]);

        // The price typed over, the two lines turned about, and then the labor removed and another line put in its place.
        $this->changed($draft, [['unit_price_minor' => 1] + $bushings, ['description' => 'Action regulation', 'unit_price_minor' => 20000] + $felts]);
        $this->assertSame([36000, 36000, 1500], array_slice($this->counts($estimate), 0, 3));
        $this->changed($draft, [$felts]);
        $this->assertSame([36000, 36000, 1500], array_slice($this->counts($estimate), 0, 3), 'a line removed from the draft still counts');
        $this->assertSame([Reasons::LINE_TAKEN, Reasons::LINE_TAKEN], $this->refusedBy(fn () => $this->copy($estimate, [1, 2, 3])));

        $invoice = app(Invoices::class)->issue($draft->id);
        $this->assertSame([500, [36000, 0, 1500]], [$invoice->subtotal_minor, array_slice($this->counts($estimate), 0, 3)], 'at the estimate\'s own amounts, not at the invoice\'s');
        $this->changed($another = $this->copy($estimate, [3]), []);
        $this->assertSame([37500, 1500, 0], array_slice($this->counts($estimate), 0, 3), 'and with every line removed');
        app(InvoiceDrafts::class)->discard($another);
        $this->assertSame([36000, 0, 1500], array_slice($this->counts($estimate), 0, 3));
    }

    public function test_a_line_taken_again_with_the_tick_shows_on_both_and_counts_once(): void
    {
        $estimate = $this->estimate();
        $first = app(Invoices::class)->issue($this->copy($estimate, [2])->id);
        $second = $this->copy($estimate, [1, 2], again: true);
        $draft = 'an invoice draft of February 3, 2027';
        $this->assertSame([36000, 34000, 1500, [[$draft], [$first->number, $draft], []]], $this->counts($estimate), 'on an invoice and a draft, it is not only on a draft');
        $this->assertSame([Reasons::LINE_TAKEN], $this->refusedBy(fn () => $this->copy($estimate, [2]), "\"Key bushings\" is on {$first->number} and {$draft} already."));

        $second = app(Invoices::class)->issue($second->id);
        $this->assertSame([36000, 0, 1500, [[$second->number], [$first->number, $second->number], []]], $this->counts($estimate));
        $this->assertSame([], app(EstimatesCheck::class)->run());

        app(DocumentVoids::class)->voidInvoice($first, '2027-02-03', 'Not wanted', md5('void'));
        $this->assertSame([36000, 0, 1500, [[$second->number], [$second->number], []]], $this->counts($estimate), 'one void, the other still counts');
    }

    public function test_an_invoice_corrected_with_void_and_copy_keeps_the_line_on_the_copy(): void
    {
        $estimate = $this->estimate();
        $first = app(Invoices::class)->issue($this->copy($estimate, [1])->id);
        $this->travelTo('2027-02-06 12:00:00');
        $corrected = app(DocumentVoids::class)->voidAndCopy($first, '2027-02-06', 'A wrong address', md5('void'))->draft;
        $this->assertSame([34000, 34000, 3500, [['an invoice draft of February 6, 2027'], [], []]], $this->counts($estimate));
        $this->assertSame([Reasons::LINE_TAKEN], $this->refusedBy(fn () => $this->copy($estimate, [1])));

        $second = app(Invoices::class)->issue($corrected->id);
        $this->assertSame([[34000, 0, 3500], [$second->number]], [array_slice($this->counts($estimate), 0, 3), $this->counts($estimate)[3][0]]);
        $third = app(DocumentVoids::class)->voidAndCopy($second, '2027-02-06', 'Again', md5('void again'))->draft;
        $this->assertSame([34000, 34000, 3500], array_slice($this->counts($estimate), 0, 3));
        $this->assertSame([34000, 0, 3500, [[$first->number], [], []]], $this->counts($estimate, '2027-02-05'));
        $this->assertSame([], app(EstimatesCheck::class)->run());

        app(InvoiceDrafts::class)->discard($third);
        $this->assertSame([0, 0, 37500], array_slice($this->counts($estimate), 0, 3), 'the copy discarded, the line is left again');
    }

    /**
     * Known: a draft "Void and copy" made and that was discarded later is not
     * shown as an earlier day stood, since nothing kept says what it was a copy
     * of (LinePlaces). No page shows an earlier day; a copy made from the
     * estimate itself is shown, because the history has its discard.
     */
    public function test_an_earlier_day_does_not_show_a_corrected_draft_that_was_discarded_later(): void
    {
        $estimate = $this->estimate();
        $invoice = app(Invoices::class)->issue($this->copy($estimate, [1])->id);
        $corrected = app(DocumentVoids::class)->voidAndCopy($invoice, '2027-02-03', 'A wrong address', md5('void'))->draft;
        $own = $this->copy($estimate, [2]);
        $this->travelTo('2027-02-05 12:00:00');
        $onTheThird = [['an invoice draft of February 3, 2027'], ['an invoice draft of February 3, 2027'], []];
        $this->assertSame($onTheThird, $this->counts($estimate, '2027-02-03')[3]);

        app(InvoiceDrafts::class)->discard($corrected);
        app(InvoiceDrafts::class)->discard($own);
        $this->assertSame([[], $onTheThird[1], []], $this->counts($estimate, '2027-02-03')[3], 'the first line was on a draft that day too');
        $this->assertSame([[], [], []], $this->counts($estimate)[3], 'now is right');
    }

    public function test_a_later_draft_with_a_discarded_ones_number_is_not_the_copys(): void
    {
        $estimate = $this->estimate(['contact_id' => $this->contactOfNeitherKind()->id]);
        $draft = $this->copy($estimate, [1]);
        app(InvoiceDrafts::class)->discard($draft);

        // As a restored install could give it: ids go on from the highest that is there.
        $typed = InvoiceDraft::query()->create(['id' => $draft->id, 'contact_id' => $estimate->contact_id, 'issue_date' => '2027-02-03', 'version' => 1, 'form_key' => RequestKeys::asFormKey(md5('typed'))]);
        $this->assertSame([0, 0, 37500, [[], [], []]], $this->counts($estimate));
        $this->assertNull(app(CopiedDrafts::class)->estimateOf($typed));
        $this->assertContains(Reasons::NOT_A_CUSTOMER, self::reasons(app(InvoiceDrafts::class)->view($typed)->refusals));
        $this->assertSame([Reasons::COPIED_DRAFT_DISCARDED], $this->refusedBy(fn () => app(EstimateCopies::class)->toInvoiceDraft($estimate, [1], false, EstimateInvoicing::query()->sole()->request_key)));
    }

    // The books ---------------------------------------------------------------------------------------------

    public function test_only_issuing_changes_a_report_and_by_exactly_what_an_invoice_typed_by_hand_does(): void
    {
        $estimate = $this->estimate();
        $reports = fn (): array => $this->everyReport('2027-01-01', '2027-03-31', '2027-02-03');
        $before = $reports();
        $entries = LedgerEntry::query()->count();

        DB::beginTransaction();
        $copied = $this->copy($estimate, [1, 2, 3]);
        $this->assertSame($before, $reports(), 'a copy');
        $lines = array_map(static fn (array $line): array => array_diff_key($line, ['line_no' => 0]), $this->linesOf($copied));
        $this->changed($copied, $lines);
        $this->assertSame($before, $reports(), 'a change of its draft');
        app(InvoiceDrafts::class)->discard($copied);
        $this->assertSame([$before, $entries], [$reports(), LedgerEntry::query()->count()], 'its discard');

        $byCopy = app(Invoices::class)->issue($this->copy($estimate, [1, 2, 3])->id);
        $copiedReports = $reports();
        $figures = $byCopy->only(['number', 'subtotal_minor', 'taxable_minor', 'tax_minor', 'total_minor', 'due_date', 'terms_days', 'note']);
        $entry = $this->entryOf($byCopy);
        DB::rollBack();
        $this->assertSame($before, $reports());

        $typed = app(InvoiceDrafts::class)->create(['contact_id' => $estimate->contact_id, 'issue_date' => '2027-02-03', 'lines' => $lines]);
        $byHand = app(Invoices::class)->issue($typed->id);
        $this->assertSame([$figures, $entry], [$byHand->only(array_keys($figures)), $this->entryOf($byHand)]);
        $this->assertNotSame($before, $copiedReports);
        // The two entries are one row each, written one after the other: on a server their ids may differ, and nothing else.
        $this->assertSame(self::withoutIds($copiedReports, $byCopy), self::withoutIds($reports(), $byHand));
    }

    /** @return list<array{int, int}> the accounts and amounts its entry posts */
    private function entryOf(Invoice $invoice): array
    {
        return DB::table('ledger_lines')->where('entry_id', $invoice->entry_id)->orderBy('id')->get()->map(static fn (object $line): array => [(int) $line->account_id, (int) $line->amount_minor])->all();
    }

    /** The reports with the invoice's own ids and its entry's named, not numbered. */
    private static function withoutIds(mixed $reads, Invoice $invoice): mixed
    {
        if (! is_array($reads)) {
            return $reads;
        }

        foreach ($reads as $key => $value) {
            $reads[$key] = match (true) {
                in_array($key, ['entry_id', 'entryId'], true) && $value === $invoice->entry_id => 'its entry',
                default => self::withoutIds($value, $invoice),
            };
        }

        return $reads;
    }

    // An estimate with an invoiced line is not replaced (R216) --------------------------------------------------

    public function test_an_estimate_with_a_line_on_a_draft_or_an_invoice_is_not_replaced(): void
    {
        $estimate = $this->estimate();
        $waiting = app(EstimateDrafts::class)->replacing($estimate);
        $draft = $this->copy($estimate, [2]);
        $says = 'A line of EST-0001 is on an invoice draft of February 3, 2027, so it is not replaced. For more work, write a new estimate.';
        $refused = [Reasons::ESTIMATE_HAS_INVOICED_LINES];

        $this->assertFalse(app(EstimateReader::class)->of($estimate)->mayBeReplaced());
        $this->assertSame($refused, $this->refusedBy(fn () => app(EstimateDrafts::class)->replacing($estimate), $says));
        $this->assertSame($refused, $this->refusedBy(fn () => app(Estimates::class)->issue($waiting), $says), 'also a draft made before the copy');
        $this->assertSame($refused, self::reasons(app(Estimates::class)->preview($waiting, 1)->view->refusals));

        $invoice = app(Invoices::class)->issue($draft->id);
        $this->assertSame($refused, $this->refusedBy(fn () => app(Estimates::class)->issue($waiting), "A line of EST-0001 is on {$invoice->number}, so it is not replaced."));
        app(DocumentVoids::class)->voidInvoice($invoice, '2027-02-03', 'Not wanted', md5('void'));
        $this->assertTrue(app(EstimateReader::class)->of($estimate)->mayBeReplaced());
        app(InvoiceDrafts::class)->discard($this->copy($estimate, [1]));
        $this->assertSame('EST-0002', app(Estimates::class)->issue($waiting)->number, 'void and discarded, nothing holds it');
        $this->assertSame([], app(EstimatesCheck::class)->run());
    }

    // A new contact becomes a customer (R214) -----------------------------------------------------------------------

    public function test_a_contact_is_made_a_customer_by_the_invoice_and_by_nothing_before_it(): void
    {
        $studio = $this->contactOfNeitherKind();
        $estimate = $this->estimate(['contact_id' => $studio->id]);
        $isCustomer = static fn (): bool => Contact::query()->findOrFail($studio->id)->is_customer;
        $draft = $this->copy($estimate, [1, 2]);
        $this->assertFalse($isCustomer(), 'not at the copy');

        $rows = $this->everyRow();
        $view = app(InvoiceDrafts::class)->view($draft);
        $this->assertSame([[], true, true, $rows], [$view->refusals, $view->canIssue(), $view->makesCustomer, $this->everyRow()], 'the preview says it, and writes nothing');
        $this->changed($draft, [array_diff_key($this->linesOf($draft)[0], ['line_no' => 0])]);
        $this->assertSame([false, true], [$isCustomer(), app(InvoiceDrafts::class)->view($draft->id)->makesCustomer], 'not when it is changed');

        $invoice = app(Invoices::class)->issue($draft->id);
        $this->assertTrue($isCustomer());
        $line = HistoryEntry::query()->where('action', Action::CONTACT_BECAME_CUSTOMER)->sole();
        $issued = HistoryEntry::query()->where(['action' => Action::INVOICE_ISSUED, 'subject_id' => $invoice->id])->sole();
        $this->assertSame([Action::SUBJECT_CONTACT, $studio->id, $issued->batch, ['is_customer' => false]], [$line->subject_type, $line->subject_id, $line->batch, $line->old_values]);
        $this->assertEquals(['is_customer' => true, 'invoice_id' => $invoice->id, 'number' => $invoice->number], $line->new_values);
        $this->assertSame([], app(EstimatesCheck::class)->run());

        // Asked again it is the same invoice, and the next one makes nobody anything.
        $rows = $this->everyRow();
        $this->assertSame([$invoice->id, $rows], [app(Invoices::class)->issue($draft->id)->id, $this->everyRow()]);
        $next = $this->copy($estimate, [2], again: true);
        $this->assertFalse(app(InvoiceDrafts::class)->view($next)->makesCustomer);
        app(Invoices::class)->issue($next->id);
        app(DocumentVoids::class)->voidInvoice($invoice, '2027-02-03', 'Not wanted', md5('void'));
        $this->assertSame([true, 1], [$isCustomer(), HistoryEntry::query()->where('action', Action::CONTACT_BECAME_CUSTOMER)->count()], 'a void takes nothing back');
    }

    public function test_a_refused_issue_takes_the_mark_back(): void
    {
        $studio = $this->contactOfNeitherKind();
        $draft = $this->copy($this->estimate(['contact_id' => $studio->id]), [1]);
        $lines = [array_diff_key($this->linesOf($draft)[0], ['line_no' => 0])];
        app(Lock::class)->close('2027-01-31');

        // refusedBy() compares every row of every table: the contact is as it was, and so is the draft.
        $this->changed($draft, $lines, ['issue_date' => '2027-01-31']);
        $this->assertContains(Reasons::DATE_IN_CLOSED_BOOKS, $this->refusedBy(fn () => app(Invoices::class)->issue($draft->id)));
        $this->changed($draft, []);
        $this->assertContains(Reasons::NO_LINES, $reasons = $this->refusedBy(fn () => app(Invoices::class)->issue($draft->id)));
        $this->assertNotContains(Reasons::NOT_A_CUSTOMER, $reasons);
        $this->changed($draft, $lines, ['issue_date' => '2027-02-03']);
        $this->assertSame([Reasons::DRAFT_CHANGED_ELSEWHERE], $this->refusedBy(fn () => app(Invoices::class)->issue($draft->id, 1)));

        app(Contacts::class)->retire($studio);
        $this->assertSame([Reasons::CUSTOMER_RETIRED], $this->refusedBy(fn () => app(Invoices::class)->issue($draft->id)), 'a retired contact is refused as ever');
        app(Contacts::class)->restore($studio);
        $this->assertFalse(Contact::query()->findOrFail($studio->id)->is_customer);
        $this->assertSame($studio->id, app(Invoices::class)->issue($draft->id)->contact_id);
    }

    public function test_a_draft_that_came_from_no_estimate_is_treated_as_before(): void
    {
        $studio = $this->contactOfNeitherKind();
        $hall = app(Contacts::class)->create(['name' => 'Oxbrindle Village Hall', 'is_customer' => false, 'is_vendor' => false]);
        $copied = $this->copy($this->estimate(['contact_id' => $studio->id]), [1]);
        $lines = [array_diff_key($this->linesOf($copied)[0], ['line_no' => 0])];

        // Typed by hand for the same contact, while a copied draft of theirs is there.
        foreach ([null, RequestKeys::asFormKey(md5('typed'))] as $formKey) {
            $typed = app(InvoiceDrafts::class)->create(['contact_id' => $studio->id, 'lines' => $lines], $formKey);
            $this->assertSame([[Reasons::NOT_A_CUSTOMER], false], [self::reasons(($view = app(InvoiceDrafts::class)->view($typed))->refusals), $view->makesCustomer]);
            $this->assertSame([Reasons::NOT_A_CUSTOMER], $this->refusedBy(fn () => app(Invoices::class)->issue($typed->id), 'Fennimore Dance Studio is not marked a customer.'));
        }

        // The copied draft given to someone else who is not a customer: the estimate was not theirs.
        $this->changed($copied, $lines, ['contact_id' => $hall->id]);
        $this->assertSame([Reasons::NOT_A_CUSTOMER], $this->refusedBy(fn () => app(Invoices::class)->issue($copied->id), 'Oxbrindle Village Hall is not marked a customer.'));
        $this->assertSame([Reasons::NOT_A_CUSTOMER], self::reasons(InvoiceDrafts::customerRefusals($studio)));

        // A customer's: the same questions of the database, and in the same order, as before there were estimates.
        $okafor = app(InvoiceDrafts::class)->create(['contact_id' => $this->customerIds['okafor'], 'lines' => $lines]);
        $asked = [];
        DB::listen(static function ($query) use (&$asked): void {
            $asked[] = $query->sql;
        });
        $this->assertFalse(app(InvoiceDrafts::class)->view($okafor)->makesCustomer);
        app(Invoices::class)->issue($okafor->id);
        $this->assertSame([], array_values(array_filter($asked, static fn (string $sql): bool => str_contains($sql, 'estimate'))), 'no table of estimates is read');
        $this->assertSame([], array_values(array_filter($asked, static fn (string $sql): bool => preg_match('/^update [`"]contacts/', $sql) === 1)), 'and no contact is written');
        $this->assertSame(0, HistoryEntry::query()->where('action', Action::CONTACT_BECAME_CUSTOMER)->count());
    }

    public function test_issuing_locks_the_same_rows_in_the_same_order_with_an_estimate_or_without(): void
    {
        $this->showLocksInQueries();
        $studio = $this->contactOfNeitherKind();
        $copied = $this->copy($this->estimate(['contact_id' => $studio->id]), [1]);
        $typed = app(InvoiceDrafts::class)->create(['contact_id' => $this->customerIds['westbrook'], 'lines' => [array_diff_key($this->linesOf($copied)[0], ['line_no' => 0])]]);
        $tables = fn (InvoiceDraft $draft): array => array_column($this->locksOf(fn () => app(Invoices::class)->issue($draft->id)), 0);
        $this->assertSame($of = $tables($typed), $tables($copied));
        $this->assertSame(['invoice_drafts', 'contacts', 'sequences', 'sequences'], array_slice($of, 0, 4));
    }

    // The check ---------------------------------------------------------------------------------------------

    public function test_the_check_says_nothing_while_no_line_is_copied_and_names_each_fault(): void
    {
        $run = fn (): array => array_map(static fn (LedgerFault $fault): string => $fault->code, app(EstimatesCheck::class)->run());
        $studio = $this->contactOfNeitherKind();
        $estimate = $this->estimate(['contact_id' => $studio->id]);
        [$exit, $output] = $this->artisanRun('anvil:documents:check');
        $this->assertSame(0, $exit, $output);
        $this->assertStringNotContainsString('copied to an invoice is', $output);

        $invoice = app(Invoices::class)->issue($this->copy($estimate, [1])->id);
        $this->copy($estimate, [1, 2], again: true);
        $other = $this->estimate();
        [$exit, $output] = $this->artisanRun('anvil:documents:check');
        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('Every line copied to an invoice is an estimate\'s, and is on no more invoices than it was copied times.', $output);

        $faults = [
            'replaced_once_invoiced' => static fn () => DB::table('estimates')->where('id', $other->id)->update(['replaces_estimate_id' => $estimate->id, 'contact_id' => $studio->id]),
            'customer_by_no_invoice' => static fn () => DB::table('activity_history')->where('action', Action::CONTACT_BECAME_CUSTOMER)->update(['new_values' => json_encode(['is_customer' => true, 'invoice_id' => 999, 'number' => 'INV-9999'])]),
        ];

        if (! $this->onMysqlFamily()) {
            $faults['invoicing_without_line'] = static function (): void {
                DB::statement('pragma defer_foreign_keys = on');
                DB::table('estimate_invoicings')->where('invoice_draft_id', '>', 0)->orderBy('id')->limit(1)->update(['estimate_line_id' => 999]);
            };
            $faults['line_counted_twice'] = static function () use ($invoice): void {
                // One copy with two rows for the line, both standing: what its key stops.
                DB::statement('drop index estimate_invoicings_request_key_estimate_line_id_unique');
                $row = (array) DB::table('estimate_invoicings')->orderBy('id')->first();
                DB::table('estimate_invoicings')->insert(['id' => 99, 'draft_line_no' => 2] + $row);
                self::assertSame($invoice->id, (int) DB::table('invoice_drafts')->where('id', $row['invoice_draft_id'])->value('issued_invoice_id'));
            };
        }

        foreach ($faults as $code => $spoil) {
            DB::beginTransaction();
            $this->assertSame([], $run());
            $spoil();
            $this->assertContains($code, $run(), $code);
            DB::rollBack();
        }

        $this->assertSame([], $run());
    }
}
