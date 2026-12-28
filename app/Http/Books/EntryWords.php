<?php

namespace App\Http\Books;

use Anvil\Core\Clock;
use App\Ledger\Dates;
use App\Ledger\FiscalYear;
use App\Ledger\Lock;
use App\Ledger\Reasons;
use App\Ledger\Refusal;
use App\Ledger\Refused;
use App\Models\LedgerAccount;

/**
 * A refused entry in the words of the approved mockups (mockups/books-0.6,
 * NOTES.md section 3): the summary's sentence, the field it links to, and
 * the field's own wording. The services give the reason and the line; this
 * class only words it, from what the form holds and the books' dates.
 *
 * Fields are named as the entry form names them: entry-date, entry-reverse
 * ("Reverse on", on the form that has it), and l<n>-account,
 * l<n>-debit, l<n>-credit, l<n>-contact for line n.
 */
final class EntryWords
{
    public function __construct(
        private readonly Lock $lock,
        private readonly FiscalYear $fiscalYear,
    ) {}

    /**
     * @param  string  $what  what is being posted, in a sentence: "entry" or "opening entry"
     */
    public function entry(Refused $refused, EntryForm $form, Problems $problems, string $what = 'entry'): Problems
    {
        $closed = 0;

        foreach ($refused->refusals() as $refusal) {
            // An entry with "Reverse on" is asked of the ledger twice, for its own date and then for the later one: the second is about that field.
            if ($refusal->reason === Reasons::DATE_IN_CLOSED_BOOKS && (string) $form->reverseOn !== '' && ++$closed === 2) {
                $this->reversalInClosedBooks($problems);

                continue;
            }

            $this->one($refusal, $form, $problems, $what);
        }

        return $problems;
    }

    /** The books' state in one line: "closed through March 31, 2026", or null when nothing is closed. */
    public function closedThrough(): ?string
    {
        return $this->lock->closedThrough();
    }

    /** The words for reopening what the lock closed: "the year" when it is a year end, else "the books". */
    public function reopenWhat(string $closedThrough): string
    {
        return $this->fiscalYear->isYearEnd($closedThrough) ? 'the year' : 'the books';
    }

    private function one(Refusal $refusal, EntryForm $form, Problems $problems, string $what): void
    {
        $n = $refusal->line;
        $row = $n !== null ? ($form->rows[$n - 1] ?? null) : null;
        $account = $row !== null && ctype_digit($row['account']) ? LedgerAccount::query()->find((int) $row['account']) : null;

        switch ($refusal->reason) {
            case Reasons::UNBALANCED:
                $totals = $form->totals();
                $short = $totals['credits']->compareTo($totals['debits']) < 0 ? 'credit' : 'debit';
                $line = $this->lastLineWith($form, $short);
                $problems->add(
                    sprintf('The lines don\'t balance: debits are %s and credits %s, a difference of %s.', $totals['debits']->format(), $totals['credits']->format(), $totals['difference']->format()),
                    "l{$line}-{$short}",
                    sprintf('Debits and credits differ by %s.', $totals['difference']->format()),
                    null,
                    $line,
                );
                break;

            case Reasons::RETIRED_ACCOUNT:
                $on = $account?->retired_at !== null ? Figures::words(Clock::local($account->retired_at)->format('Y-m-d')) : null;
                $problems->add(
                    $account !== null && $on !== null ? "{$account->code} {$account->name} was retired on {$on}. Choose another account." : $refusal->sentence,
                    "l{$n}-account",
                    $on !== null ? "Retired on {$on}. A retired account takes no new lines." : null,
                    null,
                    $n,
                );
                break;

            case Reasons::CONTACT_REQUIRED:
                $kind = $account?->role === 'receivables' ? 'customer' : 'vendor';
                $name = $account !== null ? "{$account->code} {$account->name}" : 'receivables or payables';
                $problems->add("Line {$n} is on {$name} and names no {$kind}. Choose the {$kind}.", "l{$n}-contact", "A line on {$name} needs a contact: choose the {$kind}.", null, $n);
                break;

            case Reasons::UNKNOWN_CONTACT:
                $problems->add("Line {$n} names a contact that isn't in your contacts. Choose another.", "l{$n}-contact", 'Choose a contact from the list.', null, $n);
                break;

            case Reasons::UNKNOWN_ACCOUNT:
                $problems->add(
                    $row === null || $row['account'] === '' ? "Line {$n} names no account. Choose one." : "Line {$n} names an account that isn't in the chart of accounts. Choose another.",
                    "l{$n}-account",
                    'Choose an account.',
                    null,
                    $n,
                );
                break;

            case Reasons::ZERO_AMOUNT:
                $problems->add("Line {$n} is 0.00. Enter an amount, or remove the line.", "l{$n}-debit", 'Enter a debit or a credit.', null, $n);
                break;

            case Reasons::FEWER_THAN_TWO_LINES:
                $problems->add('An entry needs at least two lines.', count($form->rows) > 1 ? 'l2-account' : 'l1-account');
                break;

            case Reasons::DATE_REQUIRED:
                $problems->add('Enter the entry\'s date.', 'entry-date');
                break;

            case Reasons::DATE_IN_CLOSED_BOOKS:
                $through = (string) $this->lock->closedThrough();
                $words = Figures::words($through);
                $reopen = $this->reopenWhat($through);
                $problems->add(
                    "The books are closed through {$words}. Date the {$what} after {$words}, or reopen {$reopen} first.",
                    'entry-date',
                    "The books are closed through {$words}.",
                    ['text' => 'Reopen '.$reopen, 'href' => route('close.reopen'), 'after' => ' to post it on this date.'],
                );
                break;

            case Reasons::BEFORE_BOOKS_START:
                $start = (string) $this->lock->booksStart();
                $problems->add(sprintf('The books start on %s. Only the opening entry can be dated before then. Date the entry on or after it.', Figures::words($start)), 'entry-date');
                break;

            case Reasons::REVERSE_ON_NOT_AFTER_ENTRY:
                $problems->add($refusal->sentence, 'entry-reverse', Dates::isDate($form->date) ? 'Give a date after '.Figures::words($form->date).', or leave it empty.' : null);
                break;

            case Reasons::DRAFT_CHANGED_ELSEWHERE:
                $problems->add('This draft was changed somewhere else after you opened it, so nothing was saved. It is shown below as it is now: make your changes again.');
                break;

            default:
                $problems->add($refusal->sentence, $n !== null ? "l{$n}-account" : null, null, null, $n);
        }
    }

    private function reversalInClosedBooks(Problems $problems): void
    {
        $through = (string) $this->lock->closedThrough();
        $words = Figures::words($through);
        $reopen = $this->reopenWhat($through);
        $problems->add(
            "The date in \"Reverse on\" is in closed books too. Give one after {$words}, or reopen {$reopen} first.",
            'entry-reverse',
            "The books are closed through {$words}.",
            ['text' => 'Reopen '.$reopen, 'href' => route('close.reopen'), 'after' => ' to reverse it on this date.'],
        );
    }

    /** The last line with an amount on this side (the side that is short), or the last line. */
    private function lastLineWith(EntryForm $form, string $side): int
    {
        $last = count($form->rows);

        foreach (array_reverse($form->rows, true) as $index => $row) {
            if ($row[$side] !== '') {
                return $index + 1;
            }
        }

        return max(1, $last);
    }
}
