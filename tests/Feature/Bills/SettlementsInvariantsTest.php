<?php

namespace Tests\Feature\Bills;

use App\Bills\BillsCheck;
use App\Ledger\Refused;
use App\Models\BillApplication;
use App\Models\BillPayment;
use App\Models\VendorBill;
use App\Models\VendorCredit;
use App\Models\VendorCreditRefund;
use Closure;
use PHPUnit\Framework\Attributes\DataProvider;
use Random\Engine\Mt19937;
use Random\Randomizer;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\RecordsBills;
use Tests\TestCase;

/**
 * Many random steps of one vendor's bills through the services, day after day:
 * bills, payments, credits, uses, take-offs, refunds, and voids of all four.
 * The test keeps its own sums of what each bill is owed and what is left of
 * each payment and credit, from what each form said; after every step the
 * services say the same and the bills' check (App\Bills\BillsCheck) finds
 * nothing, and a step that asks for a cent more than there is is refused and
 * writes nothing. The same seed gives the same steps on every engine.
 */
class SettlementsInvariantsTest extends TestCase
{
    use RecordsBills;
    use RunsOnEngines;

    private Randomizer $random;

    private string $day = '2027-05-10';

    private int $step = 0;

    /** @var array<int, int> bill id => owed, those that are not void */
    private array $owes = [];

    /** @var array<string, int> "payment 1" => left, those that are not void */
    private array $holds = [];

    /** @var array<string, BillPayment|VendorCredit> */
    private array $sources = [];

    /** @var array<int, array{source: string, bill: int, amount: int}> application id => what stands */
    private array $stands = [];

