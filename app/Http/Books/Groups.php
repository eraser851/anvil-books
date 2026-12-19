<?php

namespace App\Http\Books;

use App\Ledger\Chart;

/**
 * The balance sheet's group headings, one per subtype, as the mockups write
 * them (mockups/books-0.6, balance-sheet): "Receivables", "Fixed assets",
 * "Long-term liabilities". A subtype not named here is headed by its label.
 */
final class Groups
{
    private const HEADINGS = [
        'receivable' => 'Receivables',
        'other_current_asset' => 'Other current assets',
        'fixed_asset' => 'Fixed assets',
        'other_asset' => 'Other assets',
        'payable' => 'Payables',
        'other_current_liability' => 'Other current liabilities',
        'long_term_liability' => 'Long-term liabilities',
    ];

    public static function label(string $subtype): string
    {
        return self::HEADINGS[$subtype] ?? Chart::SUBTYPE_LABELS[$subtype] ?? $subtype;
    }
}
