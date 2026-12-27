<?php

namespace App\Invoicing;

use App\Models\BillPayment;
use App\Models\CreditNote;
use App\Models\CustomerPayment;
use App\Models\CustomerRefund;
use App\Models\Invoice;
use App\Models\VendorBill;
use App\Models\VendorCredit;
use App\Models\VendorCreditRefund;
use App\Models\WriteOff;

/**
 * The id a new document takes, chosen before its row is written: the rows are
 * insert-only, written once, whole, and the document's entry names the id.
 */
final class DocumentIds
{
    /**
     * The next id after the largest. Only for a writer that already holds the
     * ledger's writer lock and a lock every other writer of the table takes
     * before it chooses an id (the ledger's own, or the table's sequence), so
     * no two choose the same.
     *
     * A plain read, on purpose. A locking one asks MySQL and MariaDB for the
     * table's last row. A void of that document, or a payment, a credit or a
     * write-off of that invoice, locks the row first and then waits for the
     * ledger, which this writer has: each would wait for the other, and the
     * database would end one of them (App\Expenses\ExpenseWriter::nextId()
     * reads it plainly for the same reason).
     *
     * It sees every row committed before the locks were taken, since nothing
     * is read plainly in the transaction before them. Were a caller to break
     * that rule, the id could be one already used, which the posting and the
     * primary key both refuse.
     *
     * @param  class-string<Invoice|CreditNote|CustomerPayment|CustomerRefund|WriteOff|VendorBill|VendorCredit|BillPayment|VendorCreditRefund>  $model
     */
    public static function next(string $model): int
    {
        return (int) $model::query()->max('id') + 1;
    }
}
