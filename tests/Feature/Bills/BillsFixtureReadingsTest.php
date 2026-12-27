<?php

namespace Tests\Feature\Bills;

use App\Bills\BillPaymentReading;
use App\Bills\CreditRefundReading;
use App\Bills\VendorCreditReading;
use App\Ledger\Reasons;
use App\Ledger\Refusal;
use App\Models\BillPayment;
use App\Models\VendorCredit;
use App\Models\VendorCreditRefund;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\ReplaysLarkspurBills;
use Tests\TestCase;

/**
 * Every payment of bills, every vendor's credit and the one refund of the
 * bills fixture (tests/Support/LarkspurBills), each read whole on November 30,
 * 2027 (BillPaymentReading, VendorCreditReading, CreditRefundReading) after
 * the whole of it is replayed: what expected.json says of each, and what can
 * be done with it, which is not in the fixture and is written here.
 */
class BillsFixtureReadingsTest extends TestCase
{
    use ReplaysLarkspurBills;
    use RunsOnEngines;

    private const ON = '2027-11-30';

    /** @var array<string, mixed> expected.json */
    private array $said;

    public function test_each_payment_credit_and_refund_of_the_fixture_is_read_whole(): void
    {
        $this->replayLarkspurBills();
        $this->said = self::billsFixture('expected');

        foreach ($this->said['bill_payments'] as $want) {
            $page = app(BillPaymentReading::class)->on($this->replayedBillPayments[$want['key']], self::ON);
            $this->assertTheDocument($want, $page, $page['document']->payment_date, 'Bill payment');
            $this->assertSame([$want['account'], $want['method'], $want['reference'], $want['copied_from']], [$page['document']->account->code, $page['document']->method, $page['document']->reference, $page['copied_from']?->label()], $want['label']);
            $this->assertWhatBecameOf($want, $page, 'payment', $want['amount'], $want['kept_as_credit']);
        }

        foreach ($this->said['vendor_credits'] as $want) {
            $page = app(VendorCreditReading::class)->on($this->replayedVendorCredits[$want['key']], self::ON);
            $this->assertTheDocument($want, $page, $page['document']->credit_date, 'Vendor credit');
            $this->assertSame([$want['number'], $want['bill'], [], []], [$page['document']->number, $page['bill']?->label(), $page['receipts'], $page['copies']], $want['label']);
            $this->assertSame(array_map(static fn (array $line): array => [$line['account'], $line['amount'], $line['memo']], $want['lines']), array_map(static fn ($line): array => [$line->account->code, $line->amount_minor, $line->memo], $page['lines']));
            $this->assertWhatBecameOf($want, $page, 'credit', $want['total'], $want['bill'] === null ? $want['total'] : 0);
        }

        $this->assertThePaymentsActionsAndTheBank();
        $this->assertTheCreditsAndTheirRefund();
    }

    /** @param array<string, mixed> $want @param array<string, mixed> $page */
    private function assertTheDocument(array $want, array $page, mixed $date, string $kind): void
    {
        $this->assertSame([self::ON, $want['label'], $want['vendor'], $want['memo'], $want['entry']], [$page['on'], $page['document']->label(), $page['document']->contact->name, $page['document']->memo, $page['entry']?->number]);
        $this->assertSame($want[['Bill payment' => 'payment_date', 'Vendor credit' => 'credit_date', 'Credit refund' => 'refund_date'][$kind]], substr((string) $date, 0, 10));
        $this->assertSame($want['void'], $page['void'] === null ? null : ['id' => $page['void']['row']->id, 'date' => $page['void']['date'], 'entry' => $page['void']['entry']->number]);
    }

    /** @param array<string, mixed> $want @param array<string, mixed> $page */
    private function assertWhatBecameOf(array $want, array $page, string $type, int $amount, int $kept): void
    {
        $rows = array_values(array_filter($this->said['bill_applications'], static fn (array $row): bool => $row['from_document'] === $want['label'] && $row['from'] === $type));
        $released = array_column($rows, 'releases');
        $this->assertSame(
            array_map(static fn (array $row): array => [$row['id'], $row['bill'], $row['amount'], $row['date'], $row['reason'], $row['request_key'] === $want['request_key'], $row['releases'] === null && ! in_array($row['id'], $released, true)], $rows),
            array_map(static fn (array $row): array => [$row['application_id'], $row['bill']->label(), $row['amount']->minor(), $row['date'], $row['reason'], $row['own_form'], $row['stands']], $page['settled']),
            $want['label'],
        );
        $draws = array_values(array_filter($this->said['vendor_credit_draws'], static fn (array $draw): bool => $draw['from_document'] === $want['label']));
        $this->assertSame(array_map(static fn (array $draw): array => [$draw['refund'], $draw['amount'], true], $draws), array_map(static fn (array $row): array => [$row['document']->label(), $row['amount']->minor(), $row['stands']], $page['refunds']));
        $this->assertSame([$amount, $kept, array_sum(array_column($rows, 'amount')), array_sum(array_column($draws, 'amount')), $want['left_at_the_end']], array_values($page['figures']), $want['label']);
    }

