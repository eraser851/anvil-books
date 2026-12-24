<?php

namespace App\Banking;

use Anvil\Platform\Statements\AccountStatement;
use Anvil\Platform\Statements\Csv\CsvAnswers;
use Anvil\Platform\Statements\ReadLimits;
use Anvil\Platform\Statements\StatementFile;
use Anvil\Platform\Statements\StatementLine;
use Anvil\Platform\Statements\StatementReader;
use Anvil\Platform\Statements\StatementRefusal;
use App\Ledger\Reasons;
use App\Ledger\Refusal;
use App\Ledger\Refused;
use App\Models\BankAccount;
use App\Models\LedgerAccount;
use App\Support\BooksSettings;
use InvalidArgumentException;

/**
 * Reads a statement file for one bank or card account (the bank import plan's
 * sections B and C): the shared reader's work, then what only Books can say:
 * that the statement is of the account's kind and in the books' currency, that
 * its number is not another account's, and which way its signs go.
 *
 * It reads bank_accounts, plainly, and writes nothing. A file it refuses is
 * refused whole.
 */
final class StatementIntake
{
    public const MAX_BYTES = 5242880;

    public const MAX_LINES = 20000;

    /** bank_accounts.sign_answer: in the account's CSV files a purchase is below zero, as in the ledger. */
    public const PURCHASE_MINUS = 'minus';

    /** A purchase is above zero, so every sign is turned. */
    public const PURCHASE_PLUS = 'plus';

    /** The reader's reasons as Books names them; the bank fixture's names where it has one. */
    private const REASONS = [
        StatementRefusal::TOO_LARGE => Reasons::FILE_TOO_LARGE,
        StatementRefusal::EMPTY => Reasons::FILE_EMPTY,
        StatementRefusal::PDF => Reasons::FILE_IS_A_PDF,
        StatementRefusal::NOT_TEXT => Reasons::FILE_NOT_TEXT,
        StatementRefusal::ENCODING => Reasons::FILE_ENCODING,
        StatementRefusal::WEB_PAGE => Reasons::FILE_IS_A_WEB_PAGE,
        StatementRefusal::NOT_A_STATEMENT => Reasons::FILE_NOT_A_STATEMENT,
        StatementRefusal::TOO_COMPLEX => Reasons::FILE_TOO_COMPLEX,
        StatementRefusal::TOO_MANY_LINES => Reasons::FILE_TOO_MANY_LINES,
        StatementRefusal::SIGN_ON_ERROR => Reasons::FILE_SIGN_ON_ERROR,
        StatementRefusal::CUT_SHORT => Reasons::FILE_CUT_SHORT,
        StatementRefusal::DAMAGED => Reasons::FILE_DAMAGED,
        StatementRefusal::INVESTMENT_ONLY => Reasons::FILE_INVESTMENTS_ONLY,
        StatementRefusal::STATEMENT_FAILED => Reasons::FILE_STATEMENT_FAILED,
        StatementRefusal::NO_STATEMENT => Reasons::FILE_NO_STATEMENT,
        StatementRefusal::NO_ACCOUNT_NUMBER => Reasons::FILE_NO_ACCOUNT_NUMBER,
        StatementRefusal::NO_LINES => Reasons::FILE_NO_LINES,
        StatementRefusal::QUOTE_NOT_CLOSED => Reasons::FILE_QUOTE_NOT_CLOSED,
        StatementRefusal::TOO_MANY_CELLS => Reasons::FILE_TOO_MANY_CELLS,
        StatementRefusal::DATE_NOT_READ => Reasons::DATE_NOT_READ,
        StatementRefusal::AMOUNT_NOT_READ => Reasons::AMOUNT_NOT_READ,
    ];

    public function __construct(
        private readonly StatementReader $reader,
        private readonly BooksSettings $settings,
    ) {}

    /** @throws Refused */
    public function read(LedgerAccount $account, string $bytes, ImportChoices $choices): ReadStatement
    {
        $settings = BankAccount::query()->where('account_id', $account->id)->first();
        $kept = self::keptColumns($settings);
        $limits = new ReadLimits(self::MAX_BYTES, self::MAX_LINES);
        $file = $this->reader->read($bytes, $limits, $this->settings->currency(), $choices->columns ?? $kept);

        // The bank changed how it writes its dates, say, under the same headings: the kept answers no longer read the
        // file. Read it as a first one, so that they can be answered anew and no file is refused for an old answer.
        if ($file instanceof StatementRefusal && $choices->columns === null && $kept !== null) {
            $file = $this->reader->read($bytes, $limits, $this->settings->currency(), null);
        }

        if ($file instanceof StatementRefusal) {
            throw new Refused([Refusal::of(self::REASONS[$file->reason], self::sentence($file), $file->fileLine)]);
        }

        if ($file->csv !== null) {
            return $this->csv($account, $file, $choices, $settings, $kept);
        }

        return $this->ofx($account, $file, $choices, $settings);
    }

