<?php

namespace App\Http\Bills;

use App\Http\Books\Problems;
use App\Http\Expenses\ExpenseChoices;
use App\Http\Expenses\ExpenseQuestion;
use App\Http\Expenses\ExpenseWords;
use App\Http\Sales\Settling;
use App\Ledger\Dates;
use App\Ledger\LineInput;
use App\Models\Contact;
use Illuminate\Http\Response;

/**
 * "Record this bill?" (mockups/books-0.11, BM279): the facts, what recording
 * it does, and what it posts, line by line, as App\Bills\Bills says it would
 * (preview()). Its receipts are chosen here, on the last step, as an expense's
 * are (App\Http\Expenses\ExpenseQuestion).
 */
final class BillQuestion
{
    /**
     * @param  non-empty-list<LineInput>  $lines  what the service says the entry would hold, payables first
     * @param  list<string>  $notices  what the service says the person should know first
     * @param  Problems|null  $problems  why the files chosen were not kept, when the question is asked again
     * @param  string|null  $action  where the answer is sent, when the bill is made from a schedule
     */
    public static function ask(BillForm $form, array $lines, array $notices, ?string $dueDate, ?Problems $problems = null, ?string $action = null): Response
    {
        $typed = $form->typed;
        $payables = ExpenseChoices::chart()[$lines[0]->account];
        $vendor = (string) Contact::query()->whereKey((int) $typed->vendor)->value('name');
        [$date, $amount] = [Dates::words($typed->date), Settling::words(abs($lines[0]->amountMinor))];

        return response()->view('invoicing.settle.confirm', [
            'title' => 'Record this bill?',
            'eyebrow' => 'New bill',
            'facts' => array_values(array_filter([
                ['Vendor', $vendor, null],
                $form->number === '' ? null : ['The vendor\'s number', $form->number, null],
                ['Bill date', $date, $typed->date],
                $dueDate === null ? null : ['Due date', Dates::words($dueDate), $dueDate],
                ['Amount', $amount, null],
                $typed->memo === '' ? null : ['Memo', $typed->memo, null],
            ])),
            'points' => [
                'No money moves: its payment is recorded when you pay it.',
                'It takes the next bill number when it is recorded.',
                'It is recorded once and never edited: a mistake is corrected by voiding it, or by "Void and copy".',
                ...$notices,
                ...ExpenseQuestion::receiptsKept($typed->kept, $typed->copiedFrom === null ? null : "Bill {$typed->copiedFrom}", 'bill'),
                sprintf('It posts to the books on %s: %s by %s, %s named on every line.', $date, ExpenseWords::moves($payables, $lines[0]->amountMinor), $amount, $vendor),
            ],
            'posts' => array_map(static fn (LineInput $line): array => Settling::line((int) $line->account, $line->contactId, $line->amountMinor), $lines),
            'postsTitle' => 'The entry, line by line',
            'postsNote' => null,
            'action' => $action ?? route('expenses.bills.store'),
            'hidden' => $form->hidden(),
            'button' => 'Record the bill',
            'back' => 'Back to the form, as typed',
            'receipts' => true,
            'problems' => $problems ?? new Problems,
            'refused' => 'The bill wasn\'t recorded.',
        ], $problems === null ? 200 : 422);
    }
}
