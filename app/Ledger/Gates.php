<?php

namespace App\Ledger;

use Anvil\Platform\Support\Owner;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Gate;

/**
 * The books' named gates (the framework plan's F23), all owner-only today.
 * Nothing uses them yet: the routes and screens come later, and each will ask
 * its gate, so that when roles arrive an accountant's read-only access is
 * "view-books" alone and the rule changes here.
 */
final class Gates
{
    /** Each gate and what it allows. */
    public const GATES = [
        'view-books' => 'See the chart, the journal, the ledger and the reports.',
        'post-entries' => 'Post and reverse entries.',
        'manage-chart' => 'Add, change and retire accounts, and import a chart.',
        'close-books' => 'Close the books, close a year and reopen.',
        'manage-contacts' => 'Add and change customers and vendors.',
        // Invoicing (the invoicing plan's V19). Payments and write-offs get their own gates with their services.
        'manage-sales' => 'Change customers\' terms and exemptions, the items list, sales tax rates and the invoicing settings and numbering; write and issue invoices; record payments, apply and refund credit, issue credit notes, write off, and void.',
        // Expenses (the expenses plan's X22). Reading them is view-books.
        'record-expenses' => 'Record expenses, vendor refunds, sales tax payments, transfers and vendors\' bills, attach and remove receipts, and void; set the start date for bills and carry in what was owed before it.',
        // The bank's side (the bank import plan's T22). A document recorded from a bank line asks its own form's gate as well.
        'reconcile-bank' => 'Give and take off an account\'s bank start, import and take off bank lines, match them, keep bank rules, record deposits, and finish and undo statements.',
    ];

    public static function define(): void
    {
        foreach (array_keys(self::GATES) as $gate) {
            Gate::define($gate, static fn (Authenticatable $user): bool => Owner::is($user));
        }
    }
}
