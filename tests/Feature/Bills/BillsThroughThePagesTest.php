<?php

namespace Tests\Feature\Bills;

use App\Models\BankMatch;
use App\Models\BillApplication;
use App\Models\BillPayment;
use App\Models\DocumentVoid;
use App\Models\VendorBill;
use App\Models\VendorCredit;
use App\Models\VendorCreditRefund;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\ReplaysLarkspurBills;
use Tests\Support\SendsBillForms;
use Tests\TestCase;

/**
 * The two months of the bills fixture recorded through the pages alone, as
 * form posts, each form sent twice, and compared row by row, in every table,
 * with the same months replayed through the services
 * (Tests\Support\ReplaysLarkspurBills).
 *
 * Through a page: the start date, the vendors' terms, the carried-in bill,
 * every bill, the run, every payment, both credits, the use of a rest, the
 * refund, and both voids, the payment's as "Void and copy" with its copy; the
 * last payment on the bank's page of its line, "Record as" a bill payment. NOT
 * through a page here: what is no document of bills (the journal entry, the
 * invoice's payment, the expense, the bank's line typed).
 */
class BillsThroughThePagesTest extends TestCase
{
    use ReplaysLarkspurBills {
        startPayablesFromTheFixture as private startThroughTheServices;
        billFromTheFixture as private billThroughTheServices;
        runFromTheFixture as private runThroughTheServices;
        billPaymentFromTheFixture as private billPaymentThroughTheServices;
        billPaymentFromTheBank as private billPaymentOfTheBankThroughTheServices;
        vendorCreditFromTheFixture as private vendorCreditThroughTheServices;
        useFromTheFixture as private useThroughTheServices;
        creditRefundFromTheFixture as private creditRefundThroughTheServices;
        billVoidFromTheFixture as private billVoidThroughTheServices;
        billFields as private fieldsForTheServices;
    }
    use RunsOnEngines;
    use SendsBillForms;

    private bool $throughThePages = false;

    /** @var list<string> the events sent as forms */
    private array $sent = [];

    public function test_the_fixtures_months_recorded_through_the_pages_are_the_same_rows(): void
    {
        $this->replayLarkspurBills();
        $this->assertSame([], $this->sent);
        $services = $this->everyTable();
        $this->migrateFreshOnTheSelectedEngine();

        $this->throughThePages = true;
        $this->replayLarkspurBills();
        $pages = $this->everyTable();

        $this->assertSame(array_keys($services), array_keys($pages));

        foreach ($services as $table => $rows) {
            $this->assertSame([[], []], [array_values(array_diff($rows, $pages[$table])), array_values(array_diff($pages[$table], $rows))], $table);
            $this->assertCount(count($rows), $pages[$table], $table);
        }

        $this->assertSame([9, 8, 2, 1, 2], [VendorBill::query()->count(), BillPayment::query()->count(), VendorCredit::query()->count(), VendorCreditRefund::query()->count(), DocumentVoid::query()->whereIn('document_type', [VendorBill::DOCUMENT_TYPE, BillPayment::DOCUMENT_TYPE])->count()]);
        $this->assertSame([
            'start-payables', 'bill-1', 'bill-2', 'bill-3', 'run-oct', 'credit-1', 'bill-4', 'bill-5', 'pay-corliss-oct', 'bill-6', 'pay-keyline-nov', 'void-bill-6', 'bill-7', 'use-keyline-rest',
            'bill-8', 'pay-cedar-nov', 'pay-corliss-savings', 'void-corliss-savings', 'pay-corliss-nov', 'credit-2', 'refund-keyline', 'pay-keyline-bank', 'bill-9',
        ], $this->sent);
    }

    /** @return array<string, list<string>> every table's rows but those of sessions, jobs and the like, in one order */
    private function everyTable(): array
    {
        $tables = [];
        $batches = [];

        foreach (Schema::getTables(Schema::getCurrentSchemaName()) as $table) {
            if (! in_array($table['name'], ['sessions', 'cache', 'cache_locks', 'migrations', 'users', 'anvil_schema_fingerprint'], true) && ! str_starts_with($table['name'], 'sqlite_')) {
                $rows = DB::table($table['name'])->get()->map(static function (object $row) use (&$batches): string {
                    // An action's batch is a mark made at random: its place among them is what counts.
                    $batch = isset($row->batch) ? ['batch' => $batches[$row->batch] ??= count($batches)] : [];

                    return json_encode($batch + (array) $row, JSON_THROW_ON_ERROR);
                })->all();
                sort($rows);
                $tables[$table['name']] = $rows;
            }
        }

        ksort($tables);

        return $tables;
    }

    /** Whether an event goes through its page now; it is then named as sent. */
    private function throughAPage(string $key): bool
    {
        if ($this->throughThePages) {
            $this->sent[] = $key;
        }

        return $this->throughThePages;
    }

