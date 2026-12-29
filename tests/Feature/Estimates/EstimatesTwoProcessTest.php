<?php

namespace Tests\Feature\Estimates;

use App\Estimates\EstimateAnswers;
use App\Estimates\EstimateDrafts;
use App\Estimates\Estimates;
use App\Invoicing\InvoiceDrafts;
use App\Invoicing\Invoices;
use App\Ledger\Reasons;
use App\Models\Estimate;
use App\Models\EstimateAnswer;
use App\Models\EstimateDraft;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\SetsUpLarkspurInvoicing;
use Tests\Support\StartsASecondWriter;
use Tests\TestCase;

/**
 * Estimates with two writers that are two processes (Tests\Support\StartsASecondWriter),
 * on MySQL and MariaDB: the second, a PHP process of its own, waits for the
 * first's open transaction and goes on when it commits.
 *
 * Covered: the same draft issued by both (one estimate); two drafts issued at
 * once (two numbers); a draft changed while it is issued, and issued while it
 * is changed (the second is refused by name); an estimate issued while an
 * invoice to another customer holds the ledger, which it does not wait for; one
 * answer's form sent by both (one answer); two drafts that replace one estimate
 * (the second is refused by name and no number is lost); and an answer beside a
 * replacement, whichever is first.
 */
class EstimatesTwoProcessTest extends TestCase
{
    use RunsOnEngines;
    use SetsUpLarkspurInvoicing;
    use StartsASecondWriter;

    protected function tearDown(): void
    {
        while (DB::transactionLevel() > 0) {
            DB::rollBack();
        }

        parent::tearDown();
    }

    private function books(): void
    {
        $this->requireMysqlFamily();
        $this->setUpLarkspurInvoicing(withCarriedIn: true);
        $this->travelTo('2027-02-12 12:00:00');
    }

    private function draft(string $customer): EstimateDraft
    {
        return app(EstimateDrafts::class)->create(['contact_id' => $this->customerIds[$customer], 'lines' => [['item_id' => $this->itemIds['tuning'], 'quantity' => '2']]]);
    }

    public function test_the_same_draft_issued_by_two_processes_gives_one_estimate(): void
    {
        $this->books();
        $draft = $this->draft('westbrook');

        DB::beginTransaction();
        $first = app(Estimates::class)->issue($draft->id, 1);
        $answer = $this->answerAfterCommitting(['do' => 'issue_estimate', 'draft' => $draft->id, 'version' => 1]);

        $again = $this->assertTheSecondWriterWentThrough($answer, 'the same draft');
        $this->assertSame([$first->id, 'EST-0001', false], [$again['id'], $again['number'], $again['created']]);
        $this->assertSame([1, 2], [Estimate::query()->count(), (int) DB::table('sequences')->where('key', 'estimate')->value('next_number')]);
    }

    public function test_two_drafts_issued_by_two_processes_take_two_numbers(): void
    {
        $this->books();
        [$one, $two] = [$this->draft('westbrook'), $this->draft('okafor')];

        DB::beginTransaction();
        $this->assertSame('EST-0001', app(Estimates::class)->issue($one->id)->number);
        $answer = $this->answerAfterCommitting(['do' => 'issue_estimate', 'draft' => $two->id]);

        $this->assertSame('EST-0002', $this->assertTheSecondWriterWentThrough($answer, 'two drafts')['number']);
        $this->assertSame(['EST-0001', 'EST-0002'], Estimate::query()->orderBy('id')->pluck('number')->all());
    }

    public function test_a_draft_changed_and_issued_at_once_is_one_or_the_other(): void
    {
        $this->books();
        [$issued, $changed] = [$this->draft('westbrook'), $this->draft('okafor')];
        $fields = ['contact_id' => $this->customerIds['okafor'], 'estimate_date' => '2027-02-12', 'lines' => []];

        DB::beginTransaction();
        app(Estimates::class)->issue($issued->id, 1);
        $answer = $this->answerAfterCommitting(['do' => 'change_estimate_draft', 'draft' => $issued->id, 'version' => 1, 'fields' => $fields]);
        $this->assertTheSecondWriterWasRefused([Reasons::DRAFT_ISSUED], $answer, 'a draft changed while it is issued');

        DB::beginTransaction();
        app(EstimateDrafts::class)->update($changed->id, 1, $fields);
        $answer = $this->answerAfterCommitting(['do' => 'issue_estimate', 'draft' => $changed->id, 'version' => 1]);
        $this->assertTheSecondWriterWasRefused([Reasons::DRAFT_CHANGED_ELSEWHERE], $answer, 'a draft issued while it is changed');
        $this->assertSame(1, Estimate::query()->count());
    }

