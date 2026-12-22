<?php

namespace App\Http\Expenses;

use Anvil\Core\Clock;
use App\Expenses\ExpenseAccounts;
use App\Expenses\ExpenseForms;
use App\Http\Books\Problems;
use App\Http\Sales\Settling;
use App\Ledger\Chart;
use App\Ledger\Dates;
use App\Ledger\Reasons;
use App\Ledger\Refusal;
use App\Models\Expense;
use App\Models\LedgerAccount;
use Illuminate\Support\Collection;

/**
 * What the expense pages say (mockups/books-0.8): each reason an expense
 * service refuses with, in the page's words and on its field, and the words
 * for a line on an account that is not an expense, a method, and a kind of
 * document. No rule lives here: what is refused, and why, is the services'.
 *
 * FORM and VOID name every reason the services can give, with the id of the
 * field it belongs to ("l{n}-..." is line n's; null is a sentence of its own).
 * A reason in neither would be shown in the service's own words, on no field;
 * a test walks the services' reasons so that none is.
 */
final class ExpenseWords
{
    /** The reasons a new expense is refused for. */
    public const FORM = [
        Reasons::DATE_INVALID => 'x-date',
        Reasons::DATE_IN_CLOSED_BOOKS => 'x-date',
        Reasons::BEFORE_BOOKS_START => 'x-date',
        Reasons::UNKNOWN_CONTACT => 'x-vendor',
        Reasons::VENDOR_RETIRED => 'x-vendor',
        Reasons::PAYABLES_NEEDS_VENDOR => 'x-vendor',
        Reasons::ACCOUNT_NOT_MONEY => 'x-money',
        Reasons::METHOD_INVALID => 'x-method',
        Reasons::AMOUNT_NOT_ABOVE_ZERO => 'x-amount',
        Reasons::AMOUNT_TOO_LARGE => 'x-amount',
        Reasons::TOO_LONG => 'x-memo',
        Reasons::NO_LINES => 'l1-account',
        Reasons::TOO_MANY_LINES => null,
        Reasons::LINES_NOT_EQUAL_AMOUNT => 'l{n}-amount',
        Reasons::UNKNOWN_ACCOUNT => 'l{n}-account',
        Reasons::RETIRED_ACCOUNT => 'l{n}-account',
        Reasons::ACCOUNT_NOT_ALLOWED_ON_EXPENSE => 'l{n}-account',
        Reasons::AMOUNT_INVALID => 'l{n}-amount',
        Reasons::ZERO_LINE => 'l{n}-amount',
        Reasons::COPY_LINK_NOT_ALLOWED => null,
        Reasons::RECEIPT_KIND => null,
        Reasons::RECEIPT_LIMIT => null,
        Reasons::RECEIPT_NAME_DISAGREES => null,
        Reasons::RECEIPT_PICTURES_UNAVAILABLE => null,
        Reasons::RECEIPT_PICTURE_REFUSED => null,
        Reasons::RECEIPT_TOO_LARGE => null,
    ];

    /** The reasons a void is refused for. */
    public const VOID = [
        Reasons::DATE_INVALID => 'v-date',
        Reasons::DATE_IN_CLOSED_BOOKS => 'v-date',
        Reasons::VOID_BEFORE_DOCUMENT_DATE => 'v-date',
        Reasons::VOID_BEFORE_REFUND_VOID => 'v-date',
        Reasons::REASON_REQUIRED => 'v-reason',
        Reasons::TOO_LONG => 'v-reason',
        Reasons::REFUND_NAMES_EXPENSE => null,
        Reasons::ALREADY_VOID => null,
    ];

    /**
     * A new expense's refusals, each on its field. One about a field that has a problem already (an amount that can't be
     * read) is left out: it says the same thing again.
     *
     * @param  list<Refusal>  $refusals
     * @param  Collection<int, LedgerAccount>  $chart  by id
     */
    public static function refused(array $refusals, ExpenseForm $form, Problems $problems, Collection $chart, ?string $closedThrough): void
    {
        $rows = $form->rowOfLine();

        foreach ($refusals as $refusal) {
            // The lines' total belongs to no one line: it is said on the first.
            $row = $refusal->line === null ? ($rows[1] ?? 1) : ($rows[$refusal->line] ?? $refusal->line);
            $field = self::field($refusal, $row);

            if ($field !== null && $problems->field($field) !== null && $refusal->reason !== Reasons::PAYABLES_NEEDS_VENDOR) {
                continue;
            }

            $account = $chart->get((int) ($form->rows[$row - 1]['account'] ?? 0));
            [$words, $short] = self::words($refusal, $form, $row, $account, $closedThrough);
            $onLine = $refusal->line !== null || $refusal->reason === Reasons::LINES_NOT_EQUAL_AMOUNT;
            $problems->add($words, $field, $short, null, $onLine ? $row : null);

            if ($refusal->reason === Reasons::PAYABLES_NEEDS_VENDOR) {
                $problems->mark("l{$row}-account", 'Payables are kept by vendor: choose the vendor above.', $row);
            }
        }
    }

