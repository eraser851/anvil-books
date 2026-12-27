<?php

namespace App\Bills;

use App\Ledger\Dates;
use App\Models\BillPayment;
use App\Models\CustomerRefund;
use App\Models\Expense;
use App\Models\LedgerAccount;
use Illuminate\Database\Eloquent\Builder;

/**
 * The numbers of the checks written from a bank account (the bills plan's
 * section H), read for the forms that pay bills. Nothing here is kept, takes a
 * lock or stops a payment: a suggested number is a proposal, and one used
 * already is a notice.
 *
 * A check from an account is any document that takes money out of it by the
 * method "check": an expense, a sales tax payment, a payment of bills, a
 * refund to a customer. A void one counts, since its paper is spent. What
 * brings money in is not one: a customer's check, a vendor's refund of an
 * expense or of a credit. A transfer has no method.
 *
 * THE SUGGESTED NUMBER is one more than the number of the check dated latest,
 * whatever kind it is; of several on that date, the largest. The date is the
 * one the check carries, not the day it was recorded. A reference that is not
 * all digits is passed over, as if its check were not there. With no check to
 * go by there is no suggestion.
 *
 * Numbers are compared and counted as digits, not as integers, so none is too
 * long, and one written with zeros in front keeps its width: 0099, then 0100.
 */
final class CheckNumbers
{
    private const METHOD = 'check';

    /** How many rows are read at a time while looking for the latest number. */
    private const AT_A_TIME = 100;

    /** @return bool whether a form with this method writes a check */
    public static function isCheck(?string $method): bool
    {
        return $method === self::METHOD;
    }

    /** The number to propose for the next check from an account, or null when no check there has one to go by. */
    public function suggest(int $accountId): ?string
    {
        $latest = null;
        $number = null;

        foreach (self::checks($accountId) as [$query, $date]) {
            foreach ($query->orderByDesc($date)->orderByDesc('id')->lazy(self::AT_A_TIME) as $check) {
                $on = Dates::plain((string) $check->getAttribute($date));

                if ($latest !== null && $on < $latest) {
                    break;
                }

                $of = (string) $check->getAttribute('reference');

                if (self::isNumber($of) && ($on !== $latest || self::compare($of, (string) $number) > 0)) {
                    [$latest, $number] = [$on, $of];
                }
            }
        }

        return $number === null ? null : self::after($number);
    }

    /** The number this many after another: 1208, and one after it 1209. */
    public static function after(string $number, int $by = 1): string
    {
        $digits = str_split($number);

        for ($place = count($digits) - 1, $carry = $by; $carry > 0; $place--) {
            $sum = $carry + (int) ($digits[$place] ?? 0);
            $digits[$place] = (string) ($sum % 10);
            $carry = intdiv($sum, 10);
        }

        ksort($digits);

        return implode('', $digits);
    }

    /**
     * That a check with this number was written from the account already, in a sentence, or null. It stops nothing: a
     * check recorded over two documents, or a number put right, is the person's to judge.
     *
     * @param  int|null  $besides  a voided payment that this form corrects: it is the same check
     */
    public function usedAlready(int $accountId, ?string $number, ?int $besides = null): ?string
    {
        $number = trim((string) $number);

        if ($number === '') {
            return null;
        }

        $digits = self::isNumber($number) ? self::bare($number) : null;
        $labels = [];

        foreach (self::checks($accountId) as [$query, $date]) {
            // "0123" is the check 123, so what ends in its digits is read and then compared.
            $query = $digits === null ? $query->where('reference', $number) : $query->where('reference', 'like', "%{$digits}");

            foreach ($query->orderBy('id')->get() as $check) {
                $of = trim((string) $check->getAttribute('reference'));
                $same = $digits === null ? $of === $number : self::isNumber($of) && self::bare($of) === $digits;

                if ($same && ! ($check instanceof BillPayment && $check->id === $besides)) {
                    $labels[] = self::label($check).', '.Dates::words(Dates::plain((string) $check->getAttribute($date)));
                }
            }
        }

        if ($labels === []) {
            return null;
        }

        $account = LedgerAccount::query()->findOrFail($accountId);

        return "Check {$number} is used on {$account->code} {$account->name} already: ".implode('; ', array_slice($labels, 0, 3)).(count($labels) > 3 ? '; and '.(count($labels) - 3).' more' : '').'.';
    }

    /** Whether two references are the same check number, zeros in front aside. */
    public static function same(?string $one, ?string $other): bool
    {
        [$one, $other] = [trim((string) $one), trim((string) $other)];

        return $one !== '' && (self::isNumber($one) && self::isNumber($other) ? self::compare($one, $other) === 0 : $one === $other);
    }

    /**
     * Every kind of document that writes a check from the account, those with a number.
     *
     * @return list<array{0: Builder<covariant Expense|BillPayment|CustomerRefund>, 1: string}> each with the column of its date
     */
    private static function checks(int $accountId): array
    {
        $written = static fn (Builder $query): Builder => $query->where('account_id', $accountId)->where('method', self::METHOD)->whereNotNull('reference');

        return [
            [$written(Expense::query()->whereIn('kind', [Expense::KIND_EXPENSE, Expense::KIND_SALES_TAX_PAYMENT])), 'expense_date'],
            [$written(BillPayment::query()), 'payment_date'],
            [$written(CustomerRefund::query()), 'refund_date'],
        ];
    }

    private static function label(Expense|BillPayment|CustomerRefund $check): string
    {
        return $check instanceof CustomerRefund ? "Refund {$check->id} to a customer" : $check->label();
    }

    private static function isNumber(string $reference): bool
    {
        return preg_match('/\A[0-9]+\z/', $reference) === 1;
    }

    private static function bare(string $number): string
    {
        return ltrim($number, '0') ?: '0';
    }

    /** Below zero, zero or above, as the first number is smaller, the same or larger. */
    private static function compare(string $one, string $other): int
    {
        [$one, $other] = [self::bare($one), self::bare($other)];

        // Not <=> on the two texts: PHP would read them as numbers, and round the long ones.
        return strlen($one) <=> strlen($other) ?: strcmp($one, $other);
    }
}
