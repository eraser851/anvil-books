<?php

namespace App\Ledger;

/**
 * One more reason a void of a document may be refused, asked by whatever
 * service voids it with its own rules, under the same locks (see VoidChecks).
 */
interface VoidCheck
{
    /**
     * @param  string  $documentType  as voids.document_type, named by the service that voids it: "customer_payment", "expense", "deposit"
     * @param  string  $date  the void's date
     * @param  bool  $locked  true from the void itself, which holds its locks and the ledger's: the rows that decide are
     *                        then read with a shared lock. A void may have read something plainly before it waited for the
     *                        ledger (a payment's does), and on MySQL every plain read after that shows the rows as they
     *                        were then; a locking one shows the newest. False from a page that only asks, which locks nothing.
     * @return list<Refusal>
     */
    public function check(string $documentType, int $documentId, string $date, bool $locked): array;
}
