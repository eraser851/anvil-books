<?php

namespace Tests\Feature\Bills;

use App\Bills\Bills;
use App\Bills\BillVoids;
use App\Ledger\LineInput;
use App\Ledger\Reasons;
use App\Ledger\Refusal;
use App\Ledger\Refused;
use App\Models\BillApplication;
use App\Models\LedgerAccount;
use App\Models\VendorBill;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\RecordsBills;
use Tests\TestCase;

/**
 * What the bill pages will ask the services before anything is written:
 * Bills::preview() and BillVoids::refusalsOn(). Each says what the write
 * itself then says or posts, and writes nothing.
 */
class BillPreviewTest extends TestCase
{
    use RecordsBills;
    use RunsOnEngines;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startBillBooks();
    }

    /**
     * @param  list<Refusal>  $refusals
     * @return list<array{0: string, 1: string, 2: int|null}>
     */
    private static function said(array $refusals): array
    {
        return array_map(static fn (Refusal $refusal): array => [$refusal->reason, $refusal->sentence, $refusal->line], $refusals);
    }

    public function test_a_preview_refuses_and_posts_exactly_what_recording_does(): void
    {
        $this->recordBill($this->billForm(['number' => 'K-1']), 'the first');
        $forms = [
            'one line' => $this->billForm(),
            'a split with a discount' => $this->billForm(['total_minor' => 12500, 'due_date' => '2027-07-01'], [['1500', 14000, 'A tool'], ['5010', -1500, 'A core']]),
            'today, when no date is given' => array_diff_key($this->billForm(), ['bill_date' => 0]),
            'the same number, ticked' => $this->billForm(['number' => 'k-1', 'another_bill' => '1']),
            'the same number' => $this->billForm(['number' => 'K-1']),
            'nothing' => [],
            'a date that is not one, and more' => $this->billForm(['bill_date' => 'soon', 'number' => 'K-1', 'total_minor' => 0]),
            'closed' => $this->billForm(['bill_date' => '2026-12-31']),
            'every line wrong' => $this->billForm([], [['2100', 0], [null, null, str_repeat('m', 256)], ['1010', 5000]]),
            'a copy of nothing' => $this->billForm(['copied_from_vendor_bill_id' => 77]),
            'a receipt of nothing' => $this->billForm(['keep_receipts' => [1]]),
        ];
        $codes = LedgerAccount::query()->pluck('code', 'id');
        $recorded = 0;

        foreach ($forms as $what => $form) {
            $before = $this->rowsWritten();
            $preview = app(Bills::class)->preview($form);
            $this->assertSame($before, $this->rowsWritten(), "{$what}: a preview writes nothing");

            try {
                $bill = $this->recordBill($form, $what);
            } catch (Refused $refused) {
                $this->assertSame(self::said($refused->refusals()), self::said($preview['refusals']), $what);
                $this->assertSame([[], []], [$preview['lines'], $preview['notices']], $what);

                continue;
            }

            $this->assertSame([], $preview['refusals'], $what);
            $this->assertSame($bill->due_date, $preview['due_date'], $what);
            $this->assertSame($this->postedLines((int) $bill->entry_id), array_map(static fn (LineInput $line): array => [(string) $codes[$line->account], $line->amountMinor, $line->contactId, $line->memo], $preview['lines']), $what);
            $recorded++;
        }

        $this->assertSame(4, $recorded);
    }

    public function test_it_gives_the_due_date_the_bill_with_the_number_and_what_to_know(): void
    {
        $first = $this->recordBill($this->billForm(['number' => 'K-30418']), 'first');
        $bills = app(Bills::class);

        // Refused, the form still fills its due date and labels its tick.
        $again = $bills->preview($this->billForm(['number' => 'K-30418']));
        $this->assertSame([[Reasons::DUPLICATE_BILL_NUMBER], '2027-06-09', $first->id, []], [array_column($again['refusals'], 'reason'), $again['due_date'], $again['same_number']?->id, $again['notices']]);
        $ticked = $bills->preview($this->billForm(['number' => 'K-30418', 'another_bill' => true]));
        $this->assertSame([$first->id, ['Bill 1 from Keyline Parts Supply has the number K-30418 too: this is recorded as another bill.']], [$ticked['same_number']?->id, $ticked['notices']]);

        $noDate = $bills->preview($this->billForm(['bill_date' => 'soon']));
        $this->assertSame([null, null, []], [$noDate['due_date'], $noDate['same_number'], $noDate['notices']]);
        $this->assertSame(['Tamarack Lodge is marked a vendor when it is recorded.'], $bills->preview($this->billForm(['contact_id' => $this->customerOnly()->id]))['notices']);

        $made = app(BillVoids::class)->voidAndCopy($first, null, 'The wrong amount', md5('void'));
        $this->assertSame(['It is kept as the copy of Bill 1, which is void.'], $bills->preview($made->form)['notices'], 'a void bill\'s number is free');
    }

    public function test_what_a_void_would_be_refused_for_is_said_before_it(): void
    {
        $bill = $this->recordBill($this->billForm(), 'form');
        $voids = app(BillVoids::class);
        $before = $this->rowsWritten();
        $this->assertSame([], $voids->refusalsOn($bill, '2027-05-10'));
        $this->assertSame([], $voids->refusalsOn($bill, '2027-05-10', 'Entered twice'));
        $this->assertSame($before, $this->rowsWritten());

        $applied = $this->applied($bill, BillApplication::FROM_PAYMENT, 1, 1000, '2027-05-10');
        $cases = [['2027-05-09', ' '], ['2026-12-31', str_repeat('x', 501)], ['2027-05-10', 'Entered twice']];

        foreach ([$bill, $this->carryInABill()] as $of) {
            foreach ($cases as [$date, $reason]) {
                $said = self::said($voids->refusalsOn($of, $date, $reason));
                $refused = $this->assertRefusedFor(array_column($said, 0), fn () => $this->voidBill($of, $date, $reason), "{$of->label()} {$date}");
                $this->assertSame($said, self::said($refused->refusals()));
            }
        }

        $this->applied($bill, BillApplication::FROM_PAYMENT, 1, -1000, '2027-05-10', $applied);
        $this->voidBill($bill);
        $this->assertSame([Reasons::ALREADY_VOID], array_column($voids->refusalsOn(VendorBill::query()->findOrFail($bill->id), '2027-05-11'), 'reason'));
    }
}
