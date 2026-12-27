<?php

namespace App\Bills;

use App\Models\DocumentVoid;

/**
 * What "Void and copy" of a bill gives: the void, and the bill's form filled
 * from the voided bill. Nothing of the copy is recorded until the form is.
 */
final readonly class VoidedAndCopied
{
    /** @param  array<string, mixed>  $form  the fields Bills::record() takes */
    public function __construct(
        public DocumentVoid $void,
        public array $form,
    ) {}
}
