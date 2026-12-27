<?php

namespace App\Http\Expenses;

use Anvil\Core\Clock;
use App\Bills\BillMoney;
use App\Expenses\ExpenseAccounts;
use App\Expenses\ExpenseForms;
use App\Expenses\SalesTaxPayments;
use App\Expenses\VendorRefunds;
use App\Http\Banking\AtTheBank;
use App\Http\Books\Problems;
use App\Http\Sales\Settling;
use App\Ledger\Chart;
use App\Ledger\Dates;
use App\Ledger\Reasons;
use App\Ledger\Refusal;
use App\Models\BillPayment;
use App\Models\Expense;
use App\Models\LedgerAccount;
use App\Models\Transfer;
use App\Models\VendorBill;
use App\Models\VendorCredit;
use App\Models\VendorCreditRefund;
use Illuminate\Support\Collection;

/**
 * What the expense pages say (mockups/books-0.8): each reason an expense
 * service refuses with, in the page's words and on its field, and the words
 * for a line on an account that is not an expense, a method, and a kind of
 * document. No rule lives here: what is refused, and why, is the services'.
 *
 * FORM, TRANSFER, VOID and RECEIPT name every reason the services can give, with the id of the
 * field it belongs to ("l{n}-..." is line n's; null is a sentence of its own).
 * A reason in none would be shown in the service's own words, on no field;
 * a test walks the services' reasons so that none is.
 */
final class ExpenseWords
{
    /** What each kind of document's form calls it, and what its money does. */
    private const KIND = [
        Expense::KIND_EXPENSE => ['a' => 'an expense', 'the' => 'the expense', 'amount' => 'payment', 'account' => 'it was paid from', 'where' => 'Choose where the payment goes.'],
        Expense::KIND_VENDOR_REFUND => ['a' => 'a refund', 'the' => 'the refund', 'amount' => 'refund', 'account' => 'it was paid into', 'where' => 'Choose what the refund lowers.'],
        Expense::KIND_SALES_TAX_PAYMENT => ['a' => 'a sales tax payment', 'the' => 'the payment', 'amount' => 'payment', 'account' => 'it was paid from', 'where' => 'Give the tax paid over, or a line.'],
    ];

