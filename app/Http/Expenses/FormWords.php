<?php

namespace App\Http\Expenses;

use App\Models\Expense;

/**
 * The words the one form view (expenses/form.blade.php) says for an expense
 * (mockups/books-0.8, BM132 to BM143) and for a vendor refund, the same form
 * turned around (BM164, BM165).
 */
final class FormWords
{
    /** @return array{title: string, lead: string, refused: string, lock: string, form: string, account: string, vendor_help: string, no_vendor: string, lines: string, caption: string, amount: string, button: string, store: string} */
    public static function for(string $kind): array
    {
        return $kind === Expense::KIND_VENDOR_REFUND ? [
            'title' => 'Record a refund',
            'lead' => 'Money a vendor pays back into a bank or card account. Its lines say what it lowers, usually the account the expense went to.',
            'refused' => 'The refund wasn\'t recorded.',
            'lock' => 'Refunds dated after it can be recorded.',
            'form' => 'Vendor refund',
            'account' => 'Paid into',
            'vendor_help' => 'Required on a refund. Choose one, then Update totals, to list its expenses below.',
            'no_vendor' => 'Choose a vendor',
            'lines' => 'What it lowers',
            'caption' => 'The lines: what the refund lowers',
            'amount' => 'Refund',
            'button' => 'Record the refund',
            'store' => 'expenses.refunds.store',
        ] : [
            'title' => 'New expense',
            'lead' => 'A payment out of a bank or card account. Split it across several accounts when one payment covers several things; the lines must add up to the payment exactly.',
            'refused' => 'The expense wasn\'t recorded.',
            'lock' => 'Expenses dated after it can be recorded.',
            'form' => 'Expense',
            'account' => 'Paid from',
            'vendor_help' => 'Optional: a bank fee or an owner\'s draw has none. Choosing one fills line 1 with its default account.',
            'no_vendor' => 'No vendor',
            'lines' => 'Where it goes',
            'caption' => 'The lines: where the payment goes',
            'amount' => 'Payment',
            'button' => 'Record the expense',
            'store' => 'expenses.store',
        ];
    }
}