    /**
     * A void's refusals, each on its field.
     *
     * @param  list<Refusal>  $refusals
     */
    public static function voidRefused(array $refusals, Expense $document, string $date, Problems $problems, ?string $closedThrough): void
    {
        foreach ($refusals as $refusal) {
            [$words, $short] = match ($refusal->reason) {
                Reasons::DATE_INVALID => ['Enter the date as a whole date, such as 2027-06-04.', null],
                Reasons::DATE_IN_CLOSED_BOOKS => [
                    sprintf('The books are closed through %s, so a void can\'t be dated %s. Date it on a day after %s%s.', Dates::words((string) $closedThrough), Dates::words($date), Dates::words((string) $closedThrough), self::monthKeeps($document, $closedThrough, $date)),
                    'The books are closed through '.Dates::words((string) $closedThrough).'. Date the void after it.',
                ],
                default => [$refusal->sentence, null],
            };
            $problems->add($words, self::VOID[$refusal->reason] ?? null, $short);
        }
    }

    /** "3020 Owner's draws is equity: this line is not an expense." for an account that is not one, or null. */
    public static function lineKind(?LedgerAccount $account): ?string
    {
        return $account === null || $account->type === 'expense' ? null : self::account($account).' is '.self::kind($account).': this line is not an expense.';
    }

    /** "an asset", "a liability", "equity", "income". */
    public static function kind(LedgerAccount $account): string
    {
        return in_array($account->type, ['equity', 'income'], true) ? mb_strtolower(Chart::TYPE_LABELS[$account->type]) : Chart::aType($account->type);
    }

    /** "2010 Credit card", without "(retired)": in a sentence. */
    public static function account(LedgerAccount $account): string
    {
        return "{$account->code} {$account->name}";
    }

    /** "Check 1201", "Card", "1201", or nothing: a method and its reference. */
    public static function method(?string $method, ?string $reference): string
    {
        return ucfirst(mb_substr(ExpenseForms::methodAndReference($method, $reference), 2));
    }

    /** "expense", "refund", "sales tax payment": a document in a sentence. */
    public static function noun(Expense $document): string
    {
        return match ($document->kind) {
            Expense::KIND_VENDOR_REFUND => 'refund',
            Expense::KIND_SALES_TAX_PAYMENT => 'sales tax payment',
            default => 'expense',
        };
    }

    /** "1010 Checking up", "2010 Credit card owed down": how an amount (plus a debit) moves an account, on its own side. */
    public static function moves(LedgerAccount $account, int $amount): string
    {
        $up = ($amount > 0) === (Chart::normalSide($account->type, (bool) $account->contra) === Chart::DEBIT);

        return self::account($account).($account->subtype === 'credit_card' ? ' owed' : '').($up ? ' up' : ' down');
    }

    /** "May", or "May 2026" when it is another year than the other date's. */
    public static function month(string $date, string $beside): string
    {
        return Dates::parse($date)->format(substr($date, 0, 4) === substr($beside, 0, 4) ? 'F' : 'F Y');
    }

    /** The field a refusal belongs to: a line's own where it names one. */
    private static function field(Refusal $refusal, int $row): ?string
    {
        $field = self::FORM[$refusal->reason] ?? null;

        return match (true) {
            $refusal->reason === Reasons::TOO_LONG && $refusal->line !== null => "l{$row}-memo",
            $refusal->reason === Reasons::TOO_LONG && str_starts_with($refusal->sentence, 'The reference') => 'x-ref',
            $refusal->reason === Reasons::AMOUNT_TOO_LARGE && $refusal->line !== null => "l{$row}-amount",
            default => $field === null ? null : str_replace('{n}', (string) $row, $field),
        };
    }