    /** The reasons a new expense, a refund or a sales tax payment is refused for. */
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
        Reasons::PAYABLES_ONLY_THROUGH_BILLS => 'l{n}-account',
        Reasons::AMOUNT_INVALID => 'l{n}-amount',
        Reasons::ZERO_LINE => 'l{n}-amount',
        Reasons::COPY_LINK_NOT_ALLOWED => null,
        Reasons::VENDOR_REQUIRED => 'x-vendor',
        Reasons::REFUND_LINK_NOT_ALLOWED => 'x-refunds',
        Reasons::REFUND_BEFORE_EXPENSE => 'x-date',
        Reasons::REFUND_OVER_EXPENSE => 'x-amount',
        Reasons::TAX_PERIOD_INVALID => 'x-tax-from',
        Reasons::TAX_PAYMENT_OVER_PAYABLE => 'x-over',
        Reasons::NO_SALES_TAX_ACCOUNT => 'x-over',
        // The receipts have no field on the form: they are chosen where the document is recorded (RECEIPT).
        Reasons::RECEIPT_KIND => null,
        Reasons::RECEIPT_LIMIT => null,
        Reasons::RECEIPT_NAME_DISAGREES => null,
        Reasons::RECEIPT_PICTURES_UNAVAILABLE => null,
        Reasons::RECEIPT_PICTURE_REFUSED => null,
        Reasons::RECEIPT_TOO_LARGE => null,
        Reasons::RECEIPT_NOT_AVAILABLE => null,
    ];

    /** The reasons a transfer is refused for. */
    public const TRANSFER = [
        Reasons::DATE_INVALID => 't-date',
        Reasons::DATE_IN_CLOSED_BOOKS => 't-date',
        Reasons::BEFORE_BOOKS_START => 't-date',
        Reasons::AMOUNT_NOT_ABOVE_ZERO => 't-amount',
        Reasons::AMOUNT_TOO_LARGE => 't-amount',
        Reasons::ACCOUNT_NOT_MONEY => 't-from',
        Reasons::TRANSFER_SAME_ACCOUNT => 't-to',
        Reasons::TOO_LONG => 't-memo',
    ];

    /** The reasons a file is refused for, each with the short words on its field (the reason in full is in the summary). */
    public const RECEIPT = [
        Reasons::RECEIPT_KIND => 'Not a PDF, JPEG, PNG or WebP file by its contents.',
        Reasons::RECEIPT_NAME_DISAGREES => 'Its name says it is another kind of file.',
        Reasons::RECEIPT_TOO_LARGE => 'Over 10 MB.',
        Reasons::RECEIPT_LIMIT => 'More than 10 receipts.',
        Reasons::RECEIPT_PICTURES_UNAVAILABLE => 'This server can\'t keep this picture. A PDF can be added.',
        Reasons::RECEIPT_PICTURE_REFUSED => 'This picture can\'t be read.',
        Reasons::RECEIPT_NO_DOCUMENT => 'What it is for does not exist.',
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
     * A form's refusals, each on its field. One about a field that has a problem already (an amount that can't be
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
            $field = self::field($refusal, $row, $form->kind);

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
     * A transfer's refusals, each on its field; one about a field that has a problem already is left out.
     *
     * @param  list<Refusal>  $refusals
     */
    public static function transferRefused(array $refusals, TransferForm $form, Problems $problems, ?string $closedThrough): void
    {
        foreach ($refusals as $refusal) {
            $field = match (true) {
                $refusal->reason === Reasons::ACCOUNT_NOT_MONEY && str_contains($refusal->sentence, 'money to,') => 't-to',
                $refusal->reason === Reasons::TOO_LONG && str_starts_with($refusal->sentence, 'The reference') => 't-ref',
                default => self::TRANSFER[$refusal->reason] ?? null,
            };

            if ($field !== null && $problems->field($field) !== null) {
                continue;
            }

            [$words, $short] = match ($refusal->reason) {
                Reasons::DATE_INVALID => ['Enter the date as a whole date, such as 2027-06-15.', null],
                Reasons::DATE_IN_CLOSED_BOOKS => self::closed('a transfer', 'the transfer', $form->date, (string) $closedThrough),
                Reasons::AMOUNT_NOT_ABOVE_ZERO => [$form->amount === '' ? 'Enter the amount to move.' : 'The amount to move must be above $0.00.', null],
                Reasons::ACCOUNT_NOT_MONEY => [match (true) {
                    $field === 't-from' && $form->from === '' => 'Choose the bank or card account the money leaves.',
                    $field === 't-to' && $form->to === '' => 'Choose the bank or card account the money goes to.',
                    default => $refusal->sentence,
                }, null],
                Reasons::TRANSFER_SAME_ACCOUNT => [$refusal->sentence, 'The same account as From.'],
                default => [$refusal->sentence, null],
            };
            $problems->add($words, $field, $short);
        }
    }

    /**
     * Why files weren't kept, on the field they are chosen in: each file's own sentence, and the short words beside the field.
     *
     * @param  list<Refusal>  $refusals
     */
    public static function receiptsRefused(array $refusals, Problems $problems, string $field): void
    {
        foreach ($refusals as $refusal) {
            $problems->add($refusal->sentence, $field, self::RECEIPT[$refusal->reason] ?? null);
        }
    }

    /**
     * A void's refusals, each on its field. One a refund stands in the way of links to that refund.
     *
     * @param  list<Refusal>  $refusals
     */
    public static function voidRefused(array $refusals, Expense|Transfer $document, string $date, Problems $problems, ?string $closedThrough): void
    {
        $atTheBank = app(AtTheBank::class)->leads($refusals, $document->entry_id);

        foreach ($refusals as $index => $refusal) {
            [$words, $short] = match ($refusal->reason) {
                Reasons::DATE_INVALID => ['Enter the date as a whole date, such as 2027-06-04.', null],
                Reasons::DATE_IN_CLOSED_BOOKS => [
                    sprintf('The books are closed through %s, so a void can\'t be dated %s. Date it on a day after %s%s.', Dates::words((string) $closedThrough), Dates::words($date), Dates::words((string) $closedThrough), self::monthKeeps($document, $closedThrough, $date)),
                    'The books are closed through '.Dates::words((string) $closedThrough).'. Date the void after it.',
                ],
                default => [$refusal->sentence, null],
            };
            $problems->add($words, self::VOID[$refusal->reason] ?? null, $short, lead: self::refundInTheWay($refusal, $document) ?? $atTheBank[$index] ?? null);
        }
    }

    /**
     * The refund a void's refusal begins with ("Refund 7 (May 24, 2027, $69.60) refunds Expense 4. ..."), to link to; or null.
     *
     * @return array{text: string, href: string}|null
     */
    public static function refundInTheWay(Refusal $refusal, Expense|Transfer|VendorBill|BillPayment|VendorCredit|VendorCreditRefund $document): ?array
    {
        if ($refusal->reason !== Reasons::REFUND_NAMES_EXPENSE || ! $document instanceof Expense) {
            return null;
        }

        $refund = $document->refunds->first(static fn (Expense $refund): bool => str_starts_with($refusal->sentence, "{$refund->label()} "));

        return $refund === null ? null : ['text' => $refund->label(), 'href' => route('expenses.show', $refund)];
    }

    /** "3020 Owner's draws is equity: this line is not an expense." for an account that is not one, or null. */
    public static function lineKind(?LedgerAccount $account): ?string
    {
        return $account === null || $account->type === 'expense' ? null : self::account($account).' is '.self::kind($account).': this line is not an expense.';
    }

    /** lineKind(), but for a sales tax payment's own line: "Tax collected, paid over." */
    public static function documentLineKind(string $kind, ?LedgerAccount $account): ?string
    {
        return $kind === Expense::KIND_SALES_TAX_PAYMENT && $account?->role === 'sales_tax_payable' ? 'Tax collected, paid over.' : self::lineKind($account);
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

    /** Where a row of the expenses list links to: its own page, a payment of bills' and a refund of a vendor's credit's among the bills'. */
    public static function page(string $kind, int $id): string
    {
        return match ($kind) {
            BillPayment::DOCUMENT_TYPE => route('expenses.bills.payments.show', $id),
            VendorCreditRefund::DOCUMENT_TYPE => route('expenses.bills.refunds.show', $id),
            default => route('expenses.show', $id),
        };
    }

    /** Whether receipts can be kept with a kind of the expenses list: not with a payment of bills or a refund of a vendor's credit. */
    public static function takesReceipts(string $kind): bool
    {
        return ! BillMoney::isKind($kind);
    }

    /** "expense", "refund", "sales tax payment", "transfer": a document in a sentence. */
    public static function noun(Expense|Transfer $document): string
    {
        return match ($document instanceof Transfer ? Transfer::DOCUMENT_TYPE : $document->kind) {
            Transfer::DOCUMENT_TYPE => 'transfer',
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

    /** "2010 Credit card owed falls", "1010 Checking rises": how an amount (plus a debit) changes an account. */
    public static function changes(LedgerAccount $account, int $amount): string
    {
        return (string) preg_replace(['/ up$/', '/ down$/'], [' rises', ' falls'], self::moves($account, $amount));
    }

    /** "May", or "May 2026" when it is another year than the other date's. */
    public static function month(string $date, string $beside): string
    {
        return Dates::parse($date)->format(substr($date, 0, 4) === substr($beside, 0, 4) ? 'F' : 'F Y');
    }

    /** The field a refusal belongs to: a line's own where it names one. */
    private static function field(Refusal $refusal, int $row, string $kind): ?string
    {
        $field = self::FORM[$refusal->reason] ?? null;
        // A tax payment's own amount is the tax paid over: its total is worked out.
        $ofTheTax = $kind === Expense::KIND_SALES_TAX_PAYMENT && $refusal->line === null
            && in_array($refusal->reason, [Reasons::AMOUNT_INVALID, Reasons::AMOUNT_NOT_ABOVE_ZERO, Reasons::AMOUNT_TOO_LARGE, Reasons::NO_LINES], true);

        return match (true) {
            $ofTheTax => 'x-over',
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
        $kind = self::KIND[$form->kind];

        // The tax paid over and the total are the service's own sentences.
        if ($form->kind === Expense::KIND_SALES_TAX_PAYMENT && $refusal->line === null && in_array($refusal->reason, [Reasons::AMOUNT_INVALID, Reasons::NO_LINES], true)) {
            return [$refusal->sentence, $refusal->reason === Reasons::NO_LINES ? $kind['where'] : null];
        }

        return match ($refusal->reason) {
            Reasons::DATE_INVALID => ['Enter the date as a whole date, such as 2027-05-07.', null],
            Reasons::DATE_IN_CLOSED_BOOKS => self::closed($kind['a'], $kind['the'], $form->date, (string) $closedThrough),
            Reasons::ACCOUNT_NOT_MONEY => $form->money === '' ? ["Choose the bank or card account {$kind['account']}.", null] : [$refusal->sentence, null],
            Reasons::AMOUNT_NOT_ABOVE_ZERO => match (true) {
                $form->kind === Expense::KIND_SALES_TAX_PAYMENT => [str_starts_with($refusal->sentence, 'The tax') ? $refusal->sentence : 'The payment comes to '.Settling::words($form->taxTotals()['total']).'. It must be above $0.00.', null],
                $form->amount === '' => ["Enter the amount of the {$kind['amount']}.", null],
                default => ["The amount of the {$kind['amount']} must be above \$0.00.", null],
            },
            Reasons::REFUND_OVER_EXPENSE => [$refusal->sentence, self::moreThanLeft($form)],
            Reasons::TAX_PAYMENT_OVER_PAYABLE => [$refusal->sentence, self::moreThanHeld($form)],
            Reasons::NO_LINES => ["The {$kind['amount']} has no line. Choose an account and give an amount on line 1.", $kind['where']],
            Reasons::LINES_NOT_EQUAL_AMOUNT => [$refusal->sentence.' Change a line, or the amount, so they agree.', self::shortOf($form->placed()['left'] ?? 0, $kind['amount'])],
            Reasons::UNKNOWN_ACCOUNT => ["Line {$row} has no account. Choose one.", 'Choose an account.'],
            Reasons::AMOUNT_INVALID => ["Line {$row} has no amount. Give it one, or remove the line.", 'Enter an amount.'],
            Reasons::ZERO_LINE => ["Line {$row} is \$0.00. A line may be a minus, but never \$0.00: remove line {$row}, or give it an amount.", 'A line can\'t be $0.00. Remove it, or give it an amount.'],
            Reasons::TOO_LONG => [$refusal->line === null ? $refusal->sentence : str_replace('A line\'s memo', "Line {$row}'s memo", $refusal->sentence), null],
            Reasons::PAYABLES_NEEDS_VENDOR => ["Line {$row} is on {$name}, which is kept by vendor. Choose the vendor whose bill this pays.", "A line on {$name} needs the vendor it pays."],
            Reasons::PAYABLES_ONLY_THROUGH_BILLS => [$refusal->sentence, "{$name} moves only through bills. Choose another account."],
            Reasons::RETIRED_ACCOUNT => self::retired($account, $refusal),
            Reasons::ACCOUNT_NOT_ALLOWED_ON_EXPENSE => self::notAllowed($account, $refusal, $form->rows[$row - 1]['amount']),
            default => [$refusal->sentence, null],
        };
    }

    /** @return array{0: string, 1: string} a date in closed books, in the summary's words and the field's */
    private static function closed(string $a, string $the, string $date, string $through): array
    {
        return [
            sprintf('The books are closed through %s, so %s can\'t be dated %s. Date it on a day after %s, or reopen %s first.', Dates::words($through), $a, Dates::words($date), Dates::words($through), self::month($date, $through)),
            'The books are closed through '.Dates::words($through).". Date {$the} after it.",
        ];
    }

    /** "The lines are $0.01 short of the payment." */
    private static function shortOf(int $left, string $amount): string
    {
        return $left > 0 ? 'The lines are '.Settling::words($left)." short of the {$amount}." : 'The lines are '.Settling::words(-$left)." more than the {$amount}.";
    }

    /** "More than Expense 4 can take back, $418.60." */
    private static function moreThanLeft(ExpenseForm $form): ?string
    {
        $expense = Expense::query()->find((int) $form->more['refunds']);

        return $expense === null ? null : "More than {$expense->label()} can take back, ".Settling::words(app(VendorRefunds::class)->leftToRefund($expense)).'.';
    }

    /** "More than 2200 holds on July 15, 2027, by $1.65." */
    private static function moreThanHeld(ExpenseForm $form): ?string
    {
        $payable = SalesTaxPayments::payable();

        return $payable === null || ! Dates::isDate($form->date) ? null
            : "More than {$payable->code} holds on ".Dates::words($form->date).', by '.Settling::words($form->taxTotals()['over'] - max(0, SalesTaxPayments::holds($payable, $form->date))).'.';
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
    private static function monthKeeps(Expense|Transfer $document, ?string $closedThrough, string $date): string
    {
        $dated = self::dated($document);
        $lowers = $document instanceof Expense && $document->kind !== Expense::KIND_VENDOR_REFUND;

        return $closedThrough === null || $dated > $closedThrough ? '' : sprintf(': %s keeps the %s, and the void %s the month it is dated', self::month($dated, $date), Settling::words($document->amount_minor), $lowers ? 'lowers' : 'counts in');
    }

    /** A document's own date. */
    public static function dated(Expense|Transfer $document): string
    {
        return Dates::plain((string) ($document instanceof Transfer ? $document->transfer_date : $document->expense_date));
    }
}
