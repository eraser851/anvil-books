<?php

namespace App\Http\Sales;

use App\Estimates\EstimateDraftView;
use App\Estimates\EstimateLineReading;
use App\Estimates\EstimateReading;
use App\Http\Books\Problems;
use App\Ledger\Reasons;
use App\Ledger\Refusal;
use Illuminate\Support\Str;

/**
 * Where the estimate draft's page puts what refuses a save or an issue
 * (mockups/books-0.13: estimate-refused-good-until, estimate-refused-no-lines),
 * as DraftWords does for an invoice's; and where the page that chooses lines
 * to invoice puts what refuses the copy (choose-lines-refused). The refusals
 * are EstimateDrafts', Estimates' and EstimateCopies'; this class only chooses
 * the field, and the words where the sheets have their own.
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

    /**
     * Why the lines chosen were not copied (no draft was made). A line that is
     * invoiced already is said at the line, and once at the tick that would
     * take it; what is about the estimate itself stands alone.
     *
     * @param  list<Refusal>  $refusals
     */
    public static function copying(array $refusals, EstimateReading $reading, Problems $problems): void
    {
        $taken = array_filter($refusals, static fn (Refusal $refusal): bool => $refusal->reason === Reasons::LINE_TAKEN);
        $names = collect($reading->lines)
            ->filter(static fn (EstimateLineReading $line): bool => in_array($line->line->line_no, array_map(static fn (Refusal $refusal): ?int => $refusal->line, $taken), true))
            ->map(static fn (EstimateLineReading $line): string => '"'.Str::limit($line->line->description, 100).'"')
            ->join(', ', ' and ');
        $tick = "Tick this to invoice {$names} a second time, or leave ".(count($taken) === 1 ? 'that line' : 'those lines').' out.';

        foreach ($refusals as $refusal) {
            match ($refusal->reason) {
                Reasons::LINE_TAKEN => $problems->add($refusal->sentence, 'ch-again', $tick, null, $refusal->line, "ch-{$refusal->line}"),
                Reasons::NO_LINES_CHOSEN => $problems->add($refusal->sentence, 'ch-lines', null, null, null, 'ch-'.$reading->lines[0]->line->line_no),
                default => $problems->add($refusal->sentence),
            };
        }
    }
}
