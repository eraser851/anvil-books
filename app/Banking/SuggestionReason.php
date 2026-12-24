<?php

namespace App\Banking;

/** Why an answer is suggested, for the page to say (the bank import plan's section E). */
enum SuggestionReason: string
{
    /** One line to one: the same amount, within 7 days. */
    case Amount = 'amount';

    /** One line to one: the same amount and check number, within 180 days. */
    case CheckNumber = 'check_number';

    /** Every payment a customer made on one day adds up to the bank's line. */
    case DayPayments = 'day_payments';

    /** Two to four lines on one side add up to one on the other, and no others do. */
    case Group = 'group';

    /** Two bank lines alike and two in the books alike: both to both, since either pairing is as true. */
    case Alike = 'alike';
}
