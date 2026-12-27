<?php

namespace App\Http\Expenses;

use App\Http\Bills\OpenBillWords;
use App\Http\Books\Problems;
use App\Http\Sales\Settling;
use App\Ledger\Dates;
use App\Ledger\LineInput;
use App\Models\Contact;
use App\Models\Expense;
use App\Models\LedgerAccount;
use App\Models\Receipt;
use Illuminate\Http\Response;

/**
 * "Record this expense?", "Record this refund?", "Record this payment?"
 * (mockups/books-0.8, BM144 and BM145; a refund's and a tax payment's follow
 * them): what it posts, line by line, as the kind's service says it would
 * (preview()), and that it is recorded once.
 *
 * An expense's receipts are chosen here, on the last step, and sent with the
 * yes: a browser can't be given a file back, so one chosen any earlier would
 * be lost each time the form is drawn again.
 */
final class ExpenseQuestion
{
    /** The id of the field the receipts are chosen in. */
    public const FILES = 'x-files';

    /** By kind: its name in the title, the number it takes, the account's label, the vendor's, the button. */
    private const WORDS = [
        Expense::KIND_EXPENSE => ['title' => 'expense', 'number' => 'expense', 'account' => 'Paid from', 'vendor' => 'Vendor', 'eyebrow' => 'Expenses', 'correct' => 'by voiding it, or by "Void and copy"'],
        Expense::KIND_VENDOR_REFUND => ['title' => 'refund', 'number' => 'refund', 'account' => 'Paid into', 'vendor' => 'Vendor', 'eyebrow' => 'Expenses', 'correct' => 'by voiding it'],
        Expense::KIND_SALES_TAX_PAYMENT => ['title' => 'payment', 'number' => 'tax payment', 'account' => 'Paid from', 'vendor' => 'Tax agency', 'eyebrow' => 'Sales tax', 'correct' => 'by voiding it'],
    ];

    /**
     * @param  non-empty-list<LineInput>  $lines  what the service says the entry would hold, the money account first
     * @param  list<string>  $notices  what the service says the person should know first: the open bills it may be paying
     * @param  Problems|null  $problems  why the files chosen were not kept, when the question is asked again
     */
    public static function ask(ExpenseForm $form, array $lines, array $notices, string $action, bool $takesReceipts, ?Problems $problems = null): Response
    {
        $words = self::WORDS[$form->kind];
        $chart = ExpenseChoices::chart();
        $date = Dates::words($form->date);
        [$money, $placed] = [$chart[$lines[0]->account], array_slice($lines, 1)];
        $accounts = array_map(static fn (LineInput $line): LedgerAccount => $chart[$line->account], $placed);
        $vendor = $form->vendor === '' ? null : Contact::query()->find((int) $form->vendor);
        $amount = Settling::words(abs($lines[0]->amountMinor));
        $method = ExpenseWords::method($form->method === '' ? null : $form->method, null);
        $isDraw = array_filter($accounts, static fn (LedgerAccount $account): bool => $account->subtype === 'owners_draws') !== [];
        $covers = $form->kind === Expense::KIND_SALES_TAX_PAYMENT ? Dates::words($form->more['tax_from']).' to '.Dates::words($form->more['tax_to']) : null;
        $kind = static fn (int $index): ?string => $index === 0 ? null : ExpenseWords::documentLineKind($form->kind, $accounts[$index - 1]);

        return response()->view('invoicing.settle.confirm', [
            'title' => "Record this {$words['title']}?",
            'eyebrow' => $words['eyebrow'],
            'facts' => array_values(array_filter([
                ['Date', $date, $form->date],
                [$words['account'], ExpenseWords::account($money), null],
                [$words['vendor'], $vendor === null ? 'No vendor' : $vendor->name, null],
                $method === '' ? null : ['Method', $method, null],
                $form->reference === '' ? null : ['Reference', $form->reference, null],
                ['Amount', $amount, null],
                $covers === null ? null : ['Covers', $covers, null],
                $form->memo === '' ? null : ['Memo', $form->memo, null],
            ])),
            'points' => [
                sprintf(
                    'It posts to the books on %s: %s by %s, %s%s.',
                    $date,
                    ExpenseWords::moves($money, $lines[0]->amountMinor),
                    $amount,
                    count($placed) === 1 ? ExpenseWords::moves($accounts[0], $placed[0]->amountMinor).' by the same' : 'and each line\'s account by its amount',
                    $vendor === null ? '' : ", {$vendor->name} named on every line",
                ),
                ...self::about($form, $accounts, $vendor),
                "It takes the next {$words['number']} number when it is recorded.",
                "It is recorded once and never edited: a mistake is corrected {$words['correct']}.",
            ],
            'posts' => array_map(static fn (LineInput $line, int $index): array => Settling::line((int) $line->account, $line->contactId, $line->amountMinor) + ['kind' => $kind($index)], $lines, array_keys($lines)),
            'postsTitle' => 'The entry, line by line',
            'postsNote' => 'The money line comes first. One ledger line for each line of the form, in its order, never netted by account, so each line\'s memo stays.'
                .($isDraw ? ' Money the owner puts in is not recorded here: it stays a journal entry.' : ''),
            'action' => $action,
            'hidden' => $form->hidden(),
            'button' => "Record the {$words['title']}",
            'back' => 'Back to the form, as typed',
            'receipts' => $takesReceipts,
            'openBills' => array_map(static fn (string $notice): array => OpenBillWords::notice($notice, route('expenses.bills.payments.create', ['vendor' => (int) $form->vendor])), $notices),
            'problems' => $problems ?? new Problems,
        ], $problems === null ? 200 : 422);
    }

