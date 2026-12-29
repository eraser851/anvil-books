<?php

namespace App\Http\Sales;

use Anvil\Core\Money;
use App\Http\Books\Problems;
use App\Invoicing\DraftView;
use App\Ledger\Dates;
use App\Ledger\Reasons;
use App\Ledger\Refusal;

/**
 * What the invoice draft page says when saving or issuing is refused, in the
 * words of the approved sheets (mockups/books-0.7: invoice-draft-closed,
 * invoice-draft-zero, invoice-draft-no-rate), each tied to its field: the
 * customer, the dates, the terms, or a line's description, quantity, price,
 * account or Taxable box. The refusals are InvoiceDrafts' and Invoices'; this
 * class only chooses the words and the field. An estimate's draft has the same
 * lines, so EstimateWords asks this class for theirs.
 */
final class DraftWords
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
            $row = $refusal->line === null ? null : ($rows[$refusal->line] ?? $refusal->line);
            $sentence = $row === null ? $refusal->sentence : str_replace("Line {$refusal->line}", "Line {$row}", $refusal->sentence);

            match ($refusal->reason) {
                Reasons::UNKNOWN_CONTACT => $problems->add('The customer chosen is not in the contacts. Choose another.', 'd-customer'),
                Reasons::TERMS_INVALID => $problems->add($sentence, 'd-terms'),
                Reasons::QUANTITY_INVALID => $problems->add($sentence, "d{$row}-qty", 'Give a number, such as 2 or 1.5.', null, $row),
                Reasons::PRICE_INVALID => $problems->add($sentence, "d{$row}-price", 'Less than $1,000,000,000.00 either way.', null, $row),
                Reasons::UNKNOWN_ACCOUNT => $problems->add($sentence, "d{$row}-account", 'Choose an account in the chart.', null, $row),
                Reasons::UNKNOWN_ITEM => $problems->add($sentence, "d{$row}-item", 'Choose an item in the list, or none.', null, $row),
                Reasons::TOO_LONG => $problems->add($sentence, match (true) {
                    $row !== null => "d{$row}-desc",
                    str_starts_with($sentence, 'The note') => 'd-note',
                    str_starts_with($sentence, 'The private memo') => 'd-memo',
                    default => null,
                }, null, null, $row),
                default => $problems->add($sentence),
            };
        }
    }

    /**
     * Why the draft can't be issued now, from its view (its lines are drawn
     * in the order saved). $nextNumber is the number the invoice would have
     * taken, for "No number was used"; $closedThrough the lock date.
     */
    public static function issuing(DraftView $view, string $nextNumber, ?string $closedThrough, Problems $problems): void
    {
        $closed = false;

        foreach ($view->refusals as $refusal) {
            if (self::ofALine($refusal, $problems)) {
                continue;
            }

            switch ($refusal->reason) {
                case Reasons::CUSTOMER_REQUIRED:
                    $problems->add('Choose the customer.', 'd-customer');
                    break;
                case Reasons::NOT_A_CUSTOMER:
                case Reasons::CUSTOMER_RETIRED:
                    $problems->add($refusal->sentence, 'd-customer');
                    break;
                case Reasons::DATE_REQUIRED:
                    $problems->add('Give the issue date.', 'd-date');
                    break;
                case Reasons::DATE_IN_CLOSED_BOOKS:
                    $closed = true;
                    $through = $closedThrough;
                    $problems->add(
                        $through === null || $view->issueDate === null
                            ? $refusal->sentence
                            : sprintf('The books are closed through %s, so an invoice can\'t be dated %s. Date it after %s.', Dates::words($through), Dates::words($view->issueDate), Dates::words($through)),
                        'd-date',
                        $refusal->sentence,
                    );
                    break;
                case Reasons::BEFORE_BOOKS_START:
                case Reasons::BEFORE_INVOICING_START:
                    $problems->add($refusal->sentence, 'd-date');
                    break;
                case Reasons::NO_INVOICING_START_DATE:
                    $problems->add('Invoicing has no start date yet, so no invoice can be issued. Set it in Settings, Invoicing.', 'd-date', 'Invoicing has no start date yet.', ['text' => 'Set it in Settings, Invoicing', 'href' => route('invoicing-settings.edit'), 'after' => '.']);
                    break;
                case Reasons::DUE_BEFORE_ISSUE:
                    $problems->add($refusal->sentence, 'd-due');
                    break;
                case Reasons::NO_LINES:
                    $problems->add('The invoice has no lines. Add at least one.', null, null, null, null, 'd1-item');
                    break;
                case Reasons::NO_TAX_RATE:
                    self::noRate($view->lines, $view->issueDate, $problems);
                    break;
                case Reasons::TOTAL_NOT_ABOVE_ZERO:
                    self::notAboveZero($view->lines, $view->figures->totalMinor, 'An invoice', $problems);
                    break;
                default:
                    $problems->add($refusal->sentence);
            }
        }

        if ($closed) {
            $problems->add("No number was used: {$nextNumber} is still the next.");
        }
    }

    /** What one line lacks, on its field; false for a refusal that is not of that kind. */
    public static function ofALine(Refusal $refusal, Problems $problems): bool
    {
        [$field, $words] = match ($refusal->reason) {
            Reasons::DESCRIPTION_REQUIRED => ['desc', 'Give a description.'],
            Reasons::QUANTITY_NOT_ABOVE_ZERO => ['qty', 'Give a quantity above zero.'],
            Reasons::ZERO_LINE => ['price', 'Give a unit price, or remove the line.'],
            Reasons::ACCOUNT_NOT_INCOME => ['account', 'Choose an income account that is not retired.'],
            default => [null, null],
        };

        if ($field === null) {
            return false;
        }

        $problems->add($refusal->sentence, "d{$refusal->line}-{$field}", $words, null, $refusal->line);

        return true;
    }

    /**
     * "Line 2 is taxable, and no sales tax rate is in force on February 3, 2027. ..." (BM61), each taxable line marked.
     *
     * @param  list<array<string, mixed>>  $lines
     */
    public static function noRate(array $lines, ?string $on, Problems $problems): void
    {
        $taxable = [];

        foreach ($lines as $index => $line) {
            if ($line['taxable']) {
                $taxable[] = $index + 1;
            }
        }

        $date = $on === null ? 'its date' : Dates::words($on);

        if ($taxable === []) {
            $problems->add("A line is taxable, and no sales tax rate is in force on {$date}. Add the rate under Sales, Sales tax.");

            return;
        }

        $which = self::list($taxable);
        $one = count($taxable) === 1;
        $problems->add(
            sprintf('%s %s taxable, and no sales tax rate is in force on %s. Add the rate under Sales, Sales tax, or untick Taxable on %s.', $one ? 'Line' : 'Lines', $which.($one ? ' is' : ' are'), $date, ($one ? 'line ' : 'lines ').$which),
            "d{$taxable[0]}-tax",
            'No sales tax rate is in force on this date.',
            null,
            $taxable[0],
        );

        foreach (array_slice($taxable, 1) as $n) {
            $problems->mark("d{$n}-tax", 'No sales tax rate is in force on this date.', $n);
        }
    }

    /**
     * "The total is $0.00. An invoice must be for more than $0.00: change or remove the "Free tuning" line, ..." (BM59).
     *
     * @param  list<array<string, mixed>>  $lines
     * @param  string  $what  "An invoice"
     */
    public static function notAboveZero(array $lines, int $totalMinor, string $what, Problems $problems): void
    {
        $total = Money::ofMinor($totalMinor)->format();
        $last = null;

        foreach ($lines as $index => $line) {
            if (($line['amount_minor'] ?? 0) < 0 || ($last === null && ($line['amount_minor'] ?? 1) === 0)) {
                $last = $index + 1;
            }
        }

        if ($last === null) {
            $problems->add("The total is {$total}. {$what} must be for more than \$0.00: change the lines, or discard the draft.", null, null, null, null, 'd1-desc');

            return;
        }

        $description = (string) $lines[$last - 1]['description'];
        $problems->add(
            sprintf('The total is %s. %s must be for more than $0.00: change or remove the "%s" line, or discard the draft.', $total, $what, $description),
            "d{$last}-desc",
            "This line takes the total to {$total}.",
            null,
            $last,
        );
    }

    /** @param list<int> $numbers "2", "1 and 2", "1, 2 and 4" */
    private static function list(array $numbers): string
    {
        $last = array_pop($numbers);

        return $numbers === [] ? (string) $last : implode(', ', $numbers).' and '.$last;
    }
}
