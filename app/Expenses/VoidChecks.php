<?php

namespace App\Expenses;

use App\Ledger\Refusal;

/**
 * The extra rules a void of an expense, a vendor refund, a sales tax payment
 * or a transfer keeps to (the expenses plan's section G). There are none yet:
 * a later version registers its own from its service provider (one instance
 * lives in the container), such as a document matched to a reconciled bank
 * statement, and ExpenseVoids asks each without knowing it by name.
 */
final class VoidChecks
{
    /** @var list<VoidCheck> */
    private array $checks = [];

    public function register(VoidCheck $check): void
    {
        $this->checks[] = $check;
    }

    /** @return list<Refusal> every refusal any check gives */
    public function run(string $documentType, int $documentId, string $date): array
    {
        $refusals = [];

        foreach ($this->checks as $check) {
            array_push($refusals, ...$check->check($documentType, $documentId, $date));
        }

        return $refusals;
    }
}