    /**
     * What the kind has to say of itself.
     *
     * @param  list<LedgerAccount>  $accounts  the lines' accounts, in order
     * @return list<string>
     */
    public static function about(ExpenseForm $form, array $accounts, ?Contact $vendor): array
    {
        $points = $form->kind === Expense::KIND_SALES_TAX_PAYMENT ? self::taxAndOthers($accounts) : self::notExpenses($accounts, $form->kind === Expense::KIND_VENDOR_REFUND);

        if ($vendor === null) {
            $points[] = 'It names no vendor, so no line names a contact.';
        } elseif (! $vendor->is_vendor) {
            $points[] = "{$vendor->name} is marked a vendor when it is recorded.";
        }

        if ($form->kind === Expense::KIND_VENDOR_REFUND) {
            $points[] = $form->more['refunds'] === '' ? 'It is linked to no expense.' : "It is linked to Expense {$form->more['refunds']}, which can't be voided while this refund stands.";
        }

        if ($form->kind === Expense::KIND_SALES_TAX_PAYMENT) {
            $points[] = 'It records money paid; it is not a return, and nothing is sent to the agency.';
        }

        if ($form->copiedFrom !== null) {
            $points[] = "It is kept as the copy of Expense {$form->copiedFrom}, which is void.";
            array_push($points, ...self::receiptsKept($form->kept, "Expense {$form->copiedFrom}", 'expense'));
        }

        return $points;
    }

    /**
     * The receipts of a voided document that its copy keeps too; nothing when it keeps none.
     *
     * @param  list<int>  $kept
     * @param  string|null  $of  the voided document's name, or null when nothing is copied
     * @return list<string>
     */
    public static function receiptsKept(array $kept, ?string $of, string $noun): array
    {
        $names = $of === null ? [] : Receipt::query()->whereIn('id', $kept)->orderBy('id')->pluck('name')->all();

        return $names === [] ? [] : [sprintf('It keeps %s of %s too: %s. The voided %s keeps its own.', count($names) === 1 ? 'this receipt' : count($names).' receipts', $of, implode(', ', $names), $noun)];
    }

    /**
     * @param  list<LedgerAccount>  $accounts
     * @return list<string>
     */
    private static function taxAndOthers(array $accounts): array
    {
        $overs = ($accounts[0]->role ?? null) === 'sales_tax_payable';
        $points = $overs ? ['The tax collected, paid over, lowers '.ExpenseWords::account($accounts[0]).'. It was never the business\'s income, so paying it is not an expense.'] : [];
        $others = $overs ? array_slice($accounts, 1) : $accounts;

        return $others === [] ? $points : [...$points, count($others) === 1 ? 'The other line, on '.ExpenseWords::account($others[0]).', is the business\'s own cost.' : 'The '.count($others).' other lines are the business\'s own cost.'];
    }

    /**
     * What the lines that are not expenses do instead, and which lines are expenses; nothing when every line is one.
     *
     * @param  list<LedgerAccount>  $accounts  the lines' accounts, in order
     * @param  bool  $back  a refund: the money comes back, so each does the opposite
     * @return list<string>
     */
    private static function notExpenses(array $accounts, bool $back): array
    {
        $effect = static fn (LedgerAccount $account): string => match (true) {
            $account->subtype === 'owners_draws' => $back ? 'It gives back money you took out of the business, so it raises equity, not profit, and it is not on the income statement.' : 'It is money you took out of the business, so it lowers equity, not profit, and it is not on the income statement.',
            $account->type === 'income' => 'It '.($back ? 'raises' : 'lowers').' income, and so profit, on the income statement.',
            default => 'It does not '.($back ? 'raise' : 'lower').' profit, and it is not on the income statement.',
        };

        if (count($accounts) === 1) {
            $kind = ExpenseWords::lineKind($accounts[0]);

            return $kind === null ? [] : ["{$kind} {$effect($accounts[0])}"];
        }

        $points = $expenses = [];

        foreach ($accounts as $index => $account) {
            if ($account->type === 'expense') {
                $expenses[] = (string) ($index + 1);
            } else {
                $points[] = sprintf('Line %d, %s, is %s. %s', $index + 1, ExpenseWords::account($account), ExpenseWords::kind($account), $effect($account));
            }
        }

        if ($points !== [] && $expenses !== []) {
            $last = array_pop($expenses);
            $points[count($points) - 1] .= $expenses === [] ? " Line {$last} is an expense." : ' Lines '.implode(', ', $expenses)." and {$last} are expenses.";
        }

        return $points;
    }
}
