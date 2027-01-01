<?php

namespace App\History;

use Anvil\Platform\BusinessDetailsWereChanged;

/**
 * The history's line for the business's details changed in Settings › Branding: one for
 * each save that changed something, with only what changed. The platform says so inside
 * the save, so the line and the details are kept together or not at all.
 */
final class BusinessLines
{
    public static function changed(BusinessDetailsWereChanged $event): void
    {
        History::record(Action::BUSINESS_DETAILS_CHANGED, Action::SUBJECT_BUSINESS, null, $event->before, $event->after);
    }
}
