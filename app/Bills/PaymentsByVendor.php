<?php

namespace App\Bills;

use Anvil\Core\Money;
use App\Csv\CsvWriter;
use App\Expenses\ExpenseFilter;
use App\Expenses\VendorReading;
use App\Models\BillApplication;
use App\Models\BillPayment;
use App\Models\Contact;
use App\Models\LedgerAccount;
use App\Models\VendorBill;

/**
 * The payments of bills between two dates (the bills plan's section G), both
 * included: what each vendor was paid on its bills, less what it paid back of
 * its credits; and the CSV of the payments with what each settled. Each counts
 * whole on its own day (BillMoney), a void one nothing. What a vendor was paid
 * in all, by expenses too, is App\Expenses\PaidToVendors'.
 */
final class PaymentsByVendor
{
    public const CSV_HEADER = ['Date', 'Payment', 'Vendor', 'Paid from', 'Method', 'Reference', 'Payment amount', 'Settles', 'Vendor\'s number', 'Amount settled', 'Memo', 'Void date'];

    /** What the CSV says a payment's rest settles. */
    public const LEFT = 'Left as a credit';

    /**
     * @return array{
     *     from: string, to: string,
     *     rows: list<array{contact_id: int|null, vendor: string|null, paid: Money, refunded: Money, net: Money}>,
     *     paid: Money, refunded: Money, net: Money,
     * } refunded as a plain amount; net is paid less it
     */
    public function between(string $from, string $to): array
    {
        $sums = [];

        foreach (BillMoney::totals(new ExpenseFilter($from, $to)) as $total) {
            $sums[$total['contact_id']] ??= ['paid' => Money::zero(), 'refunded' => Money::zero(), 'net' => Money::zero()];
            $of = &$sums[$total['contact_id']];
            $isPayment = $total['kind'] === BillPayment::DOCUMENT_TYPE;
            $of[$isPayment ? 'paid' : 'refunded'] = $of[$isPayment ? 'paid' : 'refunded']->plus($isPayment ? $total['amount'] : $total['amount']->negated());
            $of['net'] = $of['net']->plus($total['amount']);
            unset($of);
        }

        return [
            'from' => $from,
            'to' => $to,
            'rows' => array_map(static fn (array $vendor): array => $vendor + $sums[$vendor['contact_id'] ?? 0], VendorReading::named(array_keys($sums))),
            'paid' => Money::sum(array_column($sums, 'paid')),
            'refunded' => Money::sum(array_column($sums, 'refunded')),
            'net' => Money::sum(array_column($sums, 'net')),
        ];
    }

    /**
     * One row for every bill a payment settles as things stand now, and one for what is on no bill, oldest first. A
     * payment's amount is on its first row only, so each column adds up. A void payment settles nothing: it is one row
     * with its void's date, when void ones are asked for.
     * A date left out leaves nothing out.
     */
    public function csv(?string $from, ?string $to, bool $showVoids = false): string
    {
        $csv = new CsvWriter(self::CSV_HEADER);
        $payments = BillMoney::documents(new ExpenseFilter($from, $to, kind: BillPayment::DOCUMENT_TYPE, showVoids: $showVoids));
        $names = Contact::query()->pluck('name', 'id')->all();
        $accounts = LedgerAccount::query()->get(['id', 'code', 'name'])->keyBy('id');

        foreach (array_chunk($payments, 500) as $some) {
            $settled = [];

            foreach (BillApplication::query()->where('from_type', BillApplication::FROM_PAYMENT)->whereIn('from_id', array_column($some, 'id'))->orderBy('id')->get() as $row) {
                $settled[$row->from_id][$row->vendor_bill_id] = ($settled[$row->from_id][$row->vendor_bill_id] ?? 0) + $row->amount_minor;
            }

            $numbers = VendorBill::query()->whereIn('id', array_unique(array_merge(...array_map(array_keys(...), array_values($settled)))))->pluck('number', 'id')->all();

            foreach ($some as $payment) {
                $of = array_filter($settled[$payment['id']] ?? []);
                $rest = $payment['amount']->minor() - array_sum($of);
                $rows = array_map(static fn (int $bill, int $amount): array => [(new VendorBill(['id' => $bill]))->label(), $numbers[$bill], Money::ofMinor($amount)], array_keys($of), $of);

                if ($payment['void_date'] !== null) {
                    $rows = [[null, null, null]];
                } elseif ($rest !== 0) {
                    $rows[] = [self::LEFT, null, Money::ofMinor($rest)];
                }

                foreach ($rows as $index => [$settles, $number, $amount]) {
                    $csv->row([
                        $payment['date'], $payment['label'], $names[$payment['contact_id']], "{$accounts[$payment['account_id']]->code} {$accounts[$payment['account_id']]->name}", $payment['method'], $payment['reference'],
                        $index === 0 ? $payment['amount'] : null, $settles, $number, $amount, $payment['memo'], $payment['void_date'],
                    ]);
                }
            }
        }

        return $csv->contents();
    }
}
