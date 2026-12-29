<?php

namespace Tests\Feature\Estimates;

use App\Contacts\Contacts;
use App\Estimates\EstimateAnswers;
use App\Estimates\EstimateCopies;
use App\Estimates\EstimateDrafts;
use App\Estimates\Estimates;
use App\History\Action;
use App\Invoicing\InvoiceDrafts;
use App\Invoicing\Invoices;
use App\Ledger\Reasons;
use App\Models\Contact;
use App\Models\Estimate;
use App\Models\EstimateAnswer;
use App\Models\EstimateDraft;
use App\Models\EstimateInvoicing;
use App\Models\HistoryEntry;
use App\Models\Invoice;
use App\Models\InvoiceDraft;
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
 * (the second is refused by name and no number is lost); an answer beside a
 * replacement, whichever is first; one copy's form sent by both (one draft); one
 * line copied by both (one draft, the second refused by name); a copy beside a
 * replacement and beside a decline, whichever is first; two copies for two
 * contacts, which both go through; and the first invoice of a contact who is not
 * a customer, issued by both (one invoice, a customer once).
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

    /** @return array{Estimate, array<string, mixed>} an estimate issued for a contact, and what the second writer is told to copy of it */
    private function toCopy(string $customer = 'westbrook', string $form = 'the second form'): array
    {
        $estimate = app(Estimates::class)->issue($this->draft($customer));

        return [$estimate, ['do' => 'copy_estimate', 'estimate' => $estimate->id, 'lines' => [1], 'key' => md5($form)]];
    }

    public function test_one_copys_form_sent_by_two_processes_gives_one_draft(): void
    {
        $this->books();
        [$estimate, $order] = $this->toCopy(form: 'one form');

        DB::beginTransaction();
        $first = app(EstimateCopies::class)->toInvoiceDraft($estimate, [1], false, md5('one form'));
        $again = $this->assertTheSecondWriterWentThrough($this->answerAfterCommitting($order), 'the same copy');
        $this->assertSame([$first->id, false, 1, 1], [$again['id'], $again['created'], InvoiceDraft::query()->count(), EstimateInvoicing::query()->count()]);
    }

    public function test_one_line_copied_by_two_processes_goes_to_one_draft(): void
    {
        $this->books();
        [$estimate, $order] = $this->toCopy();

        DB::beginTransaction();
        app(EstimateCopies::class)->toInvoiceDraft($estimate, [1], false, md5('the first form'));
        $this->assertTheSecondWriterWasRefused([Reasons::LINE_TAKEN], $this->answerAfterCommitting($order), 'the same line');
        $this->assertSame([1, 1], [InvoiceDraft::query()->count(), EstimateInvoicing::query()->count()]);
    }

    public function test_two_copies_for_two_contacts_both_go_through(): void
    {
        $this->books();
        [$estimate] = $this->toCopy();
        [, $order] = $this->toCopy('okafor');

        DB::beginTransaction();
        app(EstimateCopies::class)->toInvoiceDraft($estimate, [1], false, md5('the first form'));
        $this->assertTrue($this->assertTheSecondWriterWentThrough($this->answerAfterCommitting($order), 'another contact\'s copy')['created']);
        $this->assertSame([2, 2], [InvoiceDraft::query()->count(), EstimateInvoicing::query()->count()]);
    }

    public function test_a_copy_beside_a_replacement_is_one_or_the_other(): void
    {
        $this->books();
        [$old, $order] = $this->toCopy();
        $draft = app(EstimateDrafts::class)->replacing($old);

        DB::beginTransaction();
        app(Estimates::class)->issue($draft->id);
        $this->assertTheSecondWriterWasRefused([Reasons::ESTIMATE_REPLACED], $this->answerAfterCommitting($order), 'a copy after the replacement');
        $this->assertSame([0, 0], [InvoiceDraft::query()->count(), EstimateInvoicing::query()->count()]);

        [$old] = $this->toCopy();
        $draft = app(EstimateDrafts::class)->replacing($old);
        DB::beginTransaction();
        app(EstimateCopies::class)->toInvoiceDraft($old, [1], false, md5('the first form'));
        $this->assertTheSecondWriterWasRefused([Reasons::ESTIMATE_HAS_INVOICED_LINES], $this->answerAfterCommitting(['do' => 'issue_estimate', 'draft' => $draft->id]), 'a replacement after the copy');
        $this->assertFalse($old->replacedBy()->exists());
    }

    public function test_a_copy_beside_a_decline_waits_for_it_and_is_refused_or_is_there_before_it(): void
    {
        $this->books();
        [$estimate, $order] = $this->toCopy();
        $fields = ['answer' => 'declined', 'date' => '2027-02-12'];

        DB::beginTransaction();
        app(EstimateAnswers::class)->record($estimate, $fields, md5('the answer'));
        $this->assertTheSecondWriterWasRefused([Reasons::ESTIMATE_DECLINED_OR_WITHDRAWN], $this->answerAfterCommitting($order), 'a copy after the decline');
        $this->assertSame(0, InvoiceDraft::query()->count());

        [$estimate] = $this->toCopy();
        DB::beginTransaction();
        app(EstimateCopies::class)->toInvoiceDraft($estimate, [1], false, md5('the first form'));
        $answer = $this->answerAfterCommitting(['do' => 'answer_estimate', 'estimate' => $estimate->id, 'fields' => $fields, 'key' => md5('another answer')]);
        $this->assertSame('declined', $this->assertTheSecondWriterWentThrough($answer, 'a decline after the copy')['answer']);
        $this->assertSame(1, InvoiceDraft::query()->count(), 'the draft stays');
    }

    public function test_a_new_contacts_first_invoice_issued_by_two_processes_makes_a_customer_once(): void
    {
        $this->books();
        $this->customerIds['fennimore'] = app(Contacts::class)->create(['name' => 'Fennimore Dance Studio', 'is_customer' => false, 'is_vendor' => false])->id;
        [$estimate] = $this->toCopy('fennimore');
        $draft = app(EstimateCopies::class)->toInvoiceDraft($estimate, [1], false, md5('the first form'));

        DB::beginTransaction();
        $first = app(Invoices::class)->issue($draft->id);
        $again = $this->assertTheSecondWriterWentThrough($this->answerAfterCommitting(['do' => 'issue_invoice', 'draft' => $draft->id]), 'the same draft');
        $this->assertSame([$first->id, false], [$again['id'], $again['created']]);
        $this->assertSame([true, 1], [Contact::query()->findOrFail($estimate->contact_id)->is_customer, HistoryEntry::query()->where('action', Action::CONTACT_BECAME_CUSTOMER)->count()]);

        $this->customerIds['hall'] = app(Contacts::class)->create(['name' => 'Oxbrindle Village Hall', 'is_customer' => false, 'is_vendor' => false])->id;
        [$hall] = $this->toCopy('hall');
        $draft = app(EstimateCopies::class)->toInvoiceDraft($hall, [1], false, md5('the hall\'s form'));
        // Beside a copy for another contact, which waits for the ledger and holds nothing this one asks for.
        [, $order] = $this->toCopy();
        [$invoice, $answer] = $this->answerAtTheLedger($order, fn (): Invoice => app(Invoices::class)->issue($draft->id), 'a first invoice beside another contact\'s copy');
        $this->assertTrue($this->assertTheSecondWriterWentThrough($answer, 'the copy')['created']);
        $this->assertSame($hall->contact_id, $invoice->contact_id);
    }
}
