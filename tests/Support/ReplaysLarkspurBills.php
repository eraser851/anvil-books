<?php

namespace Tests\Support;

use App\Bills\BillPayments;
use App\Bills\Bills;
use App\Bills\BillVoids;
use App\Bills\CarriedIn;
use App\Bills\CreditUses;
use App\Bills\PayablesSettings;
use App\Bills\VendorCreditRefunds;
use App\Bills\VendorCredits;
use App\Expenses\Vendors;
use App\Journal\JournalDrafts;
use App\Ledger\Lock;
use App\Models\BillApplication;
use App\Models\BillPayment;
use App\Models\DocumentVoid;
use App\Models\LedgerEntry;
use App\Models\VendorBill;
use App\Models\VendorCredit;
use App\Models\VendorCreditRefund;
use Closure;

/**
 * The bills fixture (tests/Support/LarkspurBills) replayed on the four earlier
 * ones, in its order, with its close.
 *
 * Every event goes through the services, two of them not as the fixture says:
 *  - run-oct, the payment run (the bills plan's order step 6), is recorded as
 *    the two payments it makes, each through BillPayments::record() with the
 *    key, the check number and the place the run gives it: Ashgrove's 1208,
 *    then Cedar Lane's 1209. That a run chooses those is not shown here;
 *  - pay-keyline-bank, "Record as" on the bank's line (step 7), is recorded
 *    through BillPayments::record() with the key the fixture gives it, and
 *    then matched to the line by WritesLaterBillEvents.
 */
trait ReplaysLarkspurBills
{
    use StagesLarkspurBank;
    use WritesLaterBillEvents;

    /** @var array<string, int> bill event key => vendor_bills id */
    protected array $replayedBills = [];

    /** @var array<string, int> payment event key => bill_payments id */
    protected array $replayedBillPayments = [];

    /** @var array<string, int> credit event key => vendor_credits id */
    protected array $replayedVendorCredits = [];

