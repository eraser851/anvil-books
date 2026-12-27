<?php

namespace Tests\Feature\Bills;

use App\Bills\BillPayments;
use App\Bills\BillVoids;
use App\Bills\CreditUses;
use App\Bills\VendorCreditRefunds;
use App\Bills\VendorCredits;
use App\Ledger\LineInput;
use App\Ledger\Refusal;
use App\Ledger\Refused;
use App\Models\BillApplication;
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
        $this->assertSame(['Tamarack Lodge is marked a vendor when it is recorded.', '$50.00 is kept as a credit with Tamarack Lodge.'], $service->preview($this->billPaymentForm(['contact_id' => $lodge->id, 'keep_credit' => true]))['notices']);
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
}