    /** @param array<string, mixed> $event @param list<array{vendor: string, days: int, entered_on: string}> $terms */
    private function startPayablesFromTheFixture(array $event, array $terms): void
    {
        if (! $this->throughAPage($event['key'])) {
            $this->startThroughTheServices($event, $terms);

            return;
        }

        $this->post(route('bills-settings.update'), ['start_date' => $event['start_date']])->assertRedirect();

        foreach ($terms as $of) {
            $url = route('contacts.show', $this->customerIds[$of['vendor']]);
            $update = route('contacts.update', $this->customerIds[$of['vendor']]);
            $this->post($update, ['vendor_terms' => (string) $of['days']] + $this->formFields((string) $this->get($url)->getContent(), $update))->assertRedirect();
        }
    }

    /**
     * What the services take for a bill; the replay asks for it when it carries one in, which is then done through its page.
     *
     * @param  array<string, mixed>  $bill
     * @return array<string, mixed>
     */
    protected function billFields(array $bill): array
    {
        if (($bill['type'] ?? '') === 'carried_in_bill' && $this->throughAPage($bill['key'])) {
            $form = ['key' => md5($bill['key']), 'vendor' => (string) $this->customerIds[$bill['vendor']], 'number' => $bill['number'], 'date' => $bill['date'], 'due' => $bill['due_date'], 'amount' => self::typedCents($bill['amount']), 'memo' => $bill['memo']];
            $this->post(route('bills-settings.carry-in.store'), $form)->assertRedirect();
        }

        return $this->fieldsForTheServices($bill);
    }

    /** @param array<string, mixed> $bill */
    protected function billFromTheFixture(array $bill, string $key): VendorBill
    {
        if (! $this->throughAPage($key)) {
            return $this->billThroughTheServices($bill, $key);
        }

        $url = route('expenses.bills.store');
        $form = ['key' => md5($key), 'vendor' => (string) $this->customerIds[$bill['vendor']], 'date' => $bill['date']] + $this->openForm($url);
        // The vendor's terms give the due date, unless it was typed.
        $form = $this->updateForm($url, $form, 'totals');

        if ($bill['due_typed']) {
            $form['due'] = $bill['due_date'];
        }

        $this->assertSame($bill['due_date'], $form['due'], $key);
        $this->recordTwice($url, ['number' => (string) $bill['number'], 'amount' => self::typedCents($bill['amount']), 'memo' => (string) $bill['memo'], 'lines' => $this->typedLines($bill['lines'])] + $form);

        return VendorBill::query()->where('request_key', md5($key))->sole();
    }

    /** @param list<array{account: string, amount: int, memo: string|null}> $lines @return array<int, array<string, string>> */
    private function typedLines(array $lines): array
    {
        $rows = [];

        foreach ($lines as $index => $line) {
            $rows[$index + 1] = ['account' => (string) $this->accountId($line['account']), 'amount' => self::typedCents($line['amount']), 'memo' => (string) $line['memo']];
        }

        return $rows;
    }

    /** The bills ticked, the question's numbers as it gives them, and the run's own page. @param array<string, mixed> $run */
    private function runFromTheFixture(array $run): void
    {
        if (! $this->throughAPage($run['key'])) {
            $this->runThroughTheServices($run);

            return;
        }

        $url = route('expenses.bills.payments.run.store');
        $form = ['key' => md5($run['key']), 'date' => $run['date'], 'account' => (string) $this->accountId($run['account']), 'method' => $run['method']] + $this->openForm($url);
        $this->assertArrayNotHasKey('pay', $form, 'nothing is ticked at first');

        foreach (array_merge(...array_column($run['payments'], 'applications')) as $of) {
            $form['pay'][$this->replayedBills[$of['bill']]] = '1';
        }

        $asked = $this->formFields($this->askThe($url, $form));
        $this->assertSame(array_column($run['payments'], 'reference'), array_values($asked['check']), 'the numbers it gives');
        $this->recordTwice($url, $form)->assertRedirect(route('expenses.bills.payments.runs.show', md5($run['key'])));

        foreach ($run['payments'] as $payment) {
            $this->replayedBillPayments[$payment['key']] = BillPayment::query()->where('reference', $payment['reference'])->where('contact_id', $this->customerIds[$payment['vendor']])->sole()->id;
        }
    }

    /** "Record as" on the bank's line: the form as it opens has the vendor, the bill and the amounts already. @param array<string, mixed> $payment */
    protected function billPaymentFromTheBank(array $payment): BankMatch
    {
        if (! $this->throughAPage($payment['key'])) {
            return $this->billPaymentOfTheBankThroughTheServices($payment);
        }

        $line = $this->typedBillLines[$payment['from_line']['import']];
        $url = route('bank.record', [$line, 'bill_payment']);
        $form = $this->openForm($url);
        $this->assertSame((string) $this->customerIds[$payment['vendor']], $form['vendor'], 'the vendor the bank\'s words name');
        $this->assertSame(array_combine(array_map(fn (array $of): int => $this->replayedBills[$of['bill']], $payment['applications']), array_map(static fn (array $of): string => self::typedCents($of['amount']), $payment['applications'])), $form['apply']);
        $this->recordTwice($url, $form);
        $match = BankMatch::query()->latest('id')->firstOrFail();
        $this->replayedBillMatches[$payment['key']] = $match->id;

        return $match;
    }

