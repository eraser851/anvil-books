<?php

namespace App\Expenses;

use Anvil\Core\Money;
use App\Invoicing\SettlementForms;
use App\Ledger\Dates;
use App\Ledger\Lock;
use App\Ledger\Reasons;
use App\Ledger\Refusal;
use App\Models\Expense;
use App\Models\LedgerAccount;
use Closure;

/**
 * What the forms of an expense, a vendor refund, a sales tax payment and a
 * transfer share: reading the lines, and the refusals of the date, the money
 * fields and the lines (the expenses plan's section C). Single fields are read as invoicing's forms read them
 * (App\Invoicing\SettlementForms: date(), text(), integer()).
 *
 * Each method gives every refusal it finds, and each reads rows, so a service
 * asks only once it holds the ledger.
 */
final class ExpenseForms
{
    public const REFERENCE_LIMIT = 100;

    public const MEMO_LIMIT = 500;

    public const LINE_MEMO_LIMIT = 255;

    public const LINES_LIMIT = 100;

    /** The largest amount, of a line or a whole payment: a cent below a million million dollars. */
    public const AMOUNT_LIMIT = 99_999_999_999_999;

    /** Each method as a sentence and an entry's memo name it. */
    public const METHOD_WORDS = ['check' => 'check', 'debit_card' => 'debit card', 'card' => 'card', 'bank_transfer' => 'bank transfer', 'cash' => 'cash', 'other' => 'other'];

    public function __construct(private readonly Lock $lock) {}

    /** An id a form may leave out: null when it did, and 0, which no row has, when what it gave is not an id. */
    public static function id(mixed $value): ?int
    {
        return $value === null || $value === '' ? null : (SettlementForms::integer($value) ?? 0);
    }

    /**
     * The form's lines, in its order; a missing or unreadable account or amount is null.
     *
     * @return list<array{account_id: int|null, amount_minor: int|null, memo: string|null}>
     */
    public static function rows(mixed $lines): array
    {
        $rows = [];

        foreach (is_array($lines) ? $lines : [] as $line) {
            $line = is_array($line) ? $line : [];
            $rows[] = [
                'account_id' => SettlementForms::integer($line['account_id'] ?? null),
                'amount_minor' => SettlementForms::integer($line['amount_minor'] ?? null),
                'memo' => SettlementForms::text($line['memo'] ?? null),
            ];
        }

        return $rows;
    }

    /** ", check 1201", ", card", ", 1201" with no method, or nothing with neither: how an entry's memo ends. */
    public static function methodAndReference(?string $method, ?string $reference): string
    {
        $words = implode(' ', array_filter([$method === null ? null : self::METHOD_WORDS[$method], $reference], static fn (?string $word): bool => $word !== null));

        return $words === '' ? '' : ', '.$words;
    }

    /**
     * The lock date and the books' start.
     *
     * @param  string  $what  "an expense", "a refund", "a transfer"
     * @return list<Refusal>
     */
    public function dates(string $date, string $what): array
    {
        $refusals = [];
        $through = $this->lock->closedThrough();
        $booksStart = $this->lock->booksStart();

        if ($through !== null && $date <= $through) {
            $refusals[] = Refusal::of(Reasons::DATE_IN_CLOSED_BOOKS, sprintf('The books are closed through %s, so %s can\'t be dated %s. Date it after %s.', Dates::words($through), $what, Dates::words($date), Dates::words($through)));
        }

        if ($booksStart !== null && $date < $booksStart) {
            $refusals[] = Refusal::of(Reasons::BEFORE_BOOKS_START, sprintf('The books start on %s. Date it on or after that.', Dates::words($booksStart)));
        }

        return $refusals;
    }

    /**
     * The money fields: an amount above zero, a bank or card account not
     * retired, a method from the list when one is given, and the reference and
     * memo not too long.
     *
     * @return list<Refusal>
     */
    public function money(?int $amount, ?int $accountId, ?string $method, ?string $reference, ?string $memo): array
    {
        return [...$this->amount($amount), ...$this->paidThrough($accountId, $method), ...$this->referenceAndMemo($reference, $memo)];
    }

    /** @return list<Refusal> the whole amount: above zero, and not too large */
    public function amount(?int $amount): array
    {
        return match (true) {
            $amount === null || $amount <= 0 => [Refusal::of(Reasons::AMOUNT_NOT_ABOVE_ZERO)],
            $amount > self::AMOUNT_LIMIT => [Refusal::of(Reasons::AMOUNT_TOO_LARGE)],
            default => [],
        };
    }

