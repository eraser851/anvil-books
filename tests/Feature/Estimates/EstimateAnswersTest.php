<?php

namespace Tests\Feature\Estimates;

use Anvil\Platform\SettingsStore;
use App\Contacts\Contacts;
use App\Estimates\EstimateAnswers;
use App\Estimates\EstimateDrafts;
use App\Estimates\EstimateReader;
use App\Estimates\EstimateReading;
use App\Estimates\Estimates;
use App\Estimates\EstimatesCheck;
use App\History\Action;
use App\Ledger\Dates;
use App\Ledger\LedgerFault;
use App\Ledger\Lock;
use App\Ledger\Reasons;
use App\Ledger\Refused;
use App\Models\Estimate;
use App\Models\EstimateAnswer;
use App\Models\EstimateDraft;
use App\Models\EstimateDraftLine;
use App\Models\HistoryEntry;
use Closure;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\SetsUpLarkspurInvoicing;
use Tests\Support\ShowsLocksInQueries;
use Tests\Support\SnapshotsBooks;
use Tests\TestCase;

/**
 * What becomes of an issued estimate (the plan for 0.13, order step 4; no pages
 * yet): its answers, of which the one recorded last counts; the changed offer
 * that takes its place, from the moment that one is issued; the one word it
 * reads on a day, and what may be done with it then; every refusal, which
 * writes nothing; and what anvil:documents:check says of all this.
 *
 * On top of the ledger fixture and the invoicing fixture's setup (February 1,
 * 2027). The estimates fixture is LarkspurEstimatesReplayTest's.
 */
class EstimateAnswersTest extends TestCase
{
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

    private function drafts(): EstimateDrafts
    {
        return app(EstimateDrafts::class);
    }

    /** An issued estimate for the choir, dated today: labor of $340.00 and parts of $20.00, taxable. @param array<string, mixed> $fields */
    private function estimate(array $fields = []): Estimate
    {
        return app(Estimates::class)->issue($this->drafts()->create($fields + ['contact_id' => $this->customerIds['westbrook'], 'lines' => [
            ['description' => 'Action regulation', 'quantity' => '1', 'unit_price_minor' => 34000, 'account_id' => $this->accountId('4020'), 'taxable' => false],
            ['item_id' => $this->itemIds['parts'], 'description' => 'Key bushings', 'quantity' => '2', 'unit_price_minor' => 1000],
        ]]));
    }

    private function answer(Estimate $estimate, string $answer, string $date = '2027-02-03', ?string $note = null, ?string $form = null): EstimateAnswer
    {
        static $forms = 0;

        return app(EstimateAnswers::class)->record($estimate, ['answer' => $answer, 'date' => $date, 'note' => $note], md5($form ?? 'form '.++$forms));
    }

    private function reading(Estimate $estimate, ?string $day = null): EstimateReading
    {
        return $day === null ? app(EstimateReader::class)->of($estimate) : app(EstimateReader::class)->on($day, [$estimate])[$estimate->id];
    }

