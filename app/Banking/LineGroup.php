<?php

namespace App\Banking;

/**
 * What a line of a statement file is to the account it is given for (the bank
 * import plan's section D). The cases are in the order a line is tried
 * against them, so a line that fits two is in the first (R4).
 */
enum LineGroup: string
{
    /** The account holds it already. "Import anyway" brings it in. */
    case AlreadyHere = 'already_here';

    /** Dated on or before the bank start: the start's balance holds it. */
    case BeforeStart = 'before_the_start';

    /** Dated inside a finished statement, which nothing may change. */
    case Reconciled = 'in_a_reconciled_statement';

    /** Not here, but a line of the same date and amount is, from the other kind of file or with other words. A line here that the file has itself is no such line. Not ticked. */
    case LooksAlike = 'looks_alike';

    case New = 'new';
}
