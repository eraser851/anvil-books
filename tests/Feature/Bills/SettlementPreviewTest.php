<?php

namespace Tests\Feature\Bills;

use App\Bills\BillPaymentReading;
use App\Bills\BillPayments;
use App\Bills\BillVoids;
use App\Bills\CreditUses;
use App\Bills\PaymentsByVendor;
use App\Bills\VendorCreditRefunds;
use App\Bills\VendorCredits;
use App\Ledger\Balances;
use App\Ledger\LineInput;
use App\Ledger\Money;
use App\Ledger\Refusal;
use App\Ledger\Refused;
use App\Models\BillApplication;
use App\Models\BillPayment;
use App\Models\LedgerAccount;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\RecordsBills;
use Tests\Support\ShowsLocksInQueries;
use Tests\TestCase;

/**
 * What the pages of payments and credits will ask the services before anything
 * is written: the preview() of BillPayments, VendorCredits, CreditUses and
 * VendorCreditRefunds, in the style of BillPreviewTest. Each says what the
 * write itself then says or posts, writes nothing and locks no document, no
 * contact and not the ledger (the lock date is read as App\Ledger\Lock always
 * reads it, with a shared lock that ends with its query).
 */
class SettlementPreviewTest extends TestCase
{
    use RecordsBills;
    use RunsOnEngines;
    use ShowsLocksInQueries;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startBillBooks();
        $this->showLocksInQueries();
    }

    /**
     * Each form is previewed, and then recorded: the same refusals, or the entry the preview showed.
     *
     * @param  array<string, array<string, mixed>>  $forms
     * @param  Closure(array<string, mixed>): array<string, mixed>  $preview
     * @param  Closure(array<string, mixed>, string): (Model|list<Model>)  $record
     * @param  int  $goThrough  how many are recorded
     */
    private function assertThePreviewSaysWhatRecordingDoes(array $forms, Closure $preview, Closure $record, int $goThrough): void
    {
        $said = static fn (array $refusals): array => array_map(static fn (Refusal $of): array => [$of->reason, $of->sentence, $of->line], $refusals);
        $codes = LedgerAccount::query()->pluck('code', 'id');
        $recorded = 0;

        foreach ($forms as $what => $form) {
            $before = $this->rowsWritten();
            $sent = [];
            DB::listen(static function (QueryExecuted $query) use (&$sent): void {
                $sent[] = strtolower($query->sql);
            });
            $shown = $preview($form);
            DB::getEventDispatcher()->forget(QueryExecuted::class);
            $this->assertNotSame([], $sent);
            $this->assertSame([], array_values(array_filter($sent, static fn (string $sql): bool => ! str_starts_with($sql, 'select') || (preg_match(self::LOCKS, $sql) === 1 && ! str_contains($sql, 'lock_changes')))), "{$what}: a preview only reads, and locks nothing");
            $this->assertSame($before, $this->rowsWritten(), "{$what}: a preview writes nothing");

            try {
                $document = $record($form, $what);
            } catch (Refused $refused) {
                $this->assertSame($said($refused->refusals()), $said($shown['refusals']), $what);
                $this->assertSame([], ($shown['lines'] ?? []) + ($shown['notices'] ?? []), $what);

                continue;
            }

            $this->assertSame([], $shown['refusals'], $what);
            $recorded++;

            if ($document instanceof Model) {
                $this->assertSame($this->postedLines((int) $document->getAttribute('entry_id')), array_map(static fn (LineInput $line): array => [(string) $codes[$line->account], $line->amountMinor, $line->contactId, $line->memo], $shown['lines']), $what);
            }
        }

        $this->assertSame($goThrough, $recorded);
        $this->assertTheBooksCheck();
    }

    public function test_a_payment(): void
    {
        $bill = $this->recordBill($this->billForm(), 'bill');
        $service = app(BillPayments::class);
        $this->assertThePreviewSaysWhatRecordingDoes([
            'too much' => $this->billPaymentForm(['amount_minor' => 6000], [[$bill, 6000]]),
            'not ticked' => $this->billPaymentForm(['amount_minor' => 6000], [[$bill, 5000]]),
            'nothing' => [],
            'wrong all over' => $this->billPaymentForm(['payment_date' => '2026-12-31', 'account_id' => 1, 'method' => 'coins', 'copied_from_bill_payment_id' => 9], [[$bill, -4]]),
            'part' => $this->billPaymentForm(['amount_minor' => 1000], [[$bill, 1000]]),
            'the rest and more' => $this->billPaymentForm(['amount_minor' => 6000, 'keep_credit' => true], [[$bill, 4000]]),
            'again' => $this->billPaymentForm(['amount_minor' => 4000], [[$bill, 4000]]),
        ], $service->preview(...), $this->payBills(...), 2);

        // The rest is said when the form is refused for it too, to label the tick.
        $this->assertSame([1000, []], array_values(array_intersect_key($service->preview($this->billPaymentForm(['amount_minor' => 1000])), ['kept_minor' => 0, 'notices' => 0])));
        $lodge = $this->customerOnly();
        $this->assertSame(['Tamarack Lodge is marked a vendor when it is recorded.', 'The rest, $50.00, is kept as a credit with Tamarack Lodge.'], $service->preview($this->billPaymentForm(['contact_id' => $lodge->id, 'keep_credit' => true]))['notices']);
        $wrong = $this->payBills($this->billPaymentForm(['keep_credit' => true]), 'wrong');
        $made = app(BillVoids::class)->voidAndCopy($wrong, null, 'Wrong', md5('void'));
        $this->assertContains("It is kept as the copy of {$wrong->label()}, which is void.", $service->preview($made->form)['notices']);
    }

    public function test_a_credit(): void
    {
        $bill = $this->recordBill($this->billForm(), 'bill');
        $service = app(VendorCredits::class);
        $this->assertThePreviewSaysWhatRecordingDoes([
            'more than its bill' => $this->creditForm(['vendor_bill_id' => $bill->id, 'total_minor' => 5001]),
            'nothing' => [],
            'wrong all over' => $this->creditForm(['credit_date' => '2026-12-31', 'vendor_bill_id' => 77, 'number' => str_repeat('9', 101), 'copied_from_vendor_credit_id' => 9, 'keep_receipts' => [1]], [['2100', 5], [null, null]]),
            'for the bill' => $this->creditForm(['vendor_bill_id' => $bill->id], [['5010', 2500, 'Strings'], ['5010', -500]]),
            'for none' => $this->creditForm(),
        ], $service->preview(...), $this->recordCredit(...), 2);

        $this->payBills($this->billPaymentForm(['amount_minor' => 2500], [[$bill, 2500]]), 'pay');
        $shown = $service->preview($this->creditForm(['vendor_bill_id' => $bill->id]));
        $this->assertSame([500, ['$5.00 is applied to Bill 1.', '$15.00 is kept as a credit with Keyline Parts Supply.']], [$shown['applied_minor'], $shown['notices']]);
    }

    public function test_a_use(): void
    {
        $bill = $this->recordBill($this->billForm(), 'bill');
        $credit = $this->recordCredit($this->creditForm(), 'credit');
        $this->assertThePreviewSaysWhatRecordingDoes([
            'too much' => $this->useForm([[$credit, $bill, 2001]]),
            'nothing' => [],
            'all' => $this->useForm([[$credit, $bill, 2000]]),
            'again' => $this->useForm([[$credit, $bill, 2000]]),
        ], app(CreditUses::class)->preview(...), static fn (array $form, string $key): array => app(CreditUses::class)->record($form, md5($key)), 1);
        $this->assertSame(1, BillApplication::query()->count());
    }

    public function test_a_refund(): void
    {
        $credit = $this->recordCredit($this->creditForm(), 'credit');
        $this->assertThePreviewSaysWhatRecordingDoes([
            'too much' => $this->creditRefundForm([[$credit, 2001]]),
            'nothing' => [],
            'less than it draws' => $this->creditRefundForm([[$credit, 2000]], ['amount_minor' => 100, 'method' => '']),
            'some' => $this->creditRefundForm([[$credit, 1500]]),
            'again' => $this->creditRefundForm([[$credit, 1500]]),
        ], app(VendorCreditRefunds::class)->preview(...), $this->refundCredit(...), 1);
    }

    // ---- What the forms are filled from -----------------------------------------------------------------------

    public function test_the_bill_a_payment_was_opened_for_is_filled_first(): void
    {
        foreach (['one', 'two', 'three'] as $key) {
            $this->recordBill($this->billForm(), $key);
        }

        $filled = fn (int $amount, ?int $first): array => array_map(static fn (array $row): array => [$row['bill']->id, $row['amount_minor']], app(BillPayments::class)->proposeFill($this->vendor()->id, '2027-05-10', $amount, $first)['rows']);
        $this->assertSame([[1, 5000], [2, 1000], [3, 0]], $filled(6000, null));
        $this->assertSame([[1, 1000], [2, 0], [3, 5000]], $filled(6000, 3));
        $this->assertSame([[1, 0], [2, 0], [3, 4000]], $filled(4000, 3));
        $this->assertSame([[1, 5000], [2, 1000], [3, 0]], $filled(6000, 99), 'a bill that is not one of them changes nothing');
    }

    public function test_what_the_account_holds_after_a_payment(): void
    {
        $bill = $this->recordBill($this->billForm(), 'bill');
        $form = $this->billPaymentForm([], [[$bill, 5000]]);
        $holds = fn (): int => (int) (app(Balances::class)->asOf('2027-05-10')[$this->accountId('1010')] ?? Money::ofMinor(0))->minor();
        $before = $holds();
        $asked = app(BillPayments::class)->preview($form)['balance_after_minor'];
        $this->payBills($form, 'pay');
        $this->assertSame([$before - 5000, $before - 5000], [$asked, $holds()]);
        $this->assertNull(app(BillPayments::class)->preview($form)['balance_after_minor'], 'refused now: nothing is owed');
    }

    public function test_the_oldest_credit_is_used_first(): void
    {
        $bills = [$this->recordBill($this->billForm(), 'one')->id, $this->recordBill($this->billForm(), 'two')->id];
        $propose = fn (array $amounts): array => app(CreditUses::class)->proposeUses($this->vendor()->id, '2027-05-10', $amounts);
        $this->assertSame(['uses' => [['from_type' => null, 'from_id' => null, 'vendor_bill_id' => $bills[0], 'amount_minor' => 100]], 'not_covered' => 100], $propose([$bills[0] => 100]), 'nothing is held');
        $this->assertSame(['uses' => [], 'not_covered' => 0], $propose([$bills[0] => 0]));

        $newer = $this->recordCredit($this->creditForm(['credit_date' => '2027-05-09']), 'newer');
        $older = $this->payBills($this->billPaymentForm(['payment_date' => '2027-05-08', 'amount_minor' => 1500, 'keep_credit' => true]), 'older');
        $of = static fn (Model $source, int $bill, int $amount): array => ['from_type' => $source instanceof BillPayment ? 'payment' : 'credit', 'from_id' => $source->id, 'vendor_bill_id' => $bill, 'amount_minor' => $amount];
        $this->assertSame(['uses' => [$of($older, $bills[0], 1000), $of($older, $bills[1], 500), $of($newer, $bills[1], 700)], 'not_covered' => 0], $propose([$bills[0] => 1000, $bills[1] => 1200]));
        $over = $propose([$bills[0] => 3600]);
        $this->assertSame([[$of($older, $bills[0], 1500), $of($newer, $bills[0], 2000), $of($newer, $bills[0], 100)], 100], [$over['uses'], $over['not_covered']]);
        $this->assertNotSame([], app(CreditUses::class)->preview(['date' => '2027-05-10', 'uses' => $over['uses']])['refusals'], 'and so it is refused');
        $this->assertSame(-5, $propose([$bills[0] => -5])['uses'][0]['amount_minor']);
    }

    public function test_the_bills_a_credit_may_still_be_for(): void
    {
        $paid = $this->recordBill($this->billForm(['bill_date' => '2027-05-08']), 'paid');
        $this->payBills($this->billPaymentForm([], [[$paid, 5000]]), 'pay');
        $carried = $this->carryInABill();
        $void = $this->recordBill($this->billForm(), 'void');
        $this->voidIt($void);
        $whole = $this->recordBill($this->billForm(['total_minor' => 2000]), 'whole');
        $this->recordCredit($this->creditForm(['vendor_bill_id' => $whole->id]), 'all of it');
        $part = $this->recordBill($this->billForm(), 'part');
        $credit = $this->recordCredit($this->creditForm(['vendor_bill_id' => $part->id]), 'some of it');
        $rows = app(VendorCredits::class)->billsFor($this->vendor()->id);
        $this->assertSame([[$part->id, [$credit->id], 2000, 3000], [$paid->id, [], 0, 5000], [$carried->id, [], 0, $carried->total_minor]], array_map(static fn (array $row): array => [$row['bill']->id, array_column($row['credits'], 'id'), $row['credited_minor'], $row['room_minor']], $rows));
    }

    public function test_the_payments_file_with_no_dates_leaves_nothing_out(): void
    {
        $bill = $this->recordBill($this->billForm(), 'bill');
        $this->payBills($this->billPaymentForm(['payment_date' => '2027-05-10', 'amount_minor' => 2000], [[$bill, 2000]]), 'one');
        $this->payBills($this->billPaymentForm(['payment_date' => '2027-05-12', 'amount_minor' => 1000], [[$bill, 1000]]), 'two');
        $file = app(PaymentsByVendor::class);
        $this->assertSame($file->csv('2027-05-01', '2027-05-31'), $file->csv(null, null));
        $this->assertSame([true, false], [str_contains($file->csv(null, '2027-05-11'), 'Bill payment 1'), str_contains($file->csv(null, '2027-05-11'), 'Bill payment 2')]);
        $this->assertSame([false, true], [str_contains($file->csv('2027-05-11', null), 'Bill payment 1'), str_contains($file->csv('2027-05-11', null), 'Bill payment 2')]);
    }

    public function test_the_copy_shown_before_the_void_is_the_copy_made_after_it(): void
    {
        $bill = $this->recordBill($this->billForm(['bill_date' => '2027-05-06']), 'bill');
        $payment = $this->payBills($this->billPaymentForm(['payment_date' => '2027-05-07'], [[$bill, 5000]]), 'pay');
        $shown = app(BillVoids::class)->copyForm($payment, '2027-05-09');
        $this->assertSame('2027-05-09', $shown['payment_date']);
        $this->assertSame($shown, app(BillVoids::class)->voidAndCopy($payment, '2027-05-09', 'Wrong', md5('void'))->form);
    }

    public function test_a_release_by_the_void_is_told_from_one_taken_off(): void
    {
        $bill = $this->recordBill($this->billForm(), 'bill');
        $payment = $this->payBills($this->billPaymentForm(['amount_minor' => 5000], [[$bill, 5000]]), 'pay');
        $this->takeOff(BillApplication::query()->sole());
        $this->useOn($payment, $bill, 3000, 'again');
        $this->voidIt($payment);
        $settled = app(BillPaymentReading::class)->on($payment, '2027-05-10')['settled'];
        $this->assertSame([[5000, false], [-5000, false], [3000, false], [-3000, true]], array_map(static fn (array $row): array => [$row['amount']->minor(), $row['by_void']], $settled));
    }
}
