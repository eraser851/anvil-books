<?php

namespace App\Http\Banking;

use App\Banking\RecordAs;

/**
 * What the pages call each thing a bank line can be recorded as, and what
 * they say of it (mockups/books-0.9: bank-no-suggestion and record-*).
 */
final class RecordWords
{
    /** Whether the kind has its page: the two of vendor bills have none until bills have theirs. */
    public static function hasPage(RecordAs $kind): bool
    {
        return ! in_array($kind, [RecordAs::BillPayment, RecordAs::VendorCreditRefund], true);
    }

    /** @return list<RecordAs> the kinds that fit a line of this amount, in the order they are offered */
    public static function offered(int $minor): array
    {
        $order = $minor < 0
            ? [RecordAs::Expense, RecordAs::Transfer, RecordAs::SalesTaxPayment, RecordAs::CustomerRefund]
            : [RecordAs::CustomerPayment, RecordAs::Deposit, RecordAs::VendorRefund, RecordAs::Transfer];

        return array_values(array_filter($order, static fn (RecordAs $kind): bool => $kind->fits($minor)));
    }

    /** "Expense", "Sales tax payment" */
    public static function name(RecordAs $kind): string
    {
        return match ($kind) {
            RecordAs::Expense => 'Expense',
            RecordAs::VendorRefund => 'Vendor refund',
            RecordAs::Transfer => 'Transfer',
            RecordAs::SalesTaxPayment => 'Sales tax payment',
            RecordAs::CustomerPayment => 'Customer payment',
            RecordAs::CustomerRefund => 'Customer refund',
            RecordAs::Deposit => 'Deposit',
        };
    }

    /** "expense", "sales tax payment" */
    public static function noun(RecordAs $kind): string
    {
        return lcfirst(self::name($kind));
    }

    /** What it is for, beside its name in "Record as". */
    public static function help(RecordAs $kind, int $minor): string
    {
        return match ($kind) {
            RecordAs::Expense => 'Something bought or paid for, a bank fee too',
            RecordAs::VendorRefund => 'Money a vendor paid back',
            RecordAs::Transfer => $minor < 0 ? 'To another of your own accounts, or paying the card' : 'From another of your own accounts',
            RecordAs::SalesTaxPayment => 'Tax you collected, paid over',
            RecordAs::CustomerPayment => 'One customer\'s payment, on their invoices',
            RecordAs::CustomerRefund => 'A customer\'s credit, paid back',
            RecordAs::Deposit => 'Payments paid in together, interest, the owner\'s money',
        };
    }

    /** The form's first sentence. */
    public static function lead(RecordAs $kind): string
    {
        return match ($kind) {
            RecordAs::Expense => 'The expense form, filled in from the bank\'s line.',
            RecordAs::VendorRefund => 'Money a vendor paid back, filled in from the bank\'s line.',
            RecordAs::Transfer => 'Money moved between two of your own accounts, filled in from the bank\'s line.',
            RecordAs::SalesTaxPayment => 'Sales tax you collected, paid over, filled in from the bank\'s line.',
            RecordAs::CustomerPayment => 'One customer\'s payment and the invoices it pays, filled in from the bank\'s line.',
            RecordAs::CustomerRefund => 'A customer\'s credit paid back to them, filled in from the bank\'s line.',
            RecordAs::Deposit => 'Payments paid in together, or other money that came in, filled in from the bank\'s line.',
        };
    }

    /** What the line's own account is to it. */
    public static function side(RecordAs $kind, int $minor): string
    {
        return match ($kind) {
            RecordAs::Expense, RecordAs::SalesTaxPayment, RecordAs::CustomerRefund => 'Paid from',
            RecordAs::VendorRefund => 'Paid into',
            RecordAs::Transfer => $minor < 0 ? 'From' : 'To',
            RecordAs::CustomerPayment, RecordAs::Deposit => 'Into',
        };
    }

    /** "an expense", "a vendor refund" */
    public static function a(RecordAs $kind): string
    {
        return ($kind === RecordAs::Expense ? 'an ' : 'a ').self::noun($kind);
    }
}