    public function test_an_estimate_does_not_wait_for_the_ledger(): void
    {
        $this->books();
        $estimate = $this->draft('okafor');
        $invoice = app(InvoiceDrafts::class)->create(['contact_id' => $this->customerIds['westbrook'], 'lines' => [['item_id' => $this->itemIds['tuning'], 'quantity' => '1']]]);

        // The first holds the ledger until it commits; the second has answered before then.
        DB::beginTransaction();
        app(Invoices::class)->issue($invoice->id);
        $answer = $this->theSecondWritersAnswer($this->startTheSecondWriter(['do' => 'issue_estimate', 'draft' => $estimate->id]));
        $this->assertSame([true, 'EST-0001'], [$answer['ok'], $answer['result']['number'] ?? null], (string) json_encode($answer));
        DB::commit();
    }

    public function test_one_answers_form_sent_by_two_processes_gives_one_answer(): void
    {
        $this->books();
        $estimate = app(Estimates::class)->issue($this->draft('westbrook'));
        $fields = ['answer' => 'accepted', 'date' => '2027-02-12', 'note' => 'By phone'];

        DB::beginTransaction();
        $first = app(EstimateAnswers::class)->record($estimate, $fields, md5('one form'));
        $answer = $this->answerAfterCommitting(['do' => 'answer_estimate', 'estimate' => $estimate->id, 'fields' => $fields, 'key' => md5('one form')]);

        $again = $this->assertTheSecondWriterWentThrough($answer, 'the same answer');
        $this->assertSame([$first->id, false, 1], [$again['id'], $again['created'], EstimateAnswer::query()->count()]);
    }

    public function test_two_drafts_that_replace_one_estimate_in_two_processes_replace_it_once(): void
    {
        $this->books();
        $old = app(Estimates::class)->issue($this->draft('westbrook'));
        [$one, $two] = [app(EstimateDrafts::class)->replacing($old), app(EstimateDrafts::class)->replacing($old)];

        DB::beginTransaction();
        $this->assertSame('EST-0002', app(Estimates::class)->issue($one->id)->number);
        $answer = $this->answerAfterCommitting(['do' => 'issue_estimate', 'draft' => $two->id]);

        $this->assertTheSecondWriterWasRefused([Reasons::ESTIMATE_REPLACED], $answer, 'a second replacement');
        $this->assertSame(3, (int) DB::table('sequences')->where('key', 'estimate')->value('next_number'), 'the refusal used no number');
        $this->assertSame('EST-0003', app(Estimates::class)->issue($this->draft('okafor'))->number);
    }

    public function test_an_answer_beside_a_replacement_is_recorded_before_it_or_refused_after_it(): void
    {
        $this->books();
        $old = app(Estimates::class)->issue($this->draft('westbrook'));
        $draft = app(EstimateDrafts::class)->replacing($old);
        $fields = ['answer' => 'accepted', 'date' => '2027-02-12'];

        DB::beginTransaction();
        $new = app(Estimates::class)->issue($draft->id);
        $answer = $this->answerAfterCommitting(['do' => 'answer_estimate', 'estimate' => $old->id, 'fields' => $fields, 'key' => md5('one form')]);
        $this->assertTheSecondWriterWasRefused([Reasons::ESTIMATE_REPLACED], $answer, 'an answer after the replacement');
        $this->assertSame(0, EstimateAnswer::query()->count());

        $draft = app(EstimateDrafts::class)->replacing($new);
        DB::beginTransaction();
        app(EstimateAnswers::class)->record($new, $fields, md5('another form'));
        $answer = $this->answerAfterCommitting(['do' => 'issue_estimate', 'draft' => $draft->id]);
        $this->assertSame('EST-0003', $this->assertTheSecondWriterWentThrough($answer, 'a replacement after the answer')['number']);
        $this->assertSame([1, $new->id], [EstimateAnswer::query()->count(), Estimate::query()->where('number', 'EST-0003')->value('replaces_estimate_id')]);
    }
}
