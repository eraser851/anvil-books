<?php

namespace App\Banking;

/** Where a money line stands against its account's bank start (BankStartReading::at()). */
enum LineAtStart
{
    /** In the books by the start, dated by its date and not ticked: the bank had it. It is never matched, and its entry is not reversed while the start stands (R12, R19). */
    case Settled;

    /** Ticked as outstanding: it is matched as the start's item, never by its own name (R12). */
    case StartItem;

    /** Dated after the start, or posted after it was given: the bank has it or has not, and a match says which. */
    case Open;
}