    /** @param array<string, mixed> $payment */
    protected function billPaymentFromTheFixture(array $payment, string $key): BillPayment
    {
        // One the bank had first is recorded from its line, below.
        if (isset($payment['from_line']) || ! $this->throughAPage($key)) {
            return $this->billPaymentThroughTheServices($payment, $key);
        }

        $url = route('expenses.bills.payments.store');
        $typed = ['key' => md5($key), 'vendor' => (string) $this->customerIds[$payment['vendor']], 'date' => $payment['date'], 'amount' => self::typedCents($payment['amount']), 'account' => (string) $this->accountId($payment['account']), 'method' => $payment['method']];
        $copy = isset($payment['copied_from']) ? $this->replayedBillPayments[$payment['copied_from']] : null;
        $form = $copy === null ? $this->updateForm($url, $typed + $this->openForm($url)) : $typed + $this->openForm("{$url}?copy={$copy}");
        // The bills the oldest due first are the fixture's, and so is the check's number.
        $this->assertEquals(array_combine(array_map(fn (array $of): int => $this->replayedBills[$of['bill']], $payment['applications']), array_map(static fn (array $of): string => self::typedCents($of['amount']), $payment['applications'])), array_filter($form['apply']), $key);
        $this->assertSame((string) $payment['reference'], $form['reference'], $key);
        $this->recordTwice($url, ($payment['keep_credit'] ? ['keep' => '1'] : []) + ['memo' => (string) $payment['memo']] + $form);

        return BillPayment::query()->where('request_key', md5($key))->sole();
    }

    /** @param array<string, mixed> $credit */
    protected function vendorCreditFromTheFixture(array $credit, string $key): VendorCredit
    {
        if (! $this->throughAPage($key)) {
            return $this->vendorCreditThroughTheServices($credit, $key);
        }

        $url = route('expenses.bills.credits.store');
        $form = $credit['bill'] === null
            ? ['vendor' => (string) $this->customerIds[$credit['vendor']]] + $this->openForm($url)
            : $this->openForm($url.'?bill='.$this->replayedBills[$credit['bill']]);
        $this->recordTwice($url, ['key' => md5($key), 'number' => $credit['number'], 'date' => $credit['date'], 'amount' => self::typedCents($credit['amount']), 'memo' => $credit['memo'], 'lines' => $this->typedLines($credit['lines'])] + $form);

        return VendorCredit::query()->where('request_key', md5($key))->sole();
    }

    /** @param array<string, mixed> $use @return list<BillApplication> */
    protected function useFromTheFixture(array $use, string $key): array
    {
        if (! $this->throughAPage($key)) {
            return $this->useThroughTheServices($use, $key);
        }

        $url = route('expenses.bills.credits.use.store');
        $form = ['key' => md5($key), 'date' => $use['date']] + $this->openForm($url.'?vendor='.$this->customerIds[$use['vendor']]);

        foreach ($use['uses'] as $of) {
            $this->assertSame(self::typedCents($of['amount']), $form['apply'][$this->replayedBills[$of['bill']]], 'the credit held is proposed');
        }

        $first = $this->post($url, ['action' => 'use'] + $form)->assertRedirect(route('expenses.bills.show', $this->replayedBills[$use['uses'][0]['bill']]));
        $this->post($url, ['action' => 'use'] + $form)->assertRedirect((string) $first->headers->get('Location'));

        return array_values(BillApplication::query()->where('request_key', md5($key))->get()->all());
    }

    /** @param array<string, mixed> $refund */
    protected function creditRefundFromTheFixture(array $refund, string $key): VendorCreditRefund
    {
        if (! $this->throughAPage($key)) {
            return $this->creditRefundThroughTheServices($refund, $key);
        }

        $url = route('expenses.bills.refunds.store');
        $form = $this->openForm($url.'?vendor='.$this->customerIds[$refund['vendor']]);
        $this->assertSame(self::typedCents($refund['amount']), $form['amount'], 'all that is held is proposed');
        $this->recordTwice($url, ['key' => md5($key), 'date' => $refund['date'], 'account' => (string) $this->accountId($refund['account']), 'method' => $refund['method'], 'reference' => (string) $refund['reference'], 'memo' => (string) $refund['memo']] + $form);

        return VendorCreditRefund::query()->where('request_key', md5($key))->sole();
    }

    /** The payment's void is "Void and copy": its copy is the fixture's next event. @param array<string, mixed> $void */
    protected function billVoidFromTheFixture(array $void, string $key): DocumentVoid
    {
        if (! $this->throughAPage($key)) {
            return $this->billVoidThroughTheServices($void, $key);
        }

        $bill = $this->replayedBills[$void['document']] ?? null;
        $payment = $this->replayedBillPayments[$void['document']] ?? null;
        $this->voidThroughThePages($bill === null ? route('expenses.bills.payments.void', $payment) : route('expenses.bills.void', $bill), $void['date'], $void['reason'], md5($key), $bill === null)
            ->assertRedirect($bill === null ? route('expenses.bills.payments.create', ['copy' => $payment]) : route('expenses.bills.show', $bill));

        return DocumentVoid::query()->where('request_key', md5($key))->sole();
    }
}
