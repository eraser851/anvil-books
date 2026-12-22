<?php

namespace App\Expenses;

use App\Models\DocumentVoid;

/**
 * What "Void and copy" gives: the void, and the expense form filled from the
 * voided expense. Nothing of the copy is recorded until the form is.
 */
final readonly class VoidedAndCopied
{
    /** @param  array<string, mixed>  $form  the fields Expenses::record() takes */
    public function __construct(
        public DocumentVoid $void,
        public array $form,
    ) {}
}
