<?php

namespace App\Ledger;

/**
 * The extra rules a void of a document keeps to: one list for every service
 * that writes the table voids (the expenses plan's section G, and the bank
 * import plan's framework ask 2). App\Invoicing\DocumentVoids asks it for an
 * invoice, a credit note, a customer payment, a customer refund and a
 * write-off; App\Expenses\ExpenseVoids for an expense (of any kind) and a
 * transfer; App\Banking\Deposits for a deposit; App\Bills\BillVoids for a bill,
 * a bill payment, a vendor credit and a refund of one. Each names its own document
 * type, and none knows the rules by name.
 *
 * A rule is registered from a service provider (one instance of this lives in
 * the container). There are two: a payment in a deposit that stands
 * (App\Banking\PaymentsInDeposits), and an entry the bank has, which the
 * posting asks as well (App\Banking\EntriesAtTheBank).
 */
final class VoidChecks
{
    /** @var list<VoidCheck> */
    private array $checks = [];

    public function register(VoidCheck $check): void
    {
        $this->checks[] = $check;
    }

    /**
     * @param  bool  $locked  whether the void holds its locks (VoidCheck::check() says what for)
     * @return list<Refusal> every refusal any check gives
     */
    public function run(string $documentType, int $documentId, string $date, bool $locked): array
    {
        $refusals = [];

        foreach ($this->checks as $check) {
            array_push($refusals, ...$check->check($documentType, $documentId, $date, $locked));
        }

        return $refusals;
    }
}
