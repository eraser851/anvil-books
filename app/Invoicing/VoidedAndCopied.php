<?php

namespace App\Invoicing;

use App\Models\DocumentVoid;
use App\Models\InvoiceDraft;

/** What "Void and copy to a new draft" made: the void, and the draft copied from the void invoice. */
final readonly class VoidedAndCopied
{
    public function __construct(
        public DocumentVoid $void,
        public InvoiceDraft $draft,
    ) {}
}
