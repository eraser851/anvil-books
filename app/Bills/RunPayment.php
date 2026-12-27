<?php

namespace App\Bills;

use App\Ledger\Refused;
use App\Models\BillPayment;

/** What became of one vendor's payment of a payment run (BillPaymentRuns): the payment, or why it was refused. */
final readonly class RunPayment
{
    public function __construct(
        public int $contactId,
        public string $vendor,
        public ?BillPayment $payment,
        public ?Refused $refused = null,
    ) {}
}