    private function assertThePaymentsActionsAndTheBank(): void
    {
        $page = fn (int $id): array => app(BillPaymentReading::class)->on($id, self::ON);
        $this->assertSame(['check 1210', 'bank transfer', 'other'], [$page(4)['words'], $page(6)['words'], $page(8)['words']]);

        // 4 is all used: its first two rows were its own form's, the third a use of its rest on November 8.
        $this->assertSame([[true, true, false], ['2027-11-03', '2027-11-03', '2027-11-08']], [array_column($page(4)['settled'], 'own_form'), array_column($page(4)['settled'], 'date')]);
        $this->assertSame([[Reasons::APPLICATION_OVER_CREDIT], [Reasons::REFUND_OVER_CREDIT], []], $this->reasons($page(4)));
        // On the day before that use nothing could be taken from it either, and a void would come before the use.
        $this->assertSame([[Reasons::APPLICATION_OVER_CREDIT], [Reasons::REFUND_OVER_CREDIT], [Reasons::VOID_BEFORE_APPLICATION]], $this->reasons(app(BillPaymentReading::class)->on(4, '2027-11-07')));
        $this->assertSame(3815, app(BillPaymentReading::class)->on(4, '2027-11-07')['figures']['left_minor']);

        // 6 is void, and 7 is its copy.
        $this->assertSame(['Paid from checking, not savings.', [7]], [$page(6)['void']['reason'], array_map(static fn (BillPayment $copy): int => $copy->id, $page(6)['copies'])]);
        $this->assertSame([[Reasons::APPLICATION_OVER_CREDIT], [Reasons::REFUND_OVER_CREDIT], [Reasons::ALREADY_VOID]], $this->reasons($page(6)));
        $this->assertSame([[], []], [$page(7)['copies'], $this->reasons($page(7))[2]]);

        // 8 was recorded from the bank's line of November 22, which holds it.
        $match = $this->said['bank']['matches'][0];
        $this->assertSame([[$match['id'], ['2027-11-22'], null]], array_map(static fn (array $row): array => [$row['match']->id, $row['dates'], $row['reconciled_through']], $page(8)['bank']['matches']));
        $this->assertSame('This is matched to the bank\'s line of November 22, 2027. Take the match off first.', $page(8)['actions']['void']['refusals'][0]->sentence);
        $this->assertSame(array_fill(0, 7, []), array_map(static fn (int $id): array => $page($id)['bank']['matches'], range(1, 7)));
        $this->assertSame(8, BillPayment::query()->count());
    }

    private function assertTheCreditsAndTheirRefund(): void
    {
        $credit = fn (int $id): array => app(VendorCreditReading::class)->on($id, self::ON);
        $this->assertSame([[Reasons::APPLICATION_OVER_CREDIT], [Reasons::REFUND_OVER_CREDIT], []], $this->reasons($credit(1)));
        $this->assertSame([[Reasons::APPLICATION_OVER_CREDIT], [Reasons::REFUND_OVER_CREDIT], [Reasons::CREDIT_WAS_REFUNDED]], $this->reasons($credit(2)));
        $this->assertSame([3000, 0], [app(VendorCreditReading::class)->on(2, '2027-11-17')['figures']['left_minor'], count(app(VendorCreditReading::class)->on(2, '2027-11-17')['refunds'])]);

        $want = $this->said['vendor_credit_refunds'][0];
        $page = app(CreditRefundReading::class)->on($this->replayedCreditRefunds[$want['key']], self::ON);
        $this->assertTheDocument($want, $page, $page['document']->refund_date, 'Credit refund');
        $this->assertSame([$want['account'], $want['amount'], 'bank transfer', []], [$page['document']->account->code, $page['document']->amount_minor, $page['words'], $page['bank']['matches']]);
        $this->assertSame([['credit', 2, 'Vendor credit 2', '2027-11-15', 3000]], array_map(static fn (array $row): array => [$row['from_type'], $row['from_id'], $row['label'], $row['date'], $row['amount']->minor()], $page['draws']));
        $this->assertSame([[]], $this->reasons($page));
        $this->assertSame([2, 1], [VendorCredit::query()->count(), VendorCreditRefund::query()->count()]);
    }

    /** @param array<string, mixed> $page @return list<list<string>> each action's reasons, none when it is allowed */
    private function reasons(array $page): array
    {
        return array_values(array_map(static fn (array $action): array => array_map(static fn (Refusal $refusal): string => $refusal->reason, $action['refusals']), $page['actions']));
    }
}
