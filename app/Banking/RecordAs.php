<?php

namespace App\Banking;

/**
 * The seven things a bank line can be recorded as (the bank import plan's
 * section E, "Record as"). The value is the kind's word in the request key.
 */
enum RecordAs: string
{
    case Expense = 'expense';
    case VendorRefund = 'vendor_refund';
    case Transfer = 'transfer';
    case SalesTaxPayment = 'sales_tax_payment';
    case CustomerPayment = 'customer_payment';
    case CustomerRefund = 'customer_refund';
    case Deposit = 'deposit';

    /** Whether it can be recorded from a line of this amount: money out, money in, or for a transfer either. */
    public function fits(int $amountMinor): bool
    {
        return match ($this) {
            self::Expense, self::SalesTaxPayment, self::CustomerRefund => $amountMinor < 0,
            self::VendorRefund, self::CustomerPayment, self::Deposit => $amountMinor > 0,
            self::Transfer => $amountMinor !== 0,
        };
    }

    /** The field its form calls the date by. */
    public function dateField(): string
    {
        return match ($this) {
            self::Expense, self::VendorRefund, self::SalesTaxPayment => 'expense_date',
            self::Transfer => 'transfer_date',
            self::CustomerPayment => 'payment_date',
            self::CustomerRefund => 'refund_date',
            self::Deposit => 'deposit_date',
        };
    }

    /** "An expense", for a sentence. */
    public function name(): string
    {
        return match ($this) {
            self::Expense => 'An expense',
            self::VendorRefund => 'A vendor\'s refund',
            self::Transfer => 'A transfer',
            self::SalesTaxPayment => 'A sales tax payment',
            self::CustomerPayment => 'A customer\'s payment',
            self::CustomerRefund => 'A refund to a customer',
            self::Deposit => 'A deposit',
        };
    }
}
