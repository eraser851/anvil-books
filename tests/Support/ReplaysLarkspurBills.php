<?php

namespace Tests\Support;

use App\Banking\BankImports;
use App\Banking\BankRecordings;
use App\Banking\ImportTicks;
use App\Banking\RecordAs;
use App\Bills\BillPaymentRuns;
use App\Bills\BillPayments;
use App\Bills\Bills;
use App\Bills\BillVoids;
use App\Bills\CarriedIn;
use App\Bills\CreditUses;
use App\Bills\OpenBillNotices;
use App\Bills\OpenBills;
use App\Bills\PayablesSettings;
use App\Bills\RunPayment;
use App\Bills\VendorCreditRefunds;
use App\Bills\VendorCredits;
use App\Expenses\Expenses;
use App\Expenses\Vendors;
use App\Journal\JournalDrafts;
use App\Ledger\Lock;
use App\Models\BankLine;
use App\Models\BankMatch;
use App\Models\BillApplication;
use App\Models\BillPayment;
use App\Models\Contact;
use App\Models\DocumentVoid;
use App\Models\Expense;
use App\Models\LedgerEntry;
use App\Models\VendorBill;
use App\Models\VendorCredit;
use App\Models\VendorCreditRefund;
use Closure;
use PHPUnit\Framework\Assert;

/**
 * The bills fixture (tests/Support/LarkspurBills) replayed on the four earlier
 * ones, in its order, with its close.
 *
 * Every event goes through the services, as the fixture says it. The bank's own
 * line is typed through App\Banking\BankImports, and the payment recorded from
 * it through App\Banking\BankRecordings, which matches the two; before that the
 * line is asked about as an expense to no vendor, for the notice that the bank's
 * words name one with an open bill, as an expense's own form is for its vendor.
 *
 * The payment run is asked first, as its page asks: its bills are ticked in
 * the other order, and the check numbers it is recorded with are the ones its
 * question gave.
 */
trait ReplaysLarkspurBills
{
    use StagesLarkspurBank;

    /** @var array<string, int> bill event key => vendor_bills id */
    protected array $replayedBills = [];

    /** @var array<string, int> payment event key => bill_payments id */
    protected array $replayedBillPayments = [];

    /** @var array<string, int> credit event key => vendor_credits id */
    protected array $replayedVendorCredits = [];

    /** @var array<string, int> refund event key => vendor_credit_refunds id */
    protected array $replayedCreditRefunds = [];

    /** @var array<string, array<string, mixed>> run event key => the form its question page sent */
    protected array $replayedRuns = [];

    /** @var array<string, array<string, mixed>> run event key => what its question said (BillPaymentRuns::preview()) */
    protected array $askedOfRuns = [];

    /** @var array<string, string|null> payment event key => the check number its form proposed */
    protected array $suggestedChecks = [];

    /** @var array<string, int> typed lines' event key => bank_lines id */
    protected array $typedBillLines = [];

    /** @var array<string, int> payment event key => bank_matches id */
    protected array $replayedBillMatches = [];

    /** @var array<string, array{open: OpenBills|null, notices: list<string>}> event key => what was read of the vendor's open bills before it was recorded, and what the question said */
    protected array $openBillsSaid = [];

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
                $event['type'] === 'expense' => $this->replayedExpenses[$event['key']] = $this->expenseFromTheBillsFixture($event)->id,
                $event['type'] === 'void' => $this->replayedVoids[$event['key']] = $this->billVoidFromTheFixture($event, $event['key'])->id,
                $event['type'] === 'payment_run' => $this->runFromTheFixture($event),
                $event['type'] === 'bill_payment' => $this->replayedBillPayments[$event['key']] = $this->billPaymentFromTheFixture($event, $event['key'])->id,
                $event['type'] === 'vendor_credit' => $this->replayedVendorCredits[$event['key']] = $this->vendorCreditFromTheFixture($event, $event['key'])->id,
                $event['type'] === 'use_credit' => $this->useFromTheFixture($event, $event['key']),
                $event['type'] === 'vendor_credit_refund' => $this->replayedCreditRefunds[$event['key']] = $this->creditRefundFromTheFixture($event, $event['key'])->id,
                $event['type'] === 'typed_lines' => $this->typeTheBanksLine($event),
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
            Assert::assertSame($event['done_on'], $of['entered_on']);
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
     * The run as its page works: the bills ticked, the question asked, and what it showed sent back (see the trait).
     *
     * @param  array<string, mixed>  $run
     */
    private function runFromTheFixture(array $run): void
    {
        $runs = app(BillPaymentRuns::class);
        $ticked = array_reverse(array_merge(...array_column($run['payments'], 'applications')));
        $form = [
            'payment_date' => $run['date'],
            'account_id' => $this->accountId($run['account']),
            'method' => $run['method'],
            'memo' => null,
            'bills' => array_map(fn (array $of): array => ['vendor_bill_id' => $this->replayedBills[$of['bill']]], $ticked),
        ];
        $asked = $runs->preview($form);
        $form['bills'] = array_merge(...array_map(static fn (array $of): array => array_map(static fn (array $paid): array => ['vendor_bill_id' => $paid['bill']->id, 'owed_minor' => $paid['amount_minor']], $of['bills']), $asked['payments']));

        foreach ($asked['payments'] as $of) {
            $form['references'][$of['contact']->id] = $of['reference'];
        }

        $this->askedOfRuns[$run['key']] = $asked;
        $this->replayedRuns[$run['key']] = $form;
        $made = $this->runAgain($run['key']);

        foreach ($run['payments'] as $index => $payment) {
            Assert::assertSame($this->customerIds[$payment['vendor']], $made[$index]->contactId, 'the run pays in the fixture\'s order');
            $this->replayedBillPayments[$payment['key']] = (int) $made[$index]->payment?->id;
            $this->suggestedChecks[$payment['key']] = $asked['payments'][$index]['suggested_check'];
        }
    }

