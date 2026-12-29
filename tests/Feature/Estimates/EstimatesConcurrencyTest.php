<?php

namespace Tests\Feature\Estimates;

use App\Estimates\EstimateAnswers;
use App\Estimates\EstimateDrafts;
use App\Estimates\Estimates;
use App\Ledger\Reasons;
use App\Ledger\Refused;
use App\Models\Estimate;
use App\Models\EstimateAnswer;
use App\Models\EstimateDraft;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\SetsUpLarkspurInvoicing;
use Tests\TestCase;

/**
 * Two writers of estimates at once, by two connections, in the style of
 * InvoiceConcurrencyTest (which says how; SQLite lets one writer in at a time,
 * so every test here is skipped on it): the same draft issued twice gives one
 * estimate and one number, and two drafts take two numbers with no gap and no
 * repeat, whether the first commits or rolls back. One answer's form sent twice
 * gives one answer; of two drafts that replace one estimate the second is
 * refused by name; and an answer waits for a replacement, and is refused.
 */
class EstimatesConcurrencyTest extends TestCase
{
    use RunsOnEngines;
    use SetsUpLarkspurInvoicing;

    private const SECOND = 'second_writer';

    private function books(): void
    {
        $this->requireMysqlFamily();
        $this->setUpLarkspurInvoicing(withCarriedIn: true);
        $this->travelTo('2027-02-03 12:00:00');
        config(['database.connections.'.self::SECOND => config('database.connections.'.DB::getDefaultConnection())]);
        DB::purge(self::SECOND);
        DB::connection(self::SECOND)->statement('SET SESSION innodb_lock_wait_timeout = 1');
    }

    protected function tearDown(): void
    {
        while (DB::transactionLevel() > 0) {
            DB::rollBack();
        }

        DB::purge(self::SECOND);
        parent::tearDown();
    }

    private function asTheSecondWriter(Closure $do): mixed
    {
        $default = DB::getDefaultConnection();
        DB::setDefaultConnection(self::SECOND);

        try {
            return $do();
        } finally {
            DB::setDefaultConnection($default);
        }
    }

    private function assertTheSecondWriterWaits(Closure $do, string $what): void
    {
        try {
            $this->asTheSecondWriter($do);
            $this->fail("{$what}: the second writer must wait for the first.");
        } catch (QueryException $waited) {
            $this->assertStringContainsStringIgnoringCase('lock wait timeout', $waited->getMessage(), $what);
        }

        $this->assertSame(0, DB::connection(self::SECOND)->transactionLevel(), "{$what}: the second writer's transaction was rolled back");
    }

    private function draft(string $customer): EstimateDraft
    {
        return app(EstimateDrafts::class)->create(['contact_id' => $this->customerIds[$customer], 'lines' => [['item_id' => $this->itemIds['tuning'], 'quantity' => '2']]]);
    }

    public function test_the_same_draft_issued_twice_at_once_gives_one_estimate(): void
    {
        $this->books();
        $draft = $this->draft('westbrook');

        DB::beginTransaction();
        $first = app(Estimates::class)->issue($draft->id, 1);
        $this->assertTheSecondWriterWaits(fn () => app(Estimates::class)->issue($draft->id, 1), 'the same draft');
        DB::commit();

        $again = $this->asTheSecondWriter(fn () => app(Estimates::class)->issue($draft->id, 1));
        $this->assertSame([$first->id, 'EST-0001', false], [$again->id, $again->number, $again->wasRecentlyCreated]);
        $this->assertSame([1, 2], [Estimate::query()->count(), (int) DB::table('sequences')->where('key', 'estimate')->value('next_number')]);
    }

