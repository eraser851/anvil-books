<?php

namespace App\Expenses;

use App\Ledger\Refusal;

/**
 * One more reason a void of an expenses document may be refused, asked by
 * ExpenseVoids with its own rules, under the same locks (see VoidChecks).
 */
interface VoidCheck
{
    /**
     * @param  string  $documentType  "expense" or "transfer", as voids.document_type
     * @param  string  $date  the void's date
     * @return list<Refusal>
     */
    public function check(string $documentType, int $documentId, string $date): array;
}