    /** @var array<string, int> refund event key => vendor_credit_refunds id */
    protected array $replayedCreditRefunds = [];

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
                $event['type'] === 'void' => $this->replayedVoids[$event['key']] = $this->billVoidFromTheFixture($event, $event['key'])->id,
                $event['type'] === 'payment_run' => $this->paymentsOfTheRun($event),
                $event['type'] === 'bill_payment' => $this->replayedBillPayments[$event['key']] = $this->billPaymentFromTheFixture($event, $event['key'])->id,
                $event['type'] === 'vendor_credit' => $this->replayedVendorCredits[$event['key']] = $this->vendorCreditFromTheFixture($event, $event['key'])->id,
                $event['type'] === 'use_credit' => $this->useFromTheFixture($event, $event['key']),
                $event['type'] === 'vendor_credit_refund' => $this->replayedCreditRefunds[$event['key']] = $this->creditRefundFromTheFixture($event, $event['key'])->id,
                $event['type'] === 'typed_lines' => $this->typeTheBanksLine($event),
            };

            if (isset($event['from_line'])) {
                $this->matchTheBanksLine(BillPayment::query()->findOrFail($this->replayedBillPayments[$event['key']]));
            }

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

    /** Void a bill or a payment of bills as the fixture writes it, an event or an attempt. @param array<string, mixed> $void */
    protected function billVoidFromTheFixture(array $void, string $key): DocumentVoid
    {
        $bill = $this->replayedBills[$void['document']] ?? null;

        return $bill === null
            ? app(BillVoids::class)->voidPayment($this->replayedBillPayments[$void['document']], $void['date'], $void['reason'], md5($key))
            : app(BillVoids::class)->voidBill($bill, $void['date'], $void['reason'], md5($key));
    }

    /**
     * The run's payments, one by one (see the trait).
     *
     * @param  array<string, mixed>  $run
     */
    private function paymentsOfTheRun(array $run): void
    {
        foreach ($run['payments'] as $payment) {
            $payment += ['date' => $run['date'], 'account' => $run['account'], 'method' => $run['method'], 'memo' => null, 'keep_credit' => false];
            $this->replayedBillPayments[$payment['key']] = $this->billPaymentFromTheFixture($payment, "{$run['key']}|{$payment['vendor']}")->id;
        }
    }

    /** Record a payment of bills as the fixture writes it, an event or an attempt. @param array<string, mixed> $payment */
    protected function billPaymentFromTheFixture(array $payment, string $key): BillPayment
    {
        // The form opened from a bank line has its key from the line and the attempt; expected.json gives it.
        $requestKey = isset($payment['from_line']) ? array_column(self::billsFixture('expected')['bill_payments'], 'request_key', 'key')[$payment['key']] : md5($key);

        return app(BillPayments::class)->record([
            'contact_id' => $this->customerIds[$payment['vendor']],
            'payment_date' => $payment['date'],
            'account_id' => $this->accountId($payment['account']),
            'amount_minor' => $payment['amount'],
            'method' => $payment['method'],
            'reference' => $payment['reference'],
            'memo' => $payment['memo'],
            'applications' => array_map(fn (array $of): array => ['vendor_bill_id' => $this->replayedBills[$of['bill']], 'amount_minor' => $of['amount']], $payment['applications']),
            'keep_credit' => $payment['keep_credit'],
            'copied_from_bill_payment_id' => isset($payment['copied_from']) ? $this->replayedBillPayments[$payment['copied_from']] : null,
        ], $requestKey);
    }

    /** Record a vendor's credit as the fixture writes it, an event or an attempt. @param array<string, mixed> $credit */
    protected function vendorCreditFromTheFixture(array $credit, string $key): VendorCredit
    {
        return app(VendorCredits::class)->record([
            'contact_id' => $this->customerIds[$credit['vendor']],
            'number' => $credit['number'],
            'credit_date' => $credit['date'],
            'vendor_bill_id' => $credit['bill'] === null ? null : $this->replayedBills[$credit['bill']],
            'total_minor' => $credit['amount'],
            'memo' => $credit['memo'],
            'lines' => array_map(fn (array $line): array => ['account_id' => $this->accountId($line['account']), 'amount_minor' => $line['amount'], 'memo' => $line['memo']], $credit['lines']),
        ], md5($key));
    }

    /**
     * Use what a vendor holds as the fixture writes it, an event or an attempt.
     *
     * @param  array<string, mixed>  $use
     * @return list<BillApplication>
     */
    protected function useFromTheFixture(array $use, string $key): array
    {
        return app(CreditUses::class)->record([
            'contact_id' => $this->customerIds[$use['vendor']],
            'applied_date' => $use['date'],
            'uses' => array_map(fn (array $of): array => $this->sourceFromTheFixture($of) + ['vendor_bill_id' => $this->replayedBills[$of['bill']]], $use['uses']),
        ], md5($key));
    }

    /** Record what a vendor paid back as the fixture writes it. @param array<string, mixed> $refund */
    protected function creditRefundFromTheFixture(array $refund, string $key): VendorCreditRefund
    {
        return app(VendorCreditRefunds::class)->record([
            'contact_id' => $this->customerIds[$refund['vendor']],
            'refund_date' => $refund['date'],
            'account_id' => $this->accountId($refund['account']),
            'amount_minor' => $refund['amount'],
            'method' => $refund['method'],
            'reference' => $refund['reference'],
            'memo' => $refund['memo'],
            'draws' => array_map($this->sourceFromTheFixture(...), $refund['draws']),
        ], md5($key));
    }

    /** @param array{from: string, document: string, amount: int} $of @return array{from_type: string, from_id: int, amount_minor: int} */
    private function sourceFromTheFixture(array $of): array
    {
        return ['from_type' => $of['from'], 'from_id' => $of['from'] === 'payment' ? $this->replayedBillPayments[$of['document']] : $this->replayedVendorCredits[$of['document']], 'amount_minor' => $of['amount']];
    }
}
