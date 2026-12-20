<?php

namespace Tests\Support;

use App\Invoicing\CreditApplications;
use App\Invoicing\CreditNotes;
use App\Invoicing\CustomerPayments;
use App\Invoicing\CustomerRefunds;
use App\Invoicing\DocumentVoids;
use App\Invoicing\InvoiceDrafts;
use App\Invoicing\Invoices;
use App\Invoicing\SalesTaxRates;
use App\Invoicing\WriteOffs;
use App\Journal\JournalDrafts;
use App\Ledger\Lock;
use App\Models\InvoiceDraft;

/**
 * The invoicing fixture's events (tests/Support/LarkspurInvoicing), replayed
 * through the services in the fixture's order with its two closes, for a
 * test that reads the books afterwards. Only the events: the attempts write
 * nothing, so they are left out, and nothing is compared here
 * (InvoicingFixtureReplayTest compares every row the events write).
 * $afterEach, when given, is called after each event and each close with the
 * event's key and the day it was done on. $without names events left out
 * (for "the books without that document"); the closes still happen.
 */
trait ReplaysLarkspurInvoicing
{
    use SetsUpLarkspurInvoicing;

    /** @var array<string, int> invoice event key => invoice id */
    protected array $replayedInvoices = [];

    /** @var array<string, int> payment event key => customer_payments id */
    protected array $replayedPayments = [];

    /** @param list<string> $without event keys not replayed */
    protected function replayLarkspurInvoicing(?\Closure $afterEach = null, array $without = []): void
    {
        $this->setUpLarkspurInvoicing(withCarriedIn: true);
        $fixture = self::invoicingFixture();
        $drafts = [];

        foreach ($fixture['events'] as $event) {
            if (! in_array($event['key'], $without, true)) {
                $this->replayEvent($event, $drafts);
            }

            if ($afterEach !== null) {
                $afterEach($event['key'], $event['done_on']);
            }

            foreach ($fixture['lock_changes'] as $change) {
                if ($change['after_event'] === $event['key']) {
                    $this->travelTo("{$change['changed_on']} 12:00:00");
                    app(Lock::class)->close($change['closed_through']);
                }
            }
        }
    }

    /**
     * @param  array<string, mixed>  $event
     * @param  array<int, int>  $drafts  fixture draft number => draft id
     */
    private function replayEvent(array $event, array &$drafts): void
    {
        $this->travelTo(($event['drafted_on'] ?? $event['done_on']).' 12:00:00');
        $key = md5($event['key']);

        switch ($event['type']) {
            case 'invoice':
                $fields = ['contact_id' => $this->customerIds[$event['contact']], 'issue_date' => $event['date'], 'lines' => array_map($this->draftLine(...), $event['lines'])];

                if (isset($drafts[$event['draft']])) {
                    $draft = InvoiceDraft::query()->findOrFail($drafts[$event['draft']]);
                    $draft = app(InvoiceDrafts::class)->update($draft, $draft->version, $fields + ['copied_from_invoice_id' => $draft->copied_from_invoice_id]);
                } else {
                    $draft = app(InvoiceDrafts::class)->create($fields);
                    $drafts[$event['draft']] = $draft->id;
                }

                $this->travelTo("{$event['done_on']} 12:00:00");
                $this->replayedInvoices[$event['key']] = app(Invoices::class)->issue($draft, $draft->version)->id;

                return;

            case 'void':
                if (isset($this->replayedPayments[$event['document']])) {
                    app(DocumentVoids::class)->voidPayment($this->replayedPayments[$event['document']], $event['date'], $event['reason'], $key);
                } elseif (isset($event['copy_to_draft'])) {
                    $drafts[$event['copy_to_draft']] = app(DocumentVoids::class)->voidAndCopy($this->replayedInvoices[$event['document']], $event['date'], $event['reason'], $key)->draft->id;
                } else {
                    app(DocumentVoids::class)->voidInvoice($this->replayedInvoices[$event['document']], $event['date'], $event['reason'], $key);
                }

                return;

            case 'credit_note':
                app(CreditNotes::class)->issue($this->replayedInvoices[$event['invoice']], ['credit_date' => $event['date'], 'reason' => $event['reason'], 'lines' => array_map($this->draftLine(...), $event['lines'])], $key);

                return;

            case 'tax_rate':
                app(SalesTaxRates::class)->add(array_intersect_key($event['rate'], array_flip(['name', 'rate_millionths', 'starts_on'])));

                return;

            case 'journal':
                $journal = app(JournalDrafts::class);
                $journal->post($journal->create($event['date'], $event['memo'], array_map(fn (array $line): array => ['account_id' => $this->accountId($line['account']), 'amount_minor' => $line['amount']], $event['lines'])));

                return;

            case 'apply_credit':
                app(CreditApplications::class)->apply($this->customerIds[$event['contact']], ['applied_date' => $event['date'], 'applications' => $this->replayedApplications($event['applications'])], $key);

                return;

            case 'payment':
                $this->replayedPayments[$event['key']] = app(CustomerPayments::class)->record([
                    'contact_id' => $this->customerIds[$event['contact']], 'payment_date' => $event['date'], 'amount_minor' => $event['amount'],
                    'method' => $event['method'], 'reference' => $event['reference'], 'account_id' => $this->accountId($event['account']),
                    'applications' => $this->replayedApplications($event['applications']), 'keep_credit' => $event['keep_credit'],
                ], $key)->id;

                return;

            case 'refund':
                app(CustomerRefunds::class)->pay($this->customerIds[$event['contact']], [
                    'refund_date' => $event['date'], 'amount_minor' => $event['amount'], 'account_id' => $this->accountId($event['account']),
                    'method' => $event['method'], 'reference' => $event['reference'],
                ], $key);

                return;

            case 'write_off':
                app(WriteOffs::class)->record($this->replayedInvoices[$event['invoice']], ['write_off_date' => $event['date'], 'account_id' => $this->accountId($event['account']), 'reason' => $event['reason']], $key);

                return;

            default:
                throw new \LogicException("An event of type {$event['type']} is not replayed.");
        }
    }

    /**
     * @param  list<array{invoice: string, amount: int}>  $applications
     * @return list<array{invoice_id: int, amount_minor: int}>
     */
    private function replayedApplications(array $applications): array
    {
        return array_map(fn (array $row): array => ['invoice_id' => $this->replayedInvoices[$row['invoice']] ?? $this->carriedInIds[$row['invoice']], 'amount_minor' => $row['amount']], $applications);
    }
}
