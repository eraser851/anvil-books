<?php

namespace App\Http\Banking;

use App\Bills\BillSettlements;
use App\Http\Bills\SettlementQuestion;
use App\Http\Books\Figures;
use App\Http\Expenses\ExpenseWords;
use App\Http\Sales\Settling;
use App\Ledger\Dates;
use App\Ledger\LineInput;
use App\Models\BankLine;
use App\Models\BillApplication;
use App\Models\BillPayment;
use App\Models\DocumentVoid;
use App\Models\LedgerAccount;
use App\Models\VendorBill;
use Illuminate\Support\Collection;

/**
 * What the pages of "The bank returned this payment" say of a payment of
 * bills, which comes back on a line of money in (the bills plan's section F).
 * They are those of a customer's payment (ReturnsController), said of what the
 * books paid: no deposit is in it, and its return is its void, one entry.
 */
final class ReturnedBillPayment
{
    /**
     * The payments of bills of the line's amount, from the line's account, that stand: the latest first.
     *
     * @return Collection<int, BillPayment>
     */
    public static function standing(BankLine $line, int $limit): Collection
    {
        return BillPayment::query()->with('contact')->where('amount_minor', $line->amount_minor)->where('account_id', $line->account_id)
            ->whereNotIn('id', DocumentVoid::query()->where('document_type', BillPayment::DOCUMENT_TYPE)->select('document_id'))
            ->orderByDesc('payment_date')->orderByDesc('id')->limit($limit)->get();
    }

    /** "Check 1210, paid November 3, 2027, for Bill 3 and Bill 4. On the statement reconciled through November 30, 2027." */
    public static function about(BillPayment $payment, BankLine $line): string
    {
        $paid = self::paid($payment);
        $through = self::through($payment);

        return implode(' ', array_filter([
            ExpenseWords::method($payment->method, $payment->reference).', paid '.Figures::words(Dates::plain((string) $payment->payment_date)).($paid === [] ? ', kept as credit' : ', for '.SettlementQuestion::all(array_map(static fn (int $bill): string => "Bill {$bill}", array_keys($paid)))).'.',
            $through === null ? null : 'On the statement reconciled through '.Figures::words($through).'.',
            BankPages::namesTheNumber($line, $payment->reference) ? 'The bank\'s words name the same number.' : null,
        ]));
    }

    /**
     * The question's page (invoicing.settle.confirm).
     *
     * @param  list<LineInput>  $void  the lines the void would post
     * @return array<string, mixed>
     */
    public static function question(BankLine $line, LedgerAccount $account, BillPayment $payment, int $attempt, array $void): array
    {
        [$name, $vendor] = [$payment->label(), $payment->contact->name];
        [$date, $amount, $paidOn] = [Figures::words(Dates::plain($line->line_date)), Settling::words($payment->amount_minor), Dates::plain((string) $payment->payment_date)];
        $paid = self::paid($payment);
        $owed = array_map(static fn (int $bill, int $minor): string => "Bill {$bill} by ".Settling::words($minor), array_keys($paid), $paid);
        $left = $payment->amount_minor - array_sum($paid);
        $through = self::through($payment);

        return [
            'title' => "Record that the bank returned {$name}?",
            'eyebrow' => 'Bank, '.BankPages::account($account),
            'facts' => [
                ['The bank\'s line', "{$date}, ".BankPages::words($line).', '.Settling::plain($line->amount_minor), null],
                ['Payment', "{$name}, {$vendor}, ".lcfirst(ExpenseWords::method($payment->method, $payment->reference)), null],
                ['Date paid', Figures::words($paidOn), $paidOn],
                ['Amount', $amount, null],
            ],
            'points' => array_values(array_filter([
                "{$name} is voided, dated {$date}.".($owed === [] ? '' : ' What it paid is owed again: '.implode(', ', $owed).'.').($left === 0 ? '' : " Its credit with {$vendor}, ".Settling::words($left).', is gone.'),
                BankPages::account($account).(BankPages::isCard($account) ? " owes {$amount} less" : " goes up by {$amount}")." on {$date}, and that is matched to the bank's line in the same step.",
                $through === null ? null : 'The statement reconciled through '.Figures::words($through).' stays finished and stays true: the payment did leave the bank.',
                'A fee the bank took for it is another line, and an expense.',
                'It is recorded once and is final.',
            ])),
            'posts' => array_map(static fn (LineInput $post): array => Settling::line((int) $post->account, $post->contactId, $post->amountMinor), $void),
            'postsTitle' => 'One entry: the void',
            'postsNote' => 'The payment went straight out of '.BankPages::account($account).', so its void puts it back there.',
            'action' => route('bank.returned.store', $line),
            'hidden' => ['payment' => (string) $payment->id, 'attempt' => (string) $attempt],
            'button' => 'Record the return',
            'back' => 'Choose another payment',
        ];
    }

    /** @return list<string> the news on its page once it is recorded */
    public static function done(BillPayment $payment, string $date): array
    {
        $bills = VendorBill::query()->whereIn('id', BillApplication::query()->where('from_type', BillApplication::FROM_PAYMENT)->where('from_id', $payment->id)->select('vendor_bill_id'))->orderBy('id')->get()
            ->map(static fn (VendorBill $bill): string => $bill->label())->all();

        return array_values(array_filter([
            "{$payment->label()} is void from {$date}.",
            $bills === [] ? null : SettlementQuestion::all($bills).(count($bills) === 1 ? ' is' : ' are').' owed again.',
            'If the bank took a fee for it, that is another line, still to match.',
        ]));
    }

    /** @return array<int, int> bill id => what the payment pays of it now */
    private static function paid(BillPayment $payment): array
    {
        $by = [];

        foreach (app(BillSettlements::class)->applicationsFrom($payment) as $application) {
            $by[$application->vendor_bill_id] = ($by[$application->vendor_bill_id] ?? 0) + $application->amount_minor;
        }

        ksort($by);

        return array_filter($by);
    }

    /** The end of the finished statement the payment is on; or null. */
    private static function through(BillPayment $payment): ?string
    {
        return app(AtTheBank::class)->of($payment->entry_id)[0]['through'] ?? null;
    }
}
