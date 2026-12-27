<?php

namespace Tests\Feature\Bills;

use App\Bills\BillPaymentRuns;
use App\Bills\RunPayment;
use App\Contacts\Contacts;
use App\Expenses\Vendors;
use App\Ledger\Balances;
use App\Ledger\Lock;
use App\Ledger\Refusal;
use App\Models\BillApplication;
use App\Models\BillPayment;
use App\Models\Contact;
use App\Models\LedgerAccount;
use App\Models\VendorBill;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\RecordsBills;
use Tests\Support\ShowsLocksInQueries;
use Tests\TestCase;

/**
 * The payment run (App\Bills\BillPaymentRuns, the bills plan's section H): its
 * order, its check numbers, a bill in full or not at all, one vendor refused
 * and the others recorded, a run cut short, and the same form sent twice.
 */
class BillPaymentRunsTest extends TestCase
{
    use RecordsBills;
    use RunsOnEngines;
    use ShowsLocksInQueries;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startBillBooks();
    }

    private function newVendor(string $name): Contact
    {
        $contact = app(Contacts::class)->create(['name' => $name, 'is_customer' => false, 'is_vendor' => true]);
        app(Vendors::class)->setTerms($contact, 30);

        return $contact;
    }

    private function billOf(Contact $vendor, int $total = 5000, string $date = '2027-05-10'): VendorBill
    {
        return $this->recordBill($this->billForm(['contact_id' => $vendor->id, 'total_minor' => $total, 'bill_date' => $date]), 'bill '.random_int(0, PHP_INT_MAX));
    }

    /**
     * The run's form as the question page sends it: from checking by check on May 10, each bill with what it is owed.
     *
     * @param  list<VendorBill>  $bills
     * @param  array<string, mixed>  $fields
     * @return array<string, mixed>
     */
    private function runForm(array $bills, array $fields = []): array
    {
        return $fields + [
            'payment_date' => '2027-05-10', 'account_id' => $this->accountId('1010'), 'method' => 'check', 'memo' => null,
            'bills' => array_map(fn (VendorBill $bill): array => ['vendor_bill_id' => $bill->id, 'owed_minor' => $this->owed($bill)], $bills), 'references' => [],
        ];
    }

    /** @param array<string, mixed> $form @return list<RunPayment> */
    private function payTheRun(array $form, string $key = 'run'): array
    {
        return app(BillPaymentRuns::class)->record($form, md5($key));
    }

    /** @param list<RunPayment> $done @return list<array{0: string, 1: int|list<string>}> */
    private static function outcome(array $done): array
    {
        return array_map(static fn (RunPayment $of): array => [$of->vendor, $of->payment === null ? (array) $of->refused?->reasons() : $of->payment->id], $done);
    }

    /** @param list<Refusal> $refusals @return list<array{0: string, 1: int|null}> */
    private static function said(array $refusals): array
    {
        return array_map(static fn (Refusal $of): array => [$of->reason, $of->line], $refusals);
    }

    public function test_one_payment_for_each_vendor_in_the_order_of_their_names(): void
    {
        $vendors = array_map($this->newVendor(...), ['zinnia Prints', 'Éclair Bakery', 'abbot Fuel', 'Zinc Works', 'Abbey Gas']);
        [$zinnia, $eclair, $abbot, $zinc, $abbey] = $vendors;
        $bills = [$this->billOf($zinnia, 100), $this->billOf($eclair, 200), $this->billOf($abbot, 300), $this->billOf($zinc, 400), $this->billOf($abbey, 500), $this->billOf($abbot, 600)];
        $form = $this->runForm([$bills[5], $bills[0], $bills[1], $bills[2], $bills[3], $bills[4]], ['references' => [$abbey->id => ' 1300 ', $abbot->id => '1301', $zinc->id => '']]);

        $asked = app(BillPaymentRuns::class)->preview($form);
        $names = ['Abbey Gas', 'abbot Fuel', 'Zinc Works', 'zinnia Prints', 'Éclair Bakery'];
        $this->assertSame($names, array_map(static fn (array $of): string => $of['contact']->name, $asked['payments']), 'without case, character by character');
        $this->assertSame([[500], [600, 300], [400], [100], [200]], array_map(static fn (array $of): array => array_column($of['bills'], 'amount_minor'), $asked['payments']));

        $done = $this->payTheRun($form);
        $this->assertSame(array_map(static fn (string $name, int $id): array => [$name, $id], $names, [1, 2, 3, 4, 5]), self::outcome($done));
        $this->assertSame([[500, '1300'], [900, '1301'], [400, null], [100, null], [200, null]], BillPayment::query()->orderBy('id')->get()->map(static fn (BillPayment $of): array => [$of->amount_minor, $of->reference])->all(), 'the numbers as typed');
        $this->assertSame([5, 6, 3, 4, 1, 2], BillApplication::query()->orderBy('id')->pluck('vendor_bill_id')->all(), 'a vendor\'s bills in the form\'s order');
        $this->assertSame([0, 0, 0, 0, 0, 0], array_map(fn (VendorBill $bill): int => $this->owed($bill), $bills));

        foreach ($done as $of) {
            $this->assertSame([['1010', -$of->payment?->amount_minor, $of->contactId, null], ['2100', $of->payment?->amount_minor, $of->contactId, null]], $this->postedLines((int) $of->payment?->entry_id));
        }

        $this->assertTheBooksCheck();
    }

    public function test_two_vendors_of_one_name_go_in_the_order_they_were_made(): void
    {
        [$first, $second] = [$this->newVendor('Harbor Supply'), $this->newVendor('Harbor supply')];
        $asked = app(BillPaymentRuns::class)->preview($this->runForm([$this->billOf($second), $this->billOf($first)]));
        $this->assertSame([$first->id, $second->id], array_map(static fn (array $of): int => $of['contact']->id, $asked['payments']));
    }

    public function test_the_question_shows_numbers_in_a_row_the_total_and_the_balance(): void
    {
        [$ann, $bea, $cal] = array_map($this->newVendor(...), ['Ann', 'Bea', 'Cal']);
        [$one, $two, $three] = [$this->billOf($ann, 1000), $this->billOf($bea, 2000), $this->billOf($cal, 3000)];
        $service = app(BillPaymentRuns::class);
        $numbers = static fn (array $asked): array => array_map(static fn (array $of): array => [$of['suggested_check'], $of['reference']], $asked['payments']);
        $form = $this->runForm([$one, $two, $three]);

        $this->assertSame([[null, null], [null, null], [null, null]], $numbers($service->preview($form)), 'no check was written before');
        $this->recordExpense($this->expenseForm(['account_id' => $this->accountId('1010'), 'method' => 'check', 'reference' => '0998', 'expense_date' => '2027-05-08']), 'a check');

        $asked = $service->preview($form);
        $this->assertSame([['0999', '0999'], ['1000', '1000'], ['1001', '1001']], $numbers($asked));
        $before = app(Balances::class)->asOf('2027-05-10')[$this->accountId('1010')]->minor();
        $this->assertSame([[], 6000, $before, $before - 6000], [$asked['refusals'], $asked['total_minor'], $asked['balance_before_minor'], $asked['balance_after_minor']]);

        // Typed over: used as typed, and an empty one stays empty; the suggestions stay in their row.
        $typed = $service->preview(['references' => [$bea->id => '1001', $ann->id => '']] + $form);
        $this->assertSame([['0999', null], ['1000', '1001'], ['1001', '1001']], $numbers($typed));
        $this->assertSame([[], [], ['Check 1001 is given to Bea in this run too.']], array_column($typed['payments'], 'notices'));
        // A number used already is said, suggested or typed.
        $this->recordExpense($this->expenseForm(['account_id' => $this->accountId('1010'), 'method' => 'check', 'reference' => '1000', 'expense_date' => '2027-05-07']), 'an earlier check');
        $said = 'Check 1000 is used on 1010 Checking already: Expense 2, May 7, 2027.';
        $this->assertSame([[], [$said], []], array_column($service->preview($form)['payments'], 'notices'));
        $this->assertSame([[$said], [$said, 'Check 1000 is given to Ann in this run too.'], []], array_column($service->preview(['references' => [$ann->id => '1000']] + $form)['payments'], 'notices'));

        // No checks, no numbers.
        $this->assertSame([[null, null], [null, null], [null, null]], $numbers($service->preview(['method' => 'bank_transfer'] + $form)));
        // Dated today when no date is given; the balance is the day's.
        $this->assertSame($service->preview($form)['balance_before_minor'], $service->preview(['payment_date' => null] + $form)['balance_before_minor']);
        $this->assertSame(app(Balances::class)->asOf('2027-05-12')[$this->accountId('1010')]->minor(), $service->preview(['payment_date' => '2027-05-12'] + $form)['balance_before_minor']);
        $this->assertSame(0, BillPayment::query()->count());
    }

    public function test_the_question_writes_nothing_and_locks_nothing(): void
    {
        $this->showLocksInQueries();
        $form = $this->runForm([$this->billOf($this->vendor())]);
        $rows = $this->rowsWritten();
        $sent = [];
        DB::listen(static function (QueryExecuted $query) use (&$sent): void {
            $sent[] = strtolower($query->sql);
        });
        app(BillPaymentRuns::class)->preview($form);
        app(BillPaymentRuns::class)->preview(['bills' => []] + $form);
        DB::getEventDispatcher()->forget(QueryExecuted::class);
        $this->assertNotSame([], $sent);
        $this->assertSame([], array_values(array_filter($sent, static fn (string $sql): bool => ! str_starts_with($sql, 'select') || (preg_match(self::LOCKS, $sql) === 1 && ! str_contains($sql, 'lock_changes')))));
        $this->assertSame($rows, $this->rowsWritten());
    }

    public function test_what_stops_the_whole_run_is_said_once(): void
    {
        [$one, $two] = [$this->billOf($this->newVendor('Ann')), $this->billOf($this->newVendor('Bea'))];
        $service = app(BillPaymentRuns::class);
        $form = $this->runForm([$one, $two]);
        $cases = [
            'date_invalid' => ['payment_date' => 'soon'],
            'before_payables_start' => ['payment_date' => '2027-04-30'],
            'account_not_money' => ['account_id' => $this->accountId('5010')],
            'method_invalid' => ['method' => 'coins'],
            'too_long' => ['memo' => str_repeat('x', 501)],
        ];

        foreach ($cases as $reason => $fields) {
            $asked = $service->preview($fields + $form);
            $this->assertContains($reason, array_column($asked['refusals'], 'reason'), $reason);
            $this->assertSame([[], []], array_map(static fn (array $of): array => array_diff(array_column($of['refusals'], 'reason'), ['application_before_document_date']), $asked['payments']), "{$reason}: not once more for each vendor");
            $this->assertSame([0, [null, null]], [$asked['total_minor'], array_column($asked['payments'], 'suggested_check')], $reason);
            // Recording says it of each payment, and records none.
            $done = $this->payTheRun($fields + $form);
            $this->assertSame([true, true], array_map(static fn (RunPayment $of): bool => $of->payment === null && in_array($reason, (array) $of->refused?->reasons(), true), $done), $reason);
        }

        $this->assertNull($service->preview(['account_id' => 9999] + $form)['balance_before_minor']);
        $this->assertNull($service->preview(['payment_date' => 'soon'] + $form)['balance_after_minor']);
        LedgerAccount::query()->where('role', 'payables')->update(['role' => null]);
        $this->assertSame([['no_payables_account'], [], []], [array_column($service->preview($form)['refusals'], 'reason'), ...array_column($service->preview($form)['payments'], 'refusals')]);
        $this->assertSame(0, BillPayment::query()->count());
    }

    public function test_a_run_with_no_bill_or_one_that_is_not_there_records_nothing_for_anyone(): void
    {
        $bill = $this->billOf($this->vendor());

        foreach ([[[], [['run_needs_a_bill', null]]], ['none', [['run_needs_a_bill', null]]], [[['vendor_bill_id' => $bill->id, 'owed_minor' => 5000], ['vendor_bill_id' => 99], 'x'], [['bill_other_vendor', 2], ['bill_other_vendor', 3]]]] as [$bills, $said]) {
            $form = ['bills' => $bills] + $this->runForm([]);
            $this->assertSame($said, self::said(app(BillPaymentRuns::class)->preview($form)['refusals']));
            $refused = $this->assertRefusedFor(array_column($said, 0), fn () => $this->payTheRun($form));
            $this->assertSame($said, self::said($refused->refusals()));
        }

        $this->expectException(InvalidArgumentException::class);
        app(BillPaymentRuns::class)->record($this->runForm([$bill]), 'not a key');
    }

    public function test_a_ticked_bill_is_paid_in_full_or_not_at_all(): void
    {
        $bill = $this->billOf($this->vendor(), 8500);
        $this->payBills($this->billPaymentForm(['amount_minor' => 2500], [[$bill, 2500]]), 'part');
        // What is applied to it later is taken off, as for any payment.
        $credit = $this->recordCredit($this->creditForm(['total_minor' => 1000]), 'credit');
        $this->useOn($credit, $bill, 1000, 'use', '2027-05-12');
        $service = app(BillPaymentRuns::class);
        $form = ['bills' => [['vendor_bill_id' => $bill->id], ['vendor_bill_id' => $bill->id]]] + $this->runForm([]);
        $this->assertSame([5000, []], [$service->preview($form)['payments'][0]['amount_minor'], $service->preview($form)['payments'][0]['refusals']], 'owed as shown when the page first asks, and once when ticked twice');

        // Not as shown any more: less is owed than was agreed to, or more, or nothing was agreed to.
        foreach (['application_over_open_balance' => 6000, 'run_pays_in_full' => 4000] as $reason => $shown) {
            $other = ['bills' => [['vendor_bill_id' => $bill->id, 'owed_minor' => $shown]]] + $form;
            $this->assertSame([[$reason, 1]], self::said($service->preview($other)['payments'][0]['refusals']));
            $this->assertSame([['Keyline Parts Supply', [$reason]]], self::outcome($this->payTheRun($other)));
        }

        $this->assertSame([['Keyline Parts Supply', ['run_pays_in_full']]], self::outcome($this->payTheRun($form)), 'record() is told what was shown');
        $this->assertSame('Bill 1 is owed $50.00 on May 10, 2027, and this run would pay $40.00 of it. A run pays each bill in full: look at it again.', $service->preview($other)['payments'][0]['refusals'][0]->sentence);
        $negative = ['bills' => [['vendor_bill_id' => $bill->id, 'owed_minor' => -5]]] + $form;
        $this->assertSame([['amount_not_above_zero', null], ['amount_not_above_zero', 1]], self::said($service->preview($negative)['payments'][0]['refusals']));
        $this->assertSame(1, BillPayment::query()->count());
    }

    public function test_a_bill_that_is_paid_void_or_not_dated_yet_is_refused_for_its_vendor_alone(): void
    {
        [$ann, $bea, $cal, $dee] = array_map($this->newVendor(...), ['Ann', 'Bea', 'Cal', 'Dee']);
        $paid = $this->billOf($ann);
        $paidToo = $this->billOf($ann, 700);
        $void = $this->billOf($bea);
        $later = $this->billOf($cal, 5000, '2027-05-11');
        $good = $this->billOf($dee);
        $form = $this->runForm([$paid, $paidToo, $void, $later, $good]);
        $form['bills'][3]['owed_minor'] = 5000;
        $this->payBills($this->billPaymentForm(['contact_id' => $ann->id], [[$paid, 5000]]), 'paid');
        $this->voidIt($void);

        $done = $this->payTheRun($form);
        $this->assertSame([['Ann', ['application_over_open_balance']], ['Bea', ['bill_void']], ['Cal', ['application_before_document_date']], ['Dee', 2]], self::outcome($done));
        $this->assertSame([700, 0], [$this->owed($paidToo), $this->owed($good)], 'a vendor\'s payment is whole or not at all');
        $this->assertStringContainsString('Bill 1 is owed $0.00', (string) $done[0]->refused?->getMessage());

        // The question, asked with nothing said about what is owed: a bill with nothing owed is not left out in silence.
        $asked = app(BillPaymentRuns::class)->preview(['bills' => array_map(static fn (VendorBill $bill): array => ['vendor_bill_id' => $bill->id], [$paidToo, $paid, $void, $good])] + $form);
        $this->assertSame([[['application_over_open_balance', 2]], [['bill_void', 1]], [['application_over_open_balance', 1]]], array_map(static fn (array $of): array => self::said($of['refusals']), $asked['payments']));
        $this->assertSame('Bill 1 is owed nothing on May 10, 2027, so there is nothing to pay.', $asked['payments'][0]['refusals'][0]->sentence);
        $this->assertSame(0, $asked['total_minor']);
        $this->assertTheBooksCheck();
    }

    public function test_the_number_of_a_refused_payment_goes_to_the_next(): void
    {
        [$ann, $bea, $cal] = array_map($this->newVendor(...), ['Ann', 'Bea', 'Cal']);
        $bills = [$this->billOf($ann, 100), $this->billOf($bea, 200), $this->billOf($cal, 300)];
        $form = $this->runForm($bills, ['references' => [$bea->id => str_repeat('9', 101)]]);
        $this->recordExpense($this->expenseForm(['account_id' => $this->accountId('1010'), 'method' => 'check', 'reference' => '1207']), 'a check');
        $asked = app(BillPaymentRuns::class)->preview($form);
        $this->assertSame(['1208', null, '1209'], array_column($asked['payments'], 'suggested_check'));
        $this->assertSame([[], [['too_long', null]], []], array_map(static fn (array $of): array => self::said($of['refusals']), $asked['payments']));
        $this->assertSame([400, []], [$asked['total_minor'], $asked['refusals']]);
    }

    public function test_the_same_form_sent_twice_answers_with_the_first_for_every_vendor(): void
    {
        [$ann, $bea] = array_map($this->newVendor(...), ['Ann', 'Bea']);
        $form = $this->runForm([$this->billOf($ann), $this->billOf($bea)], ['references' => [$ann->id => '1208', $bea->id => '1209']]);
        $first = $this->payTheRun($form);
        $rows = $this->rowsWritten();
        // Even when the books have closed on it since: what is recorded is the answer.
        $this->travelTo('2027-06-02 12:00:00');
        app(Lock::class)->close('2027-05-31');
        $rows['next number'] = $this->rowsWritten()['next number'];
        $rows['activity_history'] = $this->rowsWritten()['activity_history'];
        $again = $this->payTheRun($form);
        $this->assertSame([self::outcome($first), $rows], [self::outcome($again), $this->rowsWritten()]);
        $this->assertSame([[true, true], [false, false]], array_map(static fn (array $done): array => array_map(static fn (RunPayment $of): bool => (bool) $of->payment?->wasRecentlyCreated, $done), [$first, $again]));

        // Each payment's key is made from the run's and its vendor.
        $this->assertSame([substr(hash('sha256', 'bill-run|'.md5('run')."|{$ann->id}"), 0, 32), BillPaymentRuns::requestKey(md5('run'), $bea->id)], BillPayment::query()->orderBy('id')->pluck('request_key')->all());
    }

    public function test_a_vendor_refused_is_recorded_when_the_form_comes_again_and_is_right(): void
    {
        [$ann, $bea, $cal] = array_map($this->newVendor(...), ['Ann', 'Bea', 'Cal']);
        $bills = [$this->billOf($ann), $this->billOf($bea), $this->billOf($cal)];
        $form = $this->runForm($bills);
        $part = $this->payBills($this->billPaymentForm(['contact_id' => $bea->id, 'amount_minor' => 1000], [[$bills[1], 1000]]), 'part');
        $this->assertSame([['Ann', 2], ['Bea', ['application_over_open_balance']], ['Cal', 3]], self::outcome($this->payTheRun($form)));
        $this->voidIt($part);
        $this->assertSame([['Ann', 2], ['Bea', 4], ['Cal', 3]], self::outcome($this->payTheRun($form)));
        $this->assertSame([0, 0, 0], array_map(fn (VendorBill $bill): int => $this->owed($bill), $bills));
        $this->assertTheBooksCheck();
    }

    public function test_a_run_cut_short_keeps_what_was_paid_and_is_finished_by_sending_it_again(): void
    {
        [$ann, $bea, $cal] = array_map($this->newVendor(...), ['Ann', 'Bea', 'Cal']);
        $bills = [$this->billOf($ann), $this->billOf($bea), $this->billOf($cal)];
        $form = $this->runForm($bills);
        $rows = $this->rowsWritten();
        // As when the process dies: in the middle of the second payment, its entry posted already.
        DB::listen(static function (QueryExecuted $query): void {
            static $payments = 0;

            if (preg_match('/^insert into [`"]bill_payments[`"]/', $query->sql) === 1 && ++$payments === 2) {
                throw new RuntimeException('The power went.');
            }
        });

        try {
            $this->payTheRun($form);
            $this->fail('it was cut short');
        } catch (RuntimeException $error) {
            $this->assertSame('The power went.', $error->getMessage());
        } finally {
            DB::getEventDispatcher()->forget(QueryExecuted::class);
        }

        $now = $this->rowsWritten();
        $this->assertSame([1, 1, 1], [$now['bill_payments'] - $rows['bill_payments'], $now['ledger_entries'] - $rows['ledger_entries'], $now['bill_applications'] - $rows['bill_applications']], 'the first stands whole, and nothing of the second');
        $this->assertSame([0, 5000, 5000], array_map(fn (VendorBill $bill): int => $this->owed($bill), $bills));

        $done = $this->payTheRun($form);
        $this->assertSame([['Ann', 1], ['Bea', 2], ['Cal', 3]], self::outcome($done));
        $this->assertSame([false, true, true], array_map(static fn (RunPayment $of): bool => (bool) $of->payment?->wasRecentlyCreated, $done));
        $this->assertTheBooksCheck();
    }

    public function test_a_payment_of_a_run_is_voided_like_any_other_and_the_run_does_not_pay_again(): void
    {
        $bill = $this->billOf($this->vendor());
        $form = $this->runForm([$bill]);
        $payment = $this->payTheRun($form)[0]->payment;
        $this->assertNotNull($payment);
        $this->voidIt($payment);
        $this->assertSame([['Keyline Parts Supply', $payment->id]], self::outcome($this->payTheRun($form)), 'the answer is the first payment, void since');
        $this->assertSame([5000, 1], [$this->owed($bill), BillPayment::query()->count()]);
        // Another run of it is another form.
        $this->assertSame([['Keyline Parts Supply', $payment->id + 1]], self::outcome($this->payTheRun($form, 'another run')));
    }

    public function test_a_retired_vendor_is_paid_what_it_is_owed(): void
    {
        $bill = $this->billOf($this->vendor());
        Contact::query()->whereKey($this->vendor()->id)->update(['retired_at' => '2027-05-10 12:00:00']);
        $this->assertSame([['Keyline Parts Supply', 1]], self::outcome($this->payTheRun($this->runForm([$bill]))));
        $this->assertSame(0, $this->owed($bill));
    }
}
