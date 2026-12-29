<?php

namespace App\Http\Sales;

use App\Estimates\EstimateDraftView;
use App\Http\Books\Problems;
use App\Ledger\Reasons;
use App\Ledger\Refusal;

/**
 * Where the estimate draft's page puts what refuses a save or an issue
 * (mockups/books-0.13: estimate-refused-good-until, estimate-refused-no-lines),
 * as DraftWords does for an invoice's. The refusals are EstimateDrafts' and
 * Estimates'; this class only chooses the field, and the words where the
 * sheets have their own.
 */
final class EstimateWords
{
    /**
     * Why saving was refused (nothing was saved). $rows maps the line a
     * refusal names to the row it was typed in.
     *
     * @param  list<Refusal>  $refusals
     * @param  array<int, int>  $rows  saved line => drawn row
     */
    public static function saving(array $refusals, array $rows, Problems $problems): void
    {
        foreach ($refusals as $refusal) {
            $field = match (true) {
                $refusal->line !== null => null,
                $refusal->reason === Reasons::UNKNOWN_CONTACT, $refusal->reason === Reasons::REPLACES_ANOTHER_CONTACTS => 'd-for',
                str_starts_with($refusal->sentence, 'The introduction') => 'd-intro',
                str_starts_with($refusal->sentence, 'The notes') => 'd-notes',
                str_starts_with($refusal->sentence, 'The terms') => 'd-terms',
                default => null,
            };

            match (true) {
                $refusal->reason === Reasons::UNKNOWN_CONTACT => $problems->add('The contact chosen is not in the contacts. Choose another.', $field),
                $field !== null => $problems->add($refusal->sentence, $field),
                default => DraftWords::saving([$refusal], $rows, $problems),
            };
        }
    }

    /**
     * Why the draft can't be issued now, from its view (its lines are drawn in
     * the order saved). $hasItems is whether its lines offer the items list.
     */
    public static function issuing(EstimateDraftView $view, bool $hasItems, Problems $problems): void
    {
        foreach ($view->refusals as $refusal) {
            if (DraftWords::ofALine($refusal, $problems)) {
                continue;
            }

            match ($refusal->reason) {
                Reasons::CUSTOMER_REQUIRED, Reasons::CUSTOMER_RETIRED, Reasons::REPLACES_ANOTHER_CONTACTS => $problems->add($refusal->sentence, 'd-for'),
                Reasons::DATE_REQUIRED => $problems->add($refusal->sentence, 'd-date'),
                Reasons::GOOD_UNTIL_BEFORE_DATE => $problems->add($refusal->sentence, 'd-good'),
                Reasons::NO_LINES => $problems->add($refusal->sentence, $hasItems ? 'd1-item' : 'd1-desc', $hasItems ? 'Choose an item or type the line.' : 'Type the line.', null, 1),
                Reasons::NO_TAX_RATE => DraftWords::noRate($view->lines, $view->estimateDate, $problems),
                Reasons::TOTAL_NOT_ABOVE_ZERO => DraftWords::notAboveZero($view->lines, $view->figures->totalMinor, 'An estimate', $problems),
                default => $problems->add($refusal->sentence),
            };
        }
    }
}
