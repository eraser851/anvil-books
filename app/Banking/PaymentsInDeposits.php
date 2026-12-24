<?php

namespace App\Banking;

use App\Invoicing\DocumentVoids;
use App\Ledger\Dates;
use App\Ledger\Reasons;
use App\Ledger\Refusal;
use App\Ledger\VoidCheck;
use App\Models\Deposit;
use App\Models\DepositLine;
use App\Models\DocumentVoid;
use Illuminate\Database\Eloquent\Builder;

/**
 * What a deposit asks of the void of a payment it holds (the bank import
 * plan's section G), one of the rules in App\Ledger\VoidChecks:
 *
 *  - while the deposit stands, the payment is not voided: its money left
 *    undeposited funds with the deposit, so the void would leave that account
 *    below nothing. Void the deposit first (payment_in_deposit);
 *  - once every deposit that held it is void, the payment's void is dated on
 *    or after the last of their voids, since until that day the money was in
 *    the bank by the books (void_before_deposit_void).
 *
 * A payment the bank returned is voided while its deposit stands: the void and
 * the "return" beside it are one act (ruling R16). ReturnedPayments writes
 * both, and while it does, the first rule lets that one payment pass; the
 * second does not, and nothing else can ask for the pass.
 *
 * Under the void's locks its two reads ask for shared locks (VoidCheck says
 * why), of the deposit's lines and of its void, and never of the deposit's own
 * row, which a void of the deposit holds while it waits for the ledger this
 * void has: each would wait for the other. A line that names a payment is
 * always a deposit's own, never a return's (R14), so its kind is not asked.
 */
final class PaymentsInDeposits implements VoidCheck
{
    public function check(string $documentType, int $documentId, string $date, bool $locked): array
    {
        if ($documentType !== DocumentVoids::CUSTOMER_PAYMENT) {
            return [];
        }

        [$standing, $lastVoid] = self::holding($documentId, $locked);
        $refusals = [];

        if ($standing !== null && ! ReturnedPayments::isReturning($documentId)) {
            $refusals[] = Refusal::of(Reasons::PAYMENT_IN_DEPOSIT, "Payment {$documentId} is in deposit {$standing}, which stands. Void the deposit first, then void the payment.");
        }

        if ($lastVoid !== null && $date < $lastVoid) {
            $refusals[] = Refusal::of(Reasons::VOID_BEFORE_DEPOSIT_VOID, sprintf('A deposit that held payment %d was voided on %s. Date the void on or after that.', $documentId, Dates::words($lastVoid)));
        }

        return $refusals;
    }

    /**
     * The deposit that holds a payment and stands, and the latest date a
     * deposit that held it was voided on.
     *
     * @return array{0: int|null, 1: string|null}
     */
    public static function holding(int $paymentId, bool $locked): array
    {
        $deposits = DepositLine::query()->where('customer_payment_id', $paymentId)->orderBy('id')
            ->when($locked, static fn (Builder $query) => $query->sharedLock())
            ->pluck('deposit_id')->map(static fn (mixed $id): int => (int) $id)->unique()->values()->all();

        if ($deposits === []) {
            return [null, null];
        }

        $voids = DocumentVoid::query()->where('document_type', Deposit::DOCUMENT_TYPE)->whereIn('document_id', $deposits)->orderBy('id')
            ->when($locked, static fn (Builder $query) => $query->sharedLock())
            ->get(['document_id', 'void_date']);
        $standing = array_values(array_diff($deposits, $voids->pluck('document_id')->all()));
        $dates = $voids->map(static fn (DocumentVoid $void): string => Dates::plain((string) $void->void_date))->all();

        return [$standing[0] ?? null, $dates === [] ? null : max($dates)];
    }
}