    /** @var array<int, array<string, int>> refund id => source => drawn, those that are not void */
    private array $draws = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->startBillBooks();
    }

    /** @return array<string, array{int}> */
    public static function seeds(): array
    {
        return ['one' => [11], 'two' => [23], 'three' => [47]];
    }

    #[DataProvider('seeds')]
    public function test_what_is_owed_and_held_is_what_the_forms_said(int $seed): void
    {
        $this->random = new Randomizer(new Mt19937($seed));
        $done = [];

        for ($this->step = 1; $this->step <= 70; $this->step++) {
            if ($this->random->getInt(0, 3) === 0) {
                $this->day = date('Y-m-d', (int) strtotime("{$this->day} +1 day"));
                $this->travelTo("{$this->day} 12:00:00");
            }

            $steps = ['bill', 'bill', 'pay', 'pay', 'credit', 'use', 'use', 'takeOffOne', 'refund', 'voidOne'];
            $what = $steps[$this->random->getInt(0, count($steps) - 1)];
            $done[$what] = ($done[$what] ?? 0) + ($this->{$what}() ? 1 : 0);
            $this->assertTheSums("step {$this->step}, {$what}");
        }

        // Every kind of step was taken, or the seed shows nothing.
        $this->assertCount(7, array_filter($done), json_encode($done, JSON_THROW_ON_ERROR));
        $this->assertTheBooksCheck();
    }

    private function assertTheSums(string $what): void
    {
        $this->assertSame([], app(BillsCheck::class)->run(), $what);

        foreach (VendorBill::query()->get() as $bill) {
            $this->assertSame($this->owes[$bill->id] ?? 0, $this->owed($bill, $this->day), "{$what}: {$bill->label()}");
        }

        foreach ($this->sources as $name => $source) {
            $this->assertSame($this->holds[$name] ?? 0, $this->left($source, $this->day), "{$what}: {$name}");
        }
    }

    /**
     * One of the keys of those above zero.
     *
     * @template K of array-key
     *
     * @param  array<K, int>  $of
     * @return K|null
     */
    private function one(array $of): int|string|null
    {
        $keys = array_keys(array_filter($of, static fn (int $amount): bool => $amount > 0));

        return $keys === [] ? null : $keys[$this->random->getInt(0, count($keys) - 1)];
    }

    /** Refused for exactly this, and nothing written. */
    private function notOneCentMore(string $reason, Closure $write): void
    {
        $before = $this->rowsWritten();

        try {
            $write();
        } catch (Refused $refused) {
            $this->assertSame([$reason], $refused->reasons(), "step {$this->step}");
            $this->assertSame($before, $this->rowsWritten());

            return;
        }

        $this->fail("step {$this->step}: a cent more was not refused");
    }

    private function noteRows(string $key): void
    {
        foreach (BillApplication::query()->where('request_key', md5($key))->get() as $row) {
            $this->stands[$row->id] = ['source' => "{$row->from_type} {$row->from_id}", 'bill' => $row->vendor_bill_id, 'amount' => $row->amount_minor];
        }
    }

    protected function bill(): bool
    {
        $amount = $this->random->getInt(100, 20000);
        $this->owes[$this->recordBill($this->billForm(['bill_date' => $this->day, 'total_minor' => $amount]), "step {$this->step}")->id] = $amount;

        return true;
    }

    protected function pay(): bool
    {
        [$rows, $sum] = [[], 0];

        foreach (array_filter($this->owes) as $id => $owed) {
            if ($this->random->getInt(0, 1) === 1) {
                $amount = $this->random->getInt(0, 1) === 1 ? $owed : $this->random->getInt(1, $owed);
                $rows[$id] = $amount;
                $sum += $amount;
            }
        }

        $over = $this->random->getInt(0, 2) === 0 || $sum === 0 ? $this->random->getInt(1, 5000) : 0;
        $form = fn (array $rows, int $amount): array => $this->billPaymentForm(['payment_date' => $this->day, 'amount_minor' => $amount, 'keep_credit' => $over > 0], array_map(static fn (int $id, int $of): array => [VendorBill::query()->findOrFail($id), $of], array_keys($rows), $rows));

        foreach ($rows as $id => $amount) {
            $more = $this->owes[$id] - $amount + 1;
            $this->notOneCentMore('application_over_open_balance', fn () => $this->payBills($form([$id => $amount + $more] + $rows, $sum + $over + $more), "more {$this->step}"));

            break;
        }

        $payment = $this->payBills($form($rows, $sum + $over), "step {$this->step}");
        $this->sources["payment {$payment->id}"] = $payment;
        $this->holds["payment {$payment->id}"] = $over;

        foreach ($rows as $id => $amount) {
            $this->owes[$id] -= $amount;
        }

        $this->noteRows("step {$this->step}");

        return true;
    }

    protected function credit(): bool
    {
        $amount = $this->random->getInt(50, 4000);
        $id = $this->random->getInt(0, 2) === 0 ? null : $this->one($this->owes);
        $bill = $id === null ? null : VendorBill::query()->findOrFail($id);
        $before = $bill === null ? 0 : (int) VendorCredit::query()->where('vendor_bill_id', $id)->get()->filter(fn (VendorCredit $of): bool => isset($this->holds["credit {$of->id}"]))->sum('total_minor');
        $form = $this->creditForm(['credit_date' => $this->day, 'vendor_bill_id' => $id, 'total_minor' => $amount]);

        if ($bill !== null && $before + $amount > $bill->total_minor) {
            $this->notOneCentMore('credit_over_bill', fn () => $this->recordCredit($form, "step {$this->step}"));

            return false;
        }

        $credit = $this->recordCredit($form, "step {$this->step}");
        $applied = $id === null ? 0 : min($amount, $this->owes[$id]);
        $this->sources["credit {$credit->id}"] = $credit;
        $this->holds["credit {$credit->id}"] = $amount - $applied;

        if ($applied > 0) {
            $this->owes[$id] -= $applied;
        }

        $this->noteRows("step {$this->step}");

        return true;
    }

    protected function use(): bool
    {
        [$name, $id] = [$this->one($this->holds), $this->one($this->owes)];

        if ($name === null || $id === null) {
            return false;
        }

        $bill = VendorBill::query()->findOrFail($id);
        $most = min($this->holds[$name], $this->owes[$id]);

        if ($this->holds[$name] !== $this->owes[$id]) {
            $this->notOneCentMore($this->holds[$name] < $this->owes[$id] ? 'application_over_credit' : 'application_over_open_balance', fn () => $this->useOn($this->sources[$name], $bill, $most + 1, "more {$this->step}", $this->day));
        }

        $amount = $this->random->getInt(1, $most);
        $this->useOn($this->sources[$name], $bill, $amount, "step {$this->step}", $this->day);
        $this->holds[$name] -= $amount;
        $this->owes[$id] -= $amount;
        $this->noteRows("step {$this->step}");

        return true;
    }

    protected function takeOffOne(): bool
    {
        $id = $this->one(array_map(static fn (array $of): int => $of['amount'], $this->stands));

        if ($id === null) {
            return false;
        }

        $this->takeOff(BillApplication::query()->findOrFail($id), $this->day);
        $this->giveBack($id);

        return true;
    }

    private function giveBack(int $id): void
    {
        ['source' => $source, 'bill' => $bill, 'amount' => $amount] = $this->stands[$id];
        $this->owes[$bill] += $amount;
        $this->holds[$source] += $amount;
        unset($this->stands[$id]);
    }

    protected function refund(): bool
    {
        $name = $this->one($this->holds);

        if ($name === null) {
            return false;
        }

        $form = fn (int $amount): array => $this->creditRefundForm([[$this->sources[$name], $amount]], ['refund_date' => $this->day]);
        $this->notOneCentMore('refund_over_credit', fn () => $this->refundCredit($form($this->holds[$name] + 1), "more {$this->step}"));
        $amount = $this->random->getInt(1, $this->holds[$name]);
        $refund = $this->refundCredit($form($amount), "step {$this->step}");
        $this->holds[$name] -= $amount;
        $this->draws[$refund->id] = [$name => $amount];

        return true;
    }

    protected function voidOne(): bool
    {
        $kinds = [
            fn (): bool => $this->voidABill(),
            fn (): bool => $this->voidASource(),
            fn (): bool => $this->voidARefund(),
        ];

        return $kinds[$this->random->getInt(0, 2)]();
    }

    private function voidABill(): bool
    {
        if ($this->owes === []) {
            return false;
        }

        $id = array_keys($this->owes)[$this->random->getInt(0, count($this->owes) - 1)];
        $bill = VendorBill::query()->findOrFail($id);

        if (in_array($id, array_column($this->stands, 'bill'), true)) {
            $this->notOneCentMore('bill_has_applications', fn () => $this->voidIt($bill, $this->day));

            return false;
        }

        $this->voidIt($bill, $this->day);
        unset($this->owes[$id]);

        return true;
    }

    private function voidASource(): bool
    {
        if ($this->holds === []) {
            return false;
        }

        $name = array_keys($this->holds)[$this->random->getInt(0, count($this->holds) - 1)];

        if (array_filter($this->draws, static fn (array $drawn): bool => isset($drawn[$name])) !== []) {
            $this->notOneCentMore('credit_was_refunded', fn () => $this->voidIt($this->sources[$name], $this->day));

            return false;
        }

        $this->voidIt($this->sources[$name], $this->day);

        foreach ($this->stands as $id => $of) {
            if ($of['source'] === $name) {
                $this->giveBack($id);
            }
        }

        unset($this->holds[$name]);

        return true;
    }

    private function voidARefund(): bool
    {
        if ($this->draws === []) {
            return false;
        }

        $id = array_keys($this->draws)[$this->random->getInt(0, count($this->draws) - 1)];
        $this->voidIt(VendorCreditRefund::query()->findOrFail($id), $this->day);

        foreach ($this->draws[$id] as $name => $amount) {
            $this->holds[$name] += $amount;
        }

        unset($this->draws[$id]);

        return true;
    }
}
