<?php

namespace App\Bills;

use App\Models\DocumentVoid;

/**
 * What "Void and copy" of a bill, a payment of bills or a vendor's credit
 * gives: the void, and the document's form filled from the voided one. Nothing
 * of the copy is recorded until the form is.
 */
final readonly class VoidedAndCopied
{
    /** @param  array<string, mixed>  $form  the fields Bills::record(), BillPayments::record() or VendorCredits::record() takes */
    public function __construct(
        public DocumentVoid $void,
        public array $form,
    ) {}
}