    /** @return array{string, bool, bool, bool} what it reads, and whether it may be answered, replaced and invoiced */
    private function reads(Estimate $estimate, ?string $day = null): array
    {
        $reading = $this->reading($estimate, $day);

        return [$reading->words(), $reading->mayBeAnswered(), $reading->mayBeReplaced(), $reading->mayBeInvoiced()];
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

    // Answers ---------------------------------------------------------------------------------------------

    public function test_an_answer_is_one_row_and_one_history_line_and_nothing_else(): void
    {
        $estimate = $this->estimate();
        $this->travelTo('2027-03-02 12:00:00');
        app(Lock::class)->close('2027-02-28');
        $before = $this->everyRow();
        $answer = $this->answer($estimate, 'accepted', '2027-02-03', "  By phone \n");
        $this->assertSame(['accepted', '2027-02-03', 'By phone', '2027-03-02 12:00:00'], [$answer->answer, $answer->fresh()->answer_date, $answer->note, $answer->fresh()->recorded_at->format('Y-m-d H:i:s')], 'dated in closed books, on the estimate\'s own date');

        $after = $this->everyRow();
        $this->assertCount(1, $after['estimate_answers']);
        $this->assertCount(count($before['activity_history']) + 1, $after['activity_history']);
        unset($before['estimate_answers'], $before['activity_history'], $after['estimate_answers'], $after['activity_history']);
        $this->assertSame($before, $after, 'no other table has another row, or a changed one');

        $line = HistoryEntry::query()->orderByDesc('id')->firstOrFail();
        $this->assertSame([Action::ESTIMATE_ANSWERED, Action::SUBJECT_ESTIMATE, $estimate->id, null], [$line->action, $line->subject_type, $line->subject_id, $line->old_values]);
        $this->assertEquals(['number' => 'EST-0001', 'answer_id' => $answer->id, 'answer' => 'accepted', 'answer_date' => '2027-02-03', 'note' => 'By phone'], $line->new_values);
    }

    public function test_every_reason_an_answer_is_refused_is_named_and_writes_nothing(): void
    {
        $estimate = $this->estimate();
        $record = static fn (array $fields): Closure => static fn () => app(EstimateAnswers::class)->record($estimate, $fields + ['answer' => 'accepted', 'date' => '2027-02-03'], md5('refused'));

        $this->assertSame([Reasons::ANSWER_BEFORE_ESTIMATE], $this->refusedBy($record(['date' => '2027-02-02']), 'The answer\'s date, February 2, 2027, is before the date of EST-0001, February 3, 2027.'));
        $this->assertSame([Reasons::ANSWER_UNKNOWN], $this->refusedBy($record(['answer' => 'maybe'])));
        $this->assertSame([Reasons::ANSWER_UNKNOWN], $this->refusedBy($record(['answer' => null])));
        $this->assertSame([Reasons::DATE_REQUIRED], $this->refusedBy($record(['date' => ' ']), 'The answer needs a date.'));
        $this->assertSame([Reasons::DATE_INVALID], $this->refusedBy($record(['date' => '2027-02-30'])));
        $this->assertSame([Reasons::TOO_LONG], $this->refusedBy($record(['note' => str_repeat('é', 501)])));
        $this->assertSame([Reasons::ANSWER_UNKNOWN, Reasons::DATE_INVALID, Reasons::TOO_LONG], $this->refusedBy($record(['answer' => 'Accepted', 'date' => 'today', 'note' => str_repeat('a', 501)])), 'all of them at once');
        $this->assertSame(500, mb_strlen((string) $this->answer($estimate, 'accepted', note: str_repeat('é', 500))->fresh()->note));

        app(Estimates::class)->issue($this->drafts()->replacing($estimate));
        $this->assertSame([Reasons::ESTIMATE_REPLACED], $this->refusedBy($record([]), 'EST-0001 was replaced by EST-0002, so it takes no answer.'));
        $this->assertSame(1, EstimateAnswer::query()->count());
    }

    public function test_the_answer_recorded_last_counts_whatever_its_date_and_the_earlier_ones_are_kept(): void
    {
        $estimate = $this->estimate(['good_until' => '2027-02-10']);
        $this->travelTo('2027-02-08 12:00:00');
        $first = $this->answer($estimate, 'accepted', '2027-02-08', 'By phone');
        $kept = $first->fresh()->getAttributes();
        $this->assertSame(['accepted', true, true, true], $this->reads($estimate));

        // Recorded after it, with an earlier date: it counts.
        $this->travelTo('2027-02-09 12:00:00');
        $this->answer($estimate, 'declined', '2027-02-05');
        $this->assertSame(['declined', true, true, false], $this->reads($estimate));
        $this->answer($estimate, 'withdrawn', '2027-02-04');
        $this->assertSame(['withdrawn', true, true, false], $this->reads($estimate));

        // Also once the offer ran out, and in the same second as another.
        $this->travelTo('2027-02-20 12:00:00');
        $this->answer($estimate, 'declined', '2027-02-20');
        $last = $this->answer($estimate, 'accepted', '2027-02-20');
        $this->assertSame([['accepted', true, true, true], $last->id], [$this->reads($estimate), $this->reading($estimate)->answer?->id]);

        $this->assertSame($kept, $first->fresh()->getAttributes());
        $this->assertSame(['accepted', 'declined', 'withdrawn', 'declined', 'accepted'], $estimate->answers()->pluck('answer')->all());
        $this->assertSame(['open', 'accepted', 'withdrawn', 'withdrawn', 'accepted'], array_map(fn (string $day): string => $this->reads($estimate, $day)[0], ['2027-02-07', '2027-02-08', '2027-02-09', '2027-02-19', '2027-02-20']));
    }

    public function test_an_answer_dated_after_today_is_taken_and_counts_at_once(): void
    {
        $estimate = $this->estimate();
        $this->answer($estimate, 'accepted', '2027-03-15');
        $this->assertSame(['accepted', 'accepted'], [$this->reads($estimate)[0], $this->reads($estimate, '2027-02-03')[0]]);
    }

    public function test_the_same_form_gives_the_first_answer_even_once_the_estimate_is_replaced(): void
    {
        $estimate = $this->estimate();
        $first = $this->answer($estimate, 'accepted', form: 'one form');
        app(Estimates::class)->issue($this->drafts()->replacing($estimate));
        $rows = $this->everyRow();
        $again = $this->answer($estimate, 'declined', '2027-02-01', form: 'one form');
        $this->assertSame([$first->id, 'accepted', false, $rows], [$again->id, $again->answer, $again->wasRecentlyCreated, $this->everyRow()]);

        foreach (['another estimate\'s key' => md5('one form'), 'no key' => 'one form'] as $what => $key) {
            try {
                app(EstimateAnswers::class)->record($this->estimate(), ['answer' => 'accepted', 'date' => '2027-02-03'], $key);
                $this->fail($what);
            } catch (InvalidArgumentException) {
                $this->assertSame(1, EstimateAnswer::query()->count(), $what);
            }
        }
    }

    public function test_an_answer_locks_its_estimate_and_nothing_else(): void
    {
        $this->showLocksInQueries();
        $estimate = $this->estimate();
        $locks = $this->locksOf(fn () => $this->answer($estimate, 'accepted'));
        $this->assertSame([['estimates', $estimate->id]], array_map(static fn (array $lock): array => [$lock[0], (int) $lock[1]], $locks));
    }

    // What an estimate reads ------------------------------------------------------------------------------

    public function test_an_offer_stands_on_its_last_day_and_is_out_of_date_from_the_next(): void
    {
        [$offer, $forever] = [$this->estimate(['good_until' => '2027-02-10']), $this->estimate()];
        $this->assertSame([['open', true, true, true], ['open', true, true, true], ['out of date', true, true, true]], [$this->reads($offer, '2027-02-03'), $this->reads($offer, '2027-02-10'), $this->reads($offer, '2027-02-11')]);
        $this->assertSame([null, '2027-02-11', 'Out of date'], [$this->reading($offer, '2027-02-10')->outOfDateSince(), $this->reading($offer, '2028-01-01')->outOfDateSince(), $this->reading($offer, '2028-01-01')->state->label()]);
        $this->assertSame('open', $this->reads($forever, '2099-12-31')[0], 'with no good-until date it never runs out');

        // Today is the install's own day, which is not the day in UTC: 11 at night, and an hour later.
        app(SettingsStore::class)->write(['timezone' => 'America/Chicago']);
        $this->travelTo('2027-02-11 05:00:00');
        $this->assertSame('open', $this->reads($offer)[0]);
        $this->travelTo('2027-02-11 06:00:00');
        $this->assertSame('out of date', $this->reads($offer)[0]);
        $this->assertSame([], app(EstimateReader::class)->on('2027-02-02', [$offer]), 'before it was issued it is not there');
    }

    public function test_an_estimate_reads_replaced_once_the_new_one_is_issued_and_not_when_its_draft_is_made(): void
    {
        $old = $this->estimate(['good_until' => '2027-03-05']);
        $this->answer($old, 'accepted');
        $rows = $old->fresh()->getAttributes();
        $this->drafts()->discard($this->drafts()->replacing($old));
        $this->assertSame(['accepted', true, true, true], $this->reads($old), 'a discarded draft leaves it as it was');

        $draft = $this->drafts()->replacing($old);
        $this->travelTo('2027-02-05 12:00:00');
        $this->assertSame([['accepted', true, true, true], null], [$this->reads($old), $this->reading($old)->replacedBy], 'a draft that is to replace it changes nothing');
        $this->answer($old, 'declined', '2027-02-05');

        $new = app(Estimates::class)->issue($draft);
        $this->assertSame([['replaced by EST-0002', false, false, false], $new->id, 'declined'], [$this->reads($old), $this->reading($old)->replacedBy?->id, $this->reading($old)->answer?->answer]);
        $this->assertSame([$rows, 'open'], [$old->fresh()->getAttributes(), $this->reads($new)[0]], 'the old row is not touched, and the new one has no answer');
        $this->assertSame(['accepted', 'accepted', 'replaced by EST-0002'], array_map(fn (string $day): string => $this->reads($old, $day)[0], ['2027-02-03', '2027-02-04', '2027-02-05']));
        $this->assertSame([$old->id => 'replaced by EST-0002', $new->id => 'open'], array_map(static fn (EstimateReading $reading): string => $reading->words(), app(EstimateReader::class)->now(Estimate::query()->orderBy('id')->get())));
    }

    // Replacing -------------------------------------------------------------------------------------------

    public function test_a_replacing_draft_starts_with_what_the_old_estimate_says(): void
    {
        $old = $this->estimate(['good_until' => '2027-03-05', 'introduction' => 'The choir\'s piano.', 'notes' => 'Weekdays only.', 'terms' => 'Half now.']);
        $this->travelTo('2027-02-09 12:00:00');
        $key = '0f0e0d0c-0b0a-4908-8706-050403020100';
        $draft = $this->drafts()->replacing($old->id, $key)->fresh();
        $this->assertSame(
            [$old->id, $old->contact_id, 'The choir\'s piano.', 'Weekdays only.', 'Half now.', '2027-02-09', null, 1],
            [$draft->replaces_estimate_id, $draft->contact_id, $draft->introduction, $draft->notes, $draft->terms, Dates::plain((string) $draft->estimate_date), $draft->good_until, $draft->version],
        );
        $columns = ['line_no', 'item_id', 'description', 'quantity', 'unit_price_minor', 'account_id', 'taxable'];
        $this->assertSame($old->lines->map->only($columns)->all(), $draft->lines->map(static fn (EstimateDraftLine $line): array => $line->only($columns))->all());

        app(Estimates::class)->issue($draft);
        $rows = $this->everyRow();
        $this->assertSame([$draft->id, $rows], [$this->drafts()->replacing($old, $key)->id, $this->everyRow()], 'the same form gives the first draft, issued as it is');
    }

    public function test_an_estimate_is_replaced_once_and_the_second_is_refused_wherever_it_shows(): void
    {
        $old = $this->estimate();
        [$one, $two] = [$this->drafts()->replacing($old), $this->drafts()->replacing($old)];
        $new = app(Estimates::class)->issue($one);
        $says = 'EST-0001 was replaced by EST-0002 already. To change the offer again, replace EST-0002.';

        $this->assertSame([Reasons::ESTIMATE_REPLACED], $this->refusedBy(fn () => $this->drafts()->replacing($old), $says));
        $this->assertSame([Reasons::ESTIMATE_REPLACED], $this->refusedBy(fn () => app(Estimates::class)->issue($two), $says));
        $this->assertSame([Reasons::ESTIMATE_REPLACED], array_map(static fn ($refusal): string => $refusal->reason, app(Estimates::class)->preview($two, 1)->view->refusals));
        $this->assertSame([], $this->drafts()->view($one->fresh())->refusals, 'the draft that did replace it has nothing against it');

        // What is written on the draft that came too late can still be saved, and it can be discarded.
        $two = $this->drafts()->update($two, 1, ['contact_id' => $old->contact_id, 'notes' => 'Kept']);
        $this->assertSame('Kept', $two->fresh()->notes);
        $this->drafts()->discard($two);

        // The new one can be replaced in its turn.
        $third = app(Estimates::class)->issue($this->drafts()->replacing($new));
        $this->assertSame(['EST-0003', 'replaced by EST-0002', 'replaced by EST-0003', 'open'], [$third->number, ...array_map(fn (Estimate $estimate): string => $this->reads($estimate)[0], [$old, $new, $third])]);
    }

    public function test_an_estimate_is_replaced_whatever_it_reads_until_then(): void
    {
        foreach (['accepted', 'declined', 'withdrawn', null] as $answer) {
            $old = $this->estimate(['good_until' => '2027-02-03']);
            $answer === null ?: $this->answer($old, $answer);
            $this->travelTo('2027-02-20 12:00:00');
            $this->assertSame($answer ?? 'out of date', $this->reads($old)[0]);
            $this->assertSame("replaced by {$this->replaced($old)->number}", $this->reads($old)[0]);
            $this->travelTo('2027-02-03 12:00:00');
        }
    }

    private function replaced(Estimate $old): Estimate
    {
        return app(Estimates::class)->issue($this->drafts()->replacing($old));
    }

    public function test_a_replacement_is_for_the_same_contact(): void
    {
        $old = $this->estimate();
        $says = 'EST-0001 is for '.$old->to_name.', and the estimate that replaces it is for the same contact.';
        $okafor = ['contact_id' => $this->customerIds['okafor']];

        $this->assertSame([Reasons::REPLACES_ANOTHER_CONTACTS], $this->refusedBy(fn () => $this->drafts()->create($okafor + ['replaces_estimate_id' => $old->id]), $says));
        $draft = $this->drafts()->replacing($old);
        $this->assertSame([Reasons::REPLACES_ANOTHER_CONTACTS], $this->refusedBy(fn () => $this->drafts()->update($draft, 1, $okafor), $says));

        // Nobody chosen is only unfinished.
        $unfinished = $this->drafts()->create(['replaces_estimate_id' => $old->id]);
        $this->assertSame([Reasons::CUSTOMER_REQUIRED, Reasons::NO_LINES], $this->refusedBy(fn () => app(Estimates::class)->issue($unfinished)));

        // Were a draft with another contact there all the same, issuing it would say so.
        EstimateDraft::query()->whereKey($draft->id)->toBase()->update($okafor);
        $this->assertSame([Reasons::REPLACES_ANOTHER_CONTACTS], $this->refusedBy(fn () => app(Estimates::class)->issue($draft->id), $says));
        $this->assertSame('open', $this->reads($old)[0]);

        $hall = app(Contacts::class)->create(['name' => 'Oxbrindle Town Hall', 'is_customer' => false, 'is_vendor' => false]);
        $retired = $this->estimate(['contact_id' => $hall->id]);
        $draft = $this->drafts()->replacing($retired);
        app(Contacts::class)->retire($hall);
        $this->assertSame([Reasons::CUSTOMER_RETIRED], $this->refusedBy(fn () => app(Estimates::class)->issue($draft)));
        $this->assertSame('accepted', $this->answer($retired, 'accepted')->answer, 'an estimate of a retired contact still takes an answer');
    }

    // The check -------------------------------------------------------------------------------------------

    public function test_the_check_says_nothing_of_answers_while_there_are_none_and_names_each_fault(): void
    {
        $run = fn (): array => array_map(static fn (LedgerFault $fault): string => $fault->code, app(EstimatesCheck::class)->run());
        [$old, $other] = [$this->estimate(), $this->estimate(['contact_id' => $this->customerIds['okafor']])];
        [$exit, $output] = $this->artisanRun('anvil:documents:check');
        $this->assertSame(0, $exit, $output);
        $this->assertStringNotContainsStringIgnoringCase('answer and every', $output);

        $answer = $this->answer($old, 'accepted');
        $new = $this->replaced($old);
        [$exit, $output] = $this->artisanRun('anvil:documents:check');
        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('PASS: 3 estimates checked;', $output);
        $this->assertStringContainsString('Every answer and every replacement fits its estimate.', $output, 'recorded in the second it was replaced, it is no fault');

        $faults = [
            'answer_before_estimate' => static fn () => DB::table('estimate_answers')->where('id', $answer->id)->update(['answer_date' => '2027-02-02']),
            'answer_after_replacement' => static fn () => DB::table('estimate_answers')->where('id', $answer->id)->update(['recorded_at' => '2027-02-03 12:00:01']),
            'replacement_differs' => static fn () => DB::table('estimates')->where('id', $new->id)->update(['replaces_estimate_id' => $other->id]),
        ];

        if (! $this->onMysqlFamily()) {
            // What the database's own keys stop: SQLite can set them aside until the transaction ends.
            $faults['replaced_twice'] = static function () use ($old, $new): void {
                DB::statement('drop index estimates_replaces_estimate_id_unique');
                DB::table('estimates')->insert(['id' => 99, 'number' => 'EST-0004', 'replaces_estimate_id' => $old->id] + (array) DB::table('estimates')->find($new->id));
            };
            $faults['answer_without_estimate'] = static function () use ($answer): void {
                DB::statement('pragma defer_foreign_keys = on');
                DB::table('estimate_answers')->where('id', $answer->id)->update(['estimate_id' => 99]);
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