    /** The CSV answers kept for an account, or null when there are none that can be read. */
    public static function keptColumns(?BankAccount $settings): ?CsvAnswers
    {
        try {
            return $settings?->csv_answers === null ? null : CsvAnswers::fromArray($settings->csv_answers);
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    private function csv(LedgerAccount $account, StatementFile $file, ImportChoices $choices, ?BankAccount $settings, ?CsvAnswers $kept): ReadStatement
    {
        $reading = $file->csv ?? throw new \LogicException('A CSV file has its reading.');

        // Answers given for other headings than the file's were not used: ask, never go on by a guess the person did not see.
        if ($file->needsAnswers() || ($choices->columns !== null && ! $reading->answered)) {
            return new ReadStatement($file->format, [ReadStatement::COLUMNS], csv: $reading, leftOut: $file->leftOut);
        }

        // The kept answer about signs belongs to the kept columns, so another download of the same card is asked about again.
        $columns = $reading->columns;
        $keptSigns = $kept?->fits($columns->headings, $columns->hasHeadings) === true ? $settings?->sign_answer : null;
        $turned = $choices->signsTurned ?? ($keptSigns === null ? null : $keptSigns === self::PURCHASE_PLUS);
        $inDoubt = $account->subtype === 'credit_card' && $columns->amount !== null;

        return $this->lines($file, $file->statements, $turned, $inDoubt, $inDoubt && $turned === null ? [ReadStatement::SIGNS] : []);
    }

    /** @throws Refused */
    private function ofx(LedgerAccount $account, StatementFile $file, ImportChoices $choices, ?BankAccount $settings): ReadStatement
    {
        // A file may give one account's statement in parts.
        $groups = [];

        foreach ($file->statements as $statement) {
            $groups[(string) FileAccount::of($statement)?->key][] = $statement;
        }

        $groups = array_values($groups);
        $kind = $account->subtype === 'credit_card' ? AccountStatement::CARD : AccountStatement::BANK;
        $fitting = array_filter($groups, static fn (array $group): bool => $group[0]->kind === $kind);
        $accounts = array_map(static fn (int $index): array => self::listed($index + 1, $groups[$index], $kind), array_keys($groups));

        if ($fitting === []) {
            throw self::ofAnotherKind($account);
        }

        $chosen = count($groups) === 1 ? $groups[0] : ($groups[($choices->account ?? 0) - 1] ?? null);

        if ($chosen === null) {
            return new ReadStatement($file->format, [ReadStatement::ACCOUNT], $accounts, leftOut: $file->leftOut);
        }

        if ($chosen[0]->kind !== $kind) {
            throw self::ofAnotherKind($account);
        }

        $this->refuseWhatIsNotTaken($chosen);

        $fileAccount = FileAccount::of($chosen[0]);
        $owner = $fileAccount === null ? null : BankAccount::query()->with('account')->where('file_key', $fileAccount->key)->first();

        if ($owner !== null && $owner->account_id !== $account->id) {
            throw Refused::because(Reasons::FILE_OF_ANOTHER_ACCOUNT, sprintf(
                'This file is for %s, which is %s %s in your books. Choose that account, or another file.',
                $fileAccount?->lastFour === null ? 'another account' : "the account ending {$fileAccount->lastFour}",
                $owner->account->code,
                $owner->account->name,
            ));
        }

        $debits = array_filter(array_merge(...array_column($chosen, 'lines')), static fn (StatementLine $line): bool => $line->type === 'DEBIT' && $line->amountMinor !== 0);
        $inDoubt = $debits !== [] && array_filter($debits, static fn (StatementLine $line): bool => $line->amountMinor < 0) === [];

        return $this->lines($file, $chosen, $choices->signsTurned, $inDoubt, [
            ...($inDoubt && $choices->signsTurned === null ? [ReadStatement::SIGNS] : []),
            ...($owner === null ? [ReadStatement::CONFIRM] : []),
        ], $accounts, $fileAccount, $owner === null ? $settings?->last_four : null);
    }

    /**
     * @param  list<AccountStatement>  $statements  of one account
     * @param  list<string>  $asks
     * @param  list<array{number: int, kind: string|null, type: string|null, last_four: string|null, lines: int, first_date: string|null, last_date: string|null, fits: bool}>  $accounts
     */
    private function lines(StatementFile $file, array $statements, ?bool $turned, bool $inDoubt, array $asks, array $accounts = [], ?FileAccount $fileAccount = null, ?string $keptLastFour = null): ReadStatement
    {
        $turned ??= false;
        $all = array_merge(...array_column($statements, 'lines'));
        $moved = array_values(array_filter($all, static fn (StatementLine $line): bool => $line->amountMinor !== 0));
        $balance = null;

        foreach ($statements as $statement) {
            if ($statement->balanceMinor !== null && ($balance === null || (string) $statement->balanceDate >= (string) $balance->balanceDate)) {
                $balance = $statement;
            }
        }

        return new ReadStatement(
            $file->format,
            $asks,
            $accounts,
            $fileAccount,
            $keptLastFour,
            $file->csv,
            $inDoubt,
            $turned,
            array_slice($all, 0, 5),
            $asks === [] ? array_map(static fn (StatementLine $line): IncomingLine => IncomingLine::ofFile($line, $turned), $moved) : [],
            count($all) - count($moved),
            $balance?->balanceMinor === null ? null : ($turned ? -$balance->balanceMinor : $balance->balanceMinor),
            $balance?->balanceDate,
            $file->leftOut,
        );
    }

    /**
     * @param  list<AccountStatement>  $statements
     *
     * @throws Refused a currency that is not the books', or a line that takes back or replaces an earlier one
     */
    private function refuseWhatIsNotTaken(array $statements): void
    {
        $books = $this->settings->currency();

        foreach ($statements as $statement) {
            if ($statement->currency !== null && $statement->currency !== $books) {
                throw Refused::because(Reasons::FILE_OTHER_CURRENCY, "This file is in another currency than your books, which are in {$books}. Choose a file in {$books}.");
            }

            foreach ($statement->lines as $line) {
                if ($line->currency !== null && $line->currency !== $books) {
                    throw new Refused([Refusal::of(Reasons::FILE_OTHER_CURRENCY, "Transaction {$line->number} of this file is in another currency than your books, which are in {$books}. The whole file is left out.", $line->fileLine)]);
                }

                if ($line->correction !== null) {
                    throw new Refused([Refusal::of(Reasons::FILE_CORRECTS_LINES, "Transaction {$line->number} of this file changes or takes back an earlier one, which is not read. Download the account as CSV instead, or type the lines.", $line->fileLine)]);
                }
            }
        }
    }

    /**
     * @param  list<AccountStatement>  $group
     * @return array{number: int, kind: string|null, type: string|null, last_four: string|null, lines: int, first_date: string|null, last_date: string|null, fits: bool}
     */
    private static function listed(int $number, array $group, string $kind): array
    {
        $dates = array_column(array_merge(...array_column($group, 'lines')), 'date');

        return [
            'number' => $number,
            'kind' => $group[0]->kind,
            'type' => $group[0]->account?->type,
            'last_four' => FileAccount::of($group[0])?->lastFour,
            'lines' => count($dates),
            'first_date' => $dates === [] ? null : min($dates),
            'last_date' => $dates === [] ? null : max($dates),
            'fits' => $group[0]->kind === $kind,
        ];
    }

    private static function ofAnotherKind(LedgerAccount $account): Refused
    {
        return Refused::because(Reasons::FILE_OF_ANOTHER_KIND, sprintf(
            $account->subtype === 'credit_card'
                ? 'This file is a bank account\'s statement, and %s %s is a card. Choose the account it is for.'
                : 'This file is a credit card\'s statement, and %s %s is a bank account. Choose the card it is for.',
            $account->code,
            $account->name,
        ));
    }

    /** The reader's sentence, but where the page says more: the limit in megabytes, and what could not be read. */
    private static function sentence(StatementRefusal $refusal): string
    {
        $what = match ($refusal->reason) {
            StatementRefusal::DATE_NOT_READ => 'a date',
            StatementRefusal::AMOUNT_NOT_READ => 'an amount',
            default => null,
        };

        return match (true) {
            $refusal->reason === StatementRefusal::TOO_LARGE => 'This file is over 5 MB, the most that is read. Download a shorter period.',
            $what !== null && (string) $refusal->text !== '' && $refusal->fileLine !== null => sprintf('Line %d of the file has %s that can\'t be read: "%s". Nothing was brought in.', $refusal->fileLine, $what, $refusal->text),
            default => $refusal->sentence(),
        };
    }
}
