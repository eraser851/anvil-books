<?php

namespace Tests\Support;

use App\Contacts\Contacts;
use App\Estimates\EstimateAnswers;
use App\Estimates\EstimateDrafts;
use App\Estimates\Estimates;
use App\Invoicing\InvoiceDrafts;
use App\Invoicing\Invoices;
use App\Invoicing\RequestKeys;
use App\Journal\JournalDrafts;
use App\Ledger\Dates;
use App\Ledger\Lock;
use App\Models\Contact;
use App\Models\Estimate;
use App\Models\EstimateAnswer;
use App\Models\EstimateDraft;
use App\Models\InvoiceDraft;
use Closure;

/**
 * The estimates fixture (tests/Support/LarkspurEstimates) played through the
 * services on top of every earlier one, in its order and on its days, with the
 * close of February: the two contacts of neither kind, the estimates written,
 * changed, issued, replaced and answered, and everything else of the two months.
 *
 * What has no service yet is in WAITING, by event type, and is not played as
 * the fixture tells it: a copy to an invoice is an invoice draft typed with the
 * estimate's lines, whose new customer is marked one by hand before the first
 * invoice. What is invoiced of the estimates and what is left are therefore not
 * here to be read; what each reads is.
 */
trait ReplaysLarkspurEstimates
{
    use ReplaysLarkspurRecurring;

    /** Event types of the fixture that the services cannot do yet => the plan's order step that builds them. */
    protected const WAITING = [
        'copy_to_invoice' => 'step 5: an invoice draft typed with the same lines',
    ];

    /** @var array<string, int> estimate_draft event key => its id */
    protected array $replayedEstimateDrafts = [];

    /** @var array<string, int> issue_estimate event key => the estimate's id */
    protected array $replayedEstimates = [];

    /** @var array<string, int> answer event key => the answer's id */
    protected array $replayedEstimateAnswers = [];

    /** @var array<string, int> the event that made an invoice or journal draft => its id */
    protected array $replayedDrafts = [];

