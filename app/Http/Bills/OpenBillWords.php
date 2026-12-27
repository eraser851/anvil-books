<?php

namespace App\Http\Bills;

use App\Bills\OpenBills;
use Illuminate\Support\HtmlString;

/**
 * The notice of open bills as the pages draw it (mockups/books-0.11, BM310 and
 * BM311): what is open first, then what to do about it, with the way to do it
 * linked where there is one. The sentence is App\Bills\OpenBills', which the services give.
 */
final class OpenBillWords
{
    /** The words of each sentence that are the way to the payment. */
    private const LINKED = ['record a bill payment', 'record it as a bill payment'];

    /**
     * A service's sentence as a notice: its first part, and the rest with the link in it.
     *
     * @return array{title: string, words: HtmlString}
     */
    public static function notice(string $sentence, ?string $href = null): array
    {
        // What is open ends where what to do begins; a vendor's name may hold anything, so the last such place is it.
        $at = strrpos($sentence, ' If this pa');
        $at = $at === false ? strlen($sentence) : $at;
        $rest = e(ltrim(substr($sentence, $at)));

        foreach ($href === null ? [] : self::LINKED as $words) {
            $rest = str_replace($words, '<a href="'.e($href)."\">{$words}</a>", $rest);
        }

        return ['title' => substr($sentence, 0, $at), 'words' => new HtmlString($rest)];
    }

    /** The notice over an expense's form or question. @return array{title: string, words: HtmlString} */
    public static function ofAnExpense(OpenBills $open): array
    {
        return self::notice($open->whenAnExpenseIsRecorded(), route('expenses.bills.payments.create', ['vendor' => $open->contactId]));
    }
}