    /** @return list<Refusal> the account the money leaves or comes into, and the method */
    public function paidThrough(?int $accountId, ?string $method): array
    {
        $refusals = [];

        if (! ExpenseAccounts::isMoney($accountId === null ? null : LedgerAccount::query()->find($accountId))) {
            $refusals[] = Refusal::of(Reasons::ACCOUNT_NOT_MONEY);
        }

        if ($method !== null && ! in_array($method, Expense::METHODS, true)) {
            $refusals[] = Refusal::of(Reasons::METHOD_INVALID, 'The method is check, debit card, card, bank transfer, cash or other.');
        }

        return $refusals;
    }

    /** @return list<Refusal> the reference and memo: not too long */
    public function referenceAndMemo(?string $reference, ?string $memo): array
    {
        $refusals = [];

        if ($reference !== null && mb_strlen($reference) > self::REFERENCE_LIMIT) {
            $refusals[] = Refusal::of(Reasons::TOO_LONG, 'The reference is at most '.self::REFERENCE_LIMIT.' characters.');
        }

        if ($memo !== null && mb_strlen($memo) > self::MEMO_LIMIT) {
            $refusals[] = Refusal::of(Reasons::TOO_LONG, 'The memo is at most '.self::MEMO_LIMIT.' characters.');
        }

        return $refusals;
    }

    /**
     * The lines: at least one and at most LINES_LIMIT (with more, that is the
     * only thing said about them); each on an account a line may name
     * (ExpenseAccounts), with an amount that is not zero (below zero is a
     * discount or a credit on the same payment) and a memo not too long; a
     * line on payables only with a vendor; and, once every amount can be read,
     * adding up to the whole amount exactly. A bill's lines are refused here
     * too, with its own rule for the accounts (App\Bills\BillAccounts).
     *
     * @param  list<array{account_id: int|null, amount_minor: int|null, memo: string|null}>  $rows
     * @param  bool  $needsVendorForPayables  whether the form names no vendor and may go without one
     * @param  string  $what  "payment", "refund", "bill"
     * @param  bool  $inTaxPayment  whether they are a sales tax payment's other lines, whose amount is worked out from them (then $amount is null)
     * @param  (Closure(LedgerAccount|null, int): list<Refusal>)|null  $accountRefusals  why a line may not name an account, when it is not ExpenseAccounts that says
     * @return list<Refusal>
     */
    public function lines(array $rows, ?int $amount, bool $needsVendorForPayables, string $what, bool $inTaxPayment = false, ?Closure $accountRefusals = null): array
    {
        if ($rows === []) {
            return [Refusal::of(Reasons::NO_LINES, "The {$what} has no line. Add at least one.")];
        }

        if (count($rows) > self::LINES_LIMIT) {
            return [Refusal::of(Reasons::TOO_MANY_LINES)];
        }

        $refusals = [];
        $accounts = LedgerAccount::query()->whereIn('id', array_filter(array_column($rows, 'account_id'), static fn (?int $id): bool => $id !== null))->get()->keyBy('id');
        $total = 0;

        foreach ($rows as $index => $row) {
            $line = $index + 1;
            $account = $row['account_id'] === null ? null : $accounts->get($row['account_id']);
            array_push($refusals, ...($accountRefusals === null ? ExpenseAccounts::refusals($account, $line, $inTaxPayment) : $accountRefusals($account, $line)));

            if ($needsVendorForPayables && $account?->role === 'payables') {
                $refusals[] = Refusal::of(Reasons::PAYABLES_NEEDS_VENDOR, null, $line);
            }

            $of = $row['amount_minor'];
            $wrong = match (true) {
                $of === null => Refusal::of(Reasons::AMOUNT_INVALID, "Line {$line} has no amount that can be read.", $line),
                $of === 0 => Refusal::of(Reasons::ZERO_LINE, null, $line),
                abs($of) > self::AMOUNT_LIMIT => Refusal::of(Reasons::AMOUNT_TOO_LARGE, null, $line),
                default => null,
            };

            if ($wrong !== null) {
                $refusals[] = $wrong;
            }

            // A line of zero adds nothing; one that cannot be read, or is too large, leaves nothing to compare.
            $total = $total === null || ($wrong !== null && $of !== 0) ? null : $total + $of;

            if ($row['memo'] !== null && mb_strlen($row['memo']) > self::LINE_MEMO_LIMIT) {
                $refusals[] = Refusal::of(Reasons::TOO_LONG, 'A line\'s memo is at most '.self::LINE_MEMO_LIMIT.' characters.', $line);
            }
        }

        if ($total !== null && $amount !== null && $amount > 0 && $amount <= self::AMOUNT_LIMIT && $total !== $amount) {
            $refusals[] = Refusal::of(Reasons::LINES_NOT_EQUAL_AMOUNT, sprintf(
                'The lines add up to %s, %s %s than the %s of %s.',
                Money::ofMinor($total)->format(),
                Money::ofMinor(abs($amount - $total))->format(),
                $total < $amount ? 'less' : 'more',
                $what,
                Money::ofMinor($amount)->format(),
            ));
        }

        return $refusals;
    }
}