    public function test_two_drafts_issued_at_once_take_two_numbers_with_no_gap(): void
    {
        $this->books();
        [$one, $two, $three] = [$this->draft('westbrook'), $this->draft('okafor'), $this->draft('okafor')];

        // Two contacts, so the sequence alone is what the second waits for. The first rolls back: its number is not lost.
        DB::beginTransaction();
        $this->assertSame('EST-0001', app(Estimates::class)->issue($one->id)->number);
        $this->assertTheSecondWriterWaits(fn () => app(Estimates::class)->issue($two->id), 'a second draft while the first holds the number');
        DB::rollBack();
        $this->assertSame('EST-0001', $this->asTheSecondWriter(fn () => app(Estimates::class)->issue($two->id))->number);

        DB::beginTransaction();
        $this->assertSame('EST-0002', app(Estimates::class)->issue($one->id)->number);
        $this->assertTheSecondWriterWaits(fn () => app(Estimates::class)->issue($three->id), 'a third draft while the first holds the number');
        DB::commit();
        $this->assertSame('EST-0003', $this->asTheSecondWriter(fn () => app(Estimates::class)->issue($three->id))->number);
        $this->assertSame(['EST-0001', 'EST-0002', 'EST-0003'], Estimate::query()->orderBy('id')->pluck('number')->all());
    }

    /** @param Closure(): mixed $do */
    private function assertTheSecondWriterIsRefused(string $reason, Closure $do): void
    {
        try {
            $this->asTheSecondWriter($do);
            $this->fail("{$reason}: it was not refused.");
        } catch (Refused $refused) {
            $this->assertSame([$reason], $refused->reasons());
        }
    }

    public function test_one_answers_form_sent_twice_at_once_gives_one_answer(): void
    {
        $this->books();
        $estimate = app(Estimates::class)->issue($this->draft('westbrook'));
        $send = static fn (): EstimateAnswer => app(EstimateAnswers::class)->record($estimate->id, ['answer' => 'accepted', 'date' => '2027-02-03'], md5('one form'));

        DB::beginTransaction();
        $first = $send();
        $this->assertTheSecondWriterWaits($send, 'the same answer');
        DB::commit();

        $again = $this->asTheSecondWriter($send);
        $this->assertSame([$first->id, false, 1], [$again->id, $again->wasRecentlyCreated, EstimateAnswer::query()->count()]);
    }

    public function test_two_drafts_that_replace_one_estimate_at_once_replace_it_once(): void
    {
        $this->books();
        $old = app(Estimates::class)->issue($this->draft('westbrook'));
        [$one, $two] = [app(EstimateDrafts::class)->replacing($old), app(EstimateDrafts::class)->replacing($old)];

        DB::beginTransaction();
        $this->assertSame('EST-0002', app(Estimates::class)->issue($one->id)->number);
        $this->assertTheSecondWriterWaits(fn () => app(Estimates::class)->issue($two->id), 'a second replacement');
        DB::commit();

        $this->assertTheSecondWriterIsRefused(Reasons::ESTIMATE_REPLACED, fn () => app(Estimates::class)->issue($two->id));
        $this->assertSame('EST-0003', app(Estimates::class)->issue($this->draft('westbrook'))->number, 'no number is lost');
    }

    public function test_an_answer_waits_for_the_replacement_and_is_refused(): void
    {
        $this->books();
        $old = app(Estimates::class)->issue($this->draft('westbrook'));
        $draft = app(EstimateDrafts::class)->replacing($old);
        $send = static fn (): EstimateAnswer => app(EstimateAnswers::class)->record($old->id, ['answer' => 'accepted', 'date' => '2027-02-03'], md5('one form'));

        DB::beginTransaction();
        app(Estimates::class)->issue($draft->id);
        $this->assertTheSecondWriterWaits($send, 'an answer');
        DB::commit();
        $this->assertTheSecondWriterIsRefused(Reasons::ESTIMATE_REPLACED, $send);

        // The other way about: the answer is first, and the estimate is replaced after it.
        $second = Estimate::query()->where('number', 'EST-0002')->sole();
        $draft = app(EstimateDrafts::class)->replacing($second);
        DB::beginTransaction();
        app(EstimateAnswers::class)->record($second->id, ['answer' => 'declined', 'date' => '2027-02-03'], md5('another form'));
        $this->assertTheSecondWriterWaits(fn () => app(Estimates::class)->issue($draft->id), 'a replacement');
        DB::commit();
        $this->assertSame([$second->id, 'EST-0003'], [($third = $this->asTheSecondWriter(fn () => app(Estimates::class)->issue($draft->id)))->replaces_estimate_id, $third->number]);
    }
}
