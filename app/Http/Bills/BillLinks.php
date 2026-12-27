<?php

namespace App\Http\Bills;

use App\Bills\BillSources;
use App\Models\BillApplication;
use App\Models\BillPayment;
use App\Models\VendorBill;
use App\Models\VendorCredit;
use App\Models\VendorCreditRefund;
use Illuminate\Support\HtmlString;

/** Where the pages of bills, their payments, vendor credits and refunds of them are, for every place that names one. */
final class BillLinks
{
    private const NAMES = ['Bill payment' => BillPayment::class, 'Vendor credit' => VendorCredit::class, 'Credit refund' => VendorCreditRefund::class, 'Bill' => VendorBill::class];

    public static function to(VendorBill|BillPayment|VendorCredit|VendorCreditRefund $document): string
    {
        return route(BillSources::PAGES[$document::class], $document);
    }

    /** Where what was put on a bill, or paid back, came from: a payment or a credit. */
    public static function source(string $fromType, int $fromId): string
    {
        return route(BillSources::PAGES[$fromType === BillApplication::FROM_PAYMENT ? BillPayment::class : VendorCredit::class], $fromId);
    }

    /** A service's sentence with each document it names ("Bill payment 2 ($50.00) is applied to Bill 3.") a link to its page. */
    public static function in(string $sentence): HtmlString
    {
        return new HtmlString((string) preg_replace_callback(
            '/\b('.implode('|', array_keys(self::NAMES)).') (\d+)\b/',
            static fn (array $found): string => '<a class="entry-no" href="'.e(route(BillSources::PAGES[self::NAMES[$found[1]]], (int) $found[2])).'">'.$found[0].'</a>',
            e($sentence),
        ));
    }
}