    /** @return array{0: string, 1: string|null} the summary's words, and the field's own (the summary's when null) */
    private static function words(Refusal $refusal, ExpenseForm $form, int $row, ?LedgerAccount $account, ?string $closedThrough): array
    {
        $name = $account === null ? '' : self::account($account);

        return match ($refusal->reason) {
            Reasons::DATE_INVALID => ['Enter the date as a whole date, such as 2027-05-07.', null],
            Reasons::DATE_IN_CLOSED_BOOKS => [
                sprintf('The books are closed through %s, so an expense can\'t be dated %s. Date it on a day after %s, or reopen %s first.', Dates::words((string) $closedThrough), Dates::words($form->date), Dates::words((string) $closedThrough), self::month($form->date, (string) $closedThrough)),
                'The books are closed through '.Dates::words((string) $closedThrough).'. Date the expense after it.',
            ],
            Reasons::ACCOUNT_NOT_MONEY => $form->money === '' ? ['Choose the bank or card account it was paid from.', null] : [$refusal->sentence, null],
            Reasons::AMOUNT_NOT_ABOVE_ZERO => $form->amount === '' ? ['Enter the amount of the payment.', null] : ['The amount of the payment must be above $0.00.', null],
            Reasons::NO_LINES => ['The payment has no line. Choose an account and give an amount on line 1.', 'Choose where the payment goes.'],
            Reasons::LINES_NOT_EQUAL_AMOUNT => [$refusal->sentence.' Change a line, or the amount, so they agree.', self::shortOf($form->placed()['left'] ?? 0)],
            Reasons::UNKNOWN_ACCOUNT => ["Line {$row} has no account. Choose one.", 'Choose an account.'],
            Reasons::AMOUNT_INVALID => ["Line {$row} has no amount. Give it one, or remove the line.", 'Enter an amount.'],
            Reasons::ZERO_LINE => ["Line {$row} is \$0.00. A line may be a minus, but never \$0.00: remove line {$row}, or give it an amount.", 'A line can\'t be $0.00. Remove it, or give it an amount.'],
            Reasons::TOO_LONG => [$refusal->line === null ? $refusal->sentence : str_replace('A line\'s memo', "Line {$row}'s memo", $refusal->sentence), null],
            Reasons::PAYABLES_NEEDS_VENDOR => ["Line {$row} is on {$name}, which is kept by vendor. Choose the vendor whose bill this pays.", "A line on {$name} needs the vendor it pays."],
            Reasons::RETIRED_ACCOUNT => self::retired($account, $refusal),
            Reasons::ACCOUNT_NOT_ALLOWED_ON_EXPENSE => self::notAllowed($account, $refusal, $form->rows[$row - 1]['amount']),
            default => [$refusal->sentence, null],
        };
    }

    /** "The lines are $0.01 short of the payment." */
    private static function shortOf(int $left): string
    {
        return $left > 0 ? 'The lines are '.Settling::words($left).' short of the payment.' : 'The lines are '.Settling::words(-$left).' more than the payment.';
    }

    /** @return array{0: string, 1: string|null} */
    private static function retired(?LedgerAccount $account, Refusal $refusal): array
    {
        if ($account?->retired_at === null) {
            return [$refusal->sentence, null];
        }

        $on = Dates::words(Clock::local($account->retired_at)->format('Y-m-d'));

        return [self::account($account)." was retired on {$on} and takes no new lines. Choose another account.", "Retired on {$on}. Choose another account."];
    }

    /** @return array{0: string, 1: string|null} */
    private static function notAllowed(?LedgerAccount $account, Refusal $refusal, string $typed): array
    {
        if ($account !== null && in_array($account->subtype, ExpenseAccounts::MONEY_SUBTYPES, true)) {
            return [self::account($account).' is one of your own money accounts. Use Transfer to move money between your own accounts.', 'A bank or card account: use Transfer.'];
        }

        if ($account?->role === 'sales_tax_payable') {
            $amount = Settling::amount($typed, new Problems, '', '');
            $it = $amount === null || $amount <= 0 ? 'the tax' : 'the '.Settling::words($amount);

            return [self::account($account)." moves only by invoices and by a sales tax payment, so the sales tax summary stays whole. Pay {$it} with Record a payment under Sales, Sales tax.", 'Sales tax collected is paid with Record a payment under Sales tax.'];
        }

        return [$refusal->sentence, 'A line can\'t be on this account. Choose another.'];
    }

    /** ": May keeps the $48.00, and the void lowers the month it is dated", for a document dated in the closed books. */
    private static function monthKeeps(Expense $document, ?string $closedThrough, string $date): string
    {
        $dated = Dates::plain((string) $document->expense_date);

        return $closedThrough === null || $dated > $closedThrough ? '' : sprintf(': %s keeps the %s, and the void %s the month it is dated', self::month($dated, $date), Settling::words($document->amount_minor), $document->kind === Expense::KIND_VENDOR_REFUND ? 'counts in' : 'lowers');
    }
}