    /** Send a run's form, the first time or again. @return list<RunPayment> */
    protected function runAgain(string $key): array
    {
        return app(BillPaymentRuns::class)->record($this->replayedRuns[$key], md5($key));
    }

    /** @param array<string, mixed> $event of type typed_lines, with one line */
    private function typeTheBanksLine(array $event): void
    {
        $lines = array_map(static fn (array $line): array => ['amount_minor' => $line['amount']] + $line, $event['lines']);
        $import = app(BankImports::class)->type($this->accountId($event['account']), $lines, new ImportTicks, md5($event['key']))->import;
        $this->typedBillLines[$event['key']] = (int) $import?->lines()->sole()->id;
    }

    /** Record an expense, its question asked first. @param array<string, mixed> $event */
    private function expenseFromTheBillsFixture(array $event): Expense
    {
        $this->openBillsSaid[$event['key']] = [
            'open' => app(OpenBillNotices::class)->of(Contact::query()->findOrFail($this->customerIds[$event['vendor']]), $event['date']),
            'notices' => app(Expenses::class)->preview([
                'expense_date' => $event['date'], 'contact_id' => $this->customerIds[$event['vendor']], 'account_id' => $this->accountId($event['paid_from']), 'amount_minor' => $event['amount'], 'method' => $event['method'],
                'lines' => array_map(fn (array $line): array => ['account_id' => $this->accountId($line['account']), 'amount_minor' => $line['amount'], 'memo' => $line['memo']], $event['lines']),
            ])['notices'],
        ];

        return $this->recordFromTheFixture('expense', $event, $event['key']);
    }

    /** "Record as" a payment of bills on the bank's line, the first time or again. @param array<string, mixed> $payment */
    protected function billPaymentFromTheBank(array $payment): BankMatch
    {
        $line = BankLine::query()->findOrFail($this->typedBillLines[$payment['from_line']['import']]);
        $recordings = app(BankRecordings::class);
        $this->openBillsSaid[$payment['key']] ??= [
            'open' => app(OpenBillNotices::class)->inTheWords((string) $line->description, $payment['date']),
            'notices' => $recordings->preview($line, RecordAs::Expense, ['method' => 'other', 'lines' => [['account_id' => $this->accountId('5010'), 'amount_minor' => $payment['amount'], 'memo' => null]]], $payment['attempt'])['notices'] ?? [],
        ];
        $form = [
            'contact_id' => $this->customerIds[$payment['vendor']],
            'applications' => array_map(fn (array $of): array => ['vendor_bill_id' => $this->replayedBills[$of['bill']], 'amount_minor' => $of['amount']], $payment['applications']),
            'keep_credit' => $payment['keep_credit'],
        ] + $recordings->startingForm($line, RecordAs::BillPayment);
        $match = $recordings->record($line, RecordAs::BillPayment, $form, $payment['attempt']);
        $this->replayedBillMatches[$payment['key']] ??= $match->id;

        return $match;
    }

    /** Record a payment of bills as the fixture writes it, an event or an attempt. @param array<string, mixed> $payment */
    protected function billPaymentFromTheFixture(array $payment, string $key): BillPayment
    {
        if (isset($payment['from_line'])) {
            return BillPayment::query()->findOrFail($this->billPaymentFromTheBank($payment)->document_id);
        }

        $form = [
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
        ];
        // What the form proposes when it is first opened, before anything of it is recorded.
        $this->suggestedChecks[$key] ??= app(BillPayments::class)->preview($form)['suggested_check'];

        return app(BillPayments::class)->record($form, md5($key));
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