    /** @return array<string, mixed> estimates.json, or expected.json */
    protected static function estimatesFixture(string $file = 'estimates'): array
    {
        return json_decode((string) file_get_contents(base_path("tests/Support/LarkspurEstimates/{$file}.json")), true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * @param  (Closure(array<string, mixed>): void)|null  $before  called with each event, on its day, before it
     * @param  (Closure(array<string, mixed>): void)|null  $after  called with each event after it
     */
    protected function replayLarkspurEstimates(?Closure $before = null, ?Closure $after = null): void
    {
        $this->replayLarkspurRecurring();
        $fixture = self::estimatesFixture();
        $this->travelTo("{$fixture['setup']['date']} 12:00:00");

        foreach ($fixture['setup']['new_contacts'] as $contact) {
            $this->customerIds[$contact['key']] = app(Contacts::class)->create(array_diff_key($contact, ['key' => 0]))->id;
        }

        foreach ($fixture['events'] as $event) {
            $this->travelTo("{$event['done_on']} 12:00:00");
            $before === null ? null : $before($event);
            $this->replayOfTheEstimates($event);
            $after === null ? null : $after($event);

            foreach ($fixture['lock_changes'] as $change) {
                if ($change['after_event'] === $event['key']) {
                    $this->travelTo("{$change['changed_on']} 12:00:00");
                    app(Lock::class)->close($change['closed_through']);
                }
            }
        }
    }

    /** An estimate draft's form, as the fixture gives it. @param array<string, mixed> $of @return array<string, mixed> */
    protected function estimateFields(array $of): array
    {
        return [
            'contact_id' => $this->customerIds[$of['contact']], 'estimate_date' => $of['date'], 'good_until' => $of['good_until'],
            'introduction' => $of['introduction'], 'notes' => $of['notes'], 'terms' => $of['terms'],
            'replaces_estimate_id' => $of['replaces'] === null ? null : $this->replayedEstimates[$of['replaces']],
            'lines' => array_map($this->draftLine(...), $of['lines']),
        ];
    }

    /** The new estimate's form sent, or sent again. @param array<string, mixed> $event */
    protected function estimateDraftFromTheFixture(array $event): EstimateDraft
    {
        return app(EstimateDrafts::class)->create($this->estimateFields($event), RequestKeys::asFormKey(md5($event['key'])));
    }

    /** A draft's page saved: what the draft holds, with the changes typed over it. @param array<string, mixed> $change */
    protected function changeEstimateDraftFromTheFixture(array $change): EstimateDraft
    {
        $draft = EstimateDraft::query()->with('lines')->findOrFail($this->replayedEstimateDrafts[$change['draft_of']]);
        $fields = [
            'contact_id' => $draft->contact_id, 'introduction' => $draft->introduction, 'notes' => $draft->notes, 'terms' => $draft->terms,
            'estimate_date' => Dates::plain((string) $draft->estimate_date), 'good_until' => Dates::plain((string) $draft->good_until),
            'lines' => $draft->lines->map->only(['item_id', 'description', 'quantity', 'unit_price_minor', 'account_id', 'taxable'])->all(),
        ];
        $changes = $change['changes'];

        if (isset($changes['lines'])) {
            $changes['lines'] = array_map($this->draftLine(...), $changes['lines']);
        }

        return app(EstimateDrafts::class)->update($draft, $change['from_version'], array_merge($fields, $changes));
    }

    protected function issueFromTheFixture(string $draftOf): Estimate
    {
        return app(Estimates::class)->issue($this->replayedEstimateDrafts[$draftOf]);
    }

    /** The answer's form sent, or sent again. @param array<string, mixed> $of */
    protected function answerFromTheFixture(array $of, string $key): EstimateAnswer
    {
        return app(EstimateAnswers::class)->record($this->replayedEstimates[$of['estimate']], ['answer' => $of['answer'], 'date' => $of['date'], 'note' => $of['note']], md5($key));
    }

    /** @param array<string, mixed> $event */
    private function replayOfTheEstimates(array $event): void
    {
        $key = $event['key'];
        $drafts = [];

        switch ($event['type']) {
            case 'estimate_draft':
                $this->replayedEstimateDrafts[$key] = $this->estimateDraftFromTheFixture($event)->id;

                return;
            case 'change_estimate_draft':
                $this->changeEstimateDraftFromTheFixture($event);

                return;
            case 'issue_estimate':
                $this->replayedEstimates[$key] = $this->issueFromTheFixture($event['draft_of'])->id;

                return;
            case 'answer':
                $this->replayedEstimateAnswers[$key] = $this->answerFromTheFixture($event, $key)->id;

                return;
            case 'copy_to_invoice':
                $estimate = Estimate::query()->with('lines')->findOrFail($this->replayedEstimates[$event['estimate']]);
                $this->replayedDrafts[$key] = app(InvoiceDrafts::class)->create([
                    'contact_id' => $estimate->contact_id, 'issue_date' => $event['done_on'],
                    'lines' => $estimate->lines->whereIn('line_no', $event['lines'])->map->only(['item_id', 'description', 'quantity', 'unit_price_minor', 'account_id', 'taxable'])->values()->all(),
                ])->id;

                return;
            case 'change_invoice_draft':
                $draft = InvoiceDraft::query()->findOrFail($this->replayedDrafts[$event['draft_of']]);
                app(InvoiceDrafts::class)->update($draft, $draft->version, ['contact_id' => $draft->contact_id, 'issue_date' => $event['done_on'], 'lines' => array_map($this->draftLine(...), $event['changes']['lines'])]);

                return;
            case 'discard_draft':
                app(InvoiceDrafts::class)->discard($this->replayedDrafts[$event['draft_of']]);

                return;
            case 'issue_invoice':
                $draft = InvoiceDraft::query()->findOrFail($this->replayedDrafts[$event['draft_of']]);
                // Order step 5 marks a new customer one in the step that issues the invoice; until then it is done by hand.
                app(Contacts::class)->change(Contact::query()->findOrFail($draft->contact_id), ['is_customer' => true]);
                $this->replayedInvoices[$key] = app(Invoices::class)->issue($draft)->id;

                return;
            case 'post_draft':
                app(JournalDrafts::class)->post($this->replayedDrafts[$event['draft_of']]);

                return;
            case 'make':
                $made = $this->makeFromTheFixture($event);
                isset($event['draft']) ? $this->replayedDrafts[$key] = $made->document->id : $this->replayedBills[$key] = $made->document->id;

                return;
            case 'bill_payment':
                $this->billPaymentFromTheFixture($event, $key);

                return;
            case 'transfer':
                $this->transferFromTheFixture($event, $key);

                return;
            default:
                $this->replayEvent($event, $drafts);
        }
    }
}
