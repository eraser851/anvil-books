<?php

namespace Tests\Support;

use App\Contacts\Contacts;
use App\Estimates\EstimateAnswers;
use App\Estimates\EstimateCopies;
use App\Estimates\EstimateDrafts;
use App\Estimates\Estimates;
use App\Invoicing\InvoiceDrafts;
use App\Invoicing\Invoices;
use App\Invoicing\RequestKeys;
use App\Journal\JournalDrafts;
use App\Ledger\Dates;
use App\Ledger\Lock;
use App\Models\Estimate;
use App\Models\EstimateAnswer;
use App\Models\EstimateDraft;
use App\Models\InvoiceDraft;
use Closure;

/**
 * The estimates fixture (tests/Support/LarkspurEstimates) played through the
 * services on top of every earlier one, in its order and on its days, with the
 * close of February: the two contacts of neither kind, the estimates written,
 * changed, issued, replaced, answered and copied to invoices, and everything
 * else of the two months. Nobody marks a contact a customer by hand: the dance
 * studio becomes one when its invoice is issued.
 */
trait ReplaysLarkspurEstimates
{
    use ReplaysLarkspurRecurring;

    /** Event types of the fixture that the services cannot do yet => the plan's order step that builds them. None since order step 5. */
    protected const WAITING = [];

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
            $this->customerIds[$contact['key']] = $this->newContactFromTheFixture(array_diff_key($contact, ['key' => 0]));
        }

        foreach ($fixture['events'] as $event) {
            $this->travelTo("{$event['done_on']} 12:00:00");
            $before === null ? null : $before($event);
            $this->replayOfTheEstimates($event);
            $after === null ? null : $after($event);

            foreach ($fixture['lock_changes'] as $change) {
                if ($change['after_event'] === $event['key']) {
                    $this->travelTo("{$change['changed_on']} 12:00:00");
                    $this->closeTheMonthFromTheFixture($change);
                }
            }
        }
    }

    /** @param array<string, mixed> $contact */
    protected function newContactFromTheFixture(array $contact): int
    {
        return app(Contacts::class)->create($contact)->id;
    }

    /** @param array<string, mixed> $change */
    protected function closeTheMonthFromTheFixture(array $change): void
    {
        app(Lock::class)->close($change['closed_through']);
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

    /** The copy's form sent, or sent again. @param array<string, mixed> $of */
    protected function copyFromTheFixture(array $of, string $key): InvoiceDraft
    {
        return app(EstimateCopies::class)->toInvoiceDraft($this->replayedEstimates[$of['estimate']], $of['lines'], $of['ticked'], md5($key));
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
                $this->replayedDrafts[$key] = $this->copyFromTheFixture($event, $key)->id;

                return;
            case 'change_invoice_draft':
                $draft = InvoiceDraft::query()->findOrFail($this->replayedDrafts[$event['draft_of']]);
                // As its page saves it: what the draft holds, its note too, with the lines typed over.
                app(InvoiceDrafts::class)->update($draft, $draft->version, ['contact_id' => $draft->contact_id, 'issue_date' => $event['done_on'], 'note' => $draft->note, 'memo' => $draft->memo, 'lines' => array_map($this->draftLine(...), $event['changes']['lines'])]);

                return;
            case 'discard_draft':
                app(InvoiceDrafts::class)->discard($this->replayedDrafts[$event['draft_of']]);

                return;
            case 'issue_invoice':
                $this->replayedInvoices[$key] = app(Invoices::class)->issue($this->replayedDrafts[$event['draft_of']])->id;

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
