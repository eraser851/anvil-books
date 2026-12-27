<?php

namespace Tests\Support;

use App\Bills\Bills;
use App\Bills\BillVoids;
use App\Bills\CarriedIn;
use App\Bills\PayablesSettings;
use App\Expenses\Vendors;
use App\Journal\JournalDrafts;
use App\Ledger\Lock;
use App\Models\DocumentVoid;
use App\Models\LedgerEntry;
use App\Models\VendorBill;
use Closure;

/**
 * The bills fixture (tests/Support/LarkspurBills) replayed on the four earlier
 * ones, in its order, with its close.
 *
 * Through the services: the journal entry of October 1, the payables start
 * date and the three vendors' terms, the carried-in bill, Bills 2 to 9, the
 * customer's payment, the expense, and the void of Bill 6.
 *
 * NOT through the services, because there are none yet: the payment run, the
 * bill payments, the vendor credits, the use of a credit, the refund of one,
 * the void of a payment, and the bank's line with the payment recorded from
 * it. What those leave behind is written by WritesLaterBillEvents, so that the
 * bills are recorded among the ids, numbers and applications they have in the
 * fixture. The bank's typed line, and its match, are left out altogether.
 */
trait ReplaysLarkspurBills
{
    use StagesLarkspurBank;
    use WritesLaterBillEvents;

    /** @var array<string, int> bill event key => vendor_bills id */
    protected array $replayedBills = [];

    /** @return array<string, mixed> bills.json, or expected.json */
    protected static function billsFixture(string $file = 'bills'): array
    {
        return json_decode((string) file_get_contents(base_path("tests/Support/LarkspurBills/{$file}.json")), true, 512, JSON_THROW_ON_ERROR);
    }

    /** @param (Closure(string): void)|null $after called with each event's key, and then with the close's */
    protected function replayLarkspurBills(?Closure $after = null): void
    {
        $this->readTheBankFixture();
        $this->replayLarkspurExpenses();
        $this->replayTheBank(null, end($this->bank['events'])['key']);

        $fixture = self::billsFixture();
        $expected = self::billsFixture('expected');
        $drafts = [];

        foreach ($fixture['events'] as $event) {
            $this->travelTo("{$event['done_on']} 12:00:00");

            match (true) {
                $event['type'] === 'journal' => $this->journalFromTheBillsFixture($event),
                $event['type'] === 'payables_start' => $this->startPayablesFromTheFixture($event, $fixture['setup']['vendor_terms']),
                $event['type'] === 'carried_in_bill' => $this->replayedBills[$event['key']] = app(CarriedIn::class)->bill($this->billFields($event), md5($event['key']))->id,
                $event['type'] === 'bill' => $this->replayedBills[$event['key']] = $this->billFromTheFixture($event, $event['key'])->id,
                $event['type'] === 'payment' => $this->replayEvent($event, $drafts),
                $event['type'] === 'expense' => $this->replayedExpenses[$event['key']] = $this->recordFromTheFixture('expense', $event, $event['key'])->id,
                $event['type'] === 'void' && isset($this->replayedBills[$event['document']]) => $this->replayedVoids[$event['key']] = $this->billVoidFromTheFixture($event, $event['key'])->id,
                default => $this->writeALaterBillEvent($event, $expected),
            };

            if ($after !== null) {
                $after($event['key']);
            }

            foreach ($fixture['lock_changes'] as $change) {
                if ($change['after_event'] === $event['key']) {
                    $this->travelTo("{$change['changed_on']} 12:00:00");
                    app(Lock::class)->close($change['closed_through']);

                    if ($after !== null) {
                        $after($change['key']);
                    }
                }
            }
        }
    }

    /** @param array<string, mixed> $journal an event's or an attempt's */
    protected function journalFromTheBillsFixture(array $journal): LedgerEntry
    {
        return app(JournalDrafts::class)->post(app(JournalDrafts::class)->create($journal['date'], $journal['memo'], array_map(fn (array $line): array => [
            'account_id' => $this->accountId($line['account']), 'amount_minor' => $line['amount'], 'contact_id' => $this->customerIds[$line['contact']], 'memo' => $line['memo'],
        ], $journal['lines'])));
    }

    /**
     * @param  array<string, mixed>  $event
     * @param  list<array{vendor: string, days: int, entered_on: string}>  $terms  entered the same day
     */
    private function startPayablesFromTheFixture(array $event, array $terms): void
    {
        app(PayablesSettings::class)->setStartDate($event['start_date']);

        foreach ($terms as $of) {
            $this->assertSame($event['done_on'], $of['entered_on']);
            app(Vendors::class)->setTerms($this->customerIds[$of['vendor']], $of['days']);
        }
    }

    /** Record a bill as the fixture writes it, an event or an attempt. @param array<string, mixed> $bill */
    protected function billFromTheFixture(array $bill, string $key): VendorBill
    {
        return app(Bills::class)->record($this->billFields($bill), md5($key));
    }

    /**
     * The form: a due date only when the fixture says it was typed, so the terms give the others.
     *
     * @param  array<string, mixed>  $bill
     * @return array<string, mixed>
     */
    protected function billFields(array $bill): array
    {
        return [
            'contact_id' => $this->customerIds[$bill['vendor']],
            'number' => $bill['number'],
            'another_bill' => $bill['another_bill'] ?? false,
            'bill_date' => $bill['date'],
            'due_date' => ($bill['due_typed'] ?? true) ? $bill['due_date'] : null,
            'total_minor' => $bill['amount'],
            'memo' => $bill['memo'],
            'lines' => array_map(fn (array $line): array => ['account_id' => $this->accountId($line['account']), 'amount_minor' => $line['amount'], 'memo' => $line['memo']], $bill['lines'] ?? []),
        ];
    }

    /** Void a bill as the fixture writes it, an event or an attempt. @param array<string, mixed> $void */
    protected function billVoidFromTheFixture(array $void, string $key): DocumentVoid
    {
        return app(BillVoids::class)->voidBill($this->replayedBills[$void['document']], $void['date'], $void['reason'], md5($key));
    }
}
