<?php

namespace App\Banking;

use Anvil\Core\Clock;
use App\Expenses\ExpenseAccounts;
use App\History\Action;
use App\History\History;
use App\Invoicing\RequestKeys;
use App\Invoicing\SettlementForms;
use App\Ledger\Dates;
use App\Ledger\Numbering;
use App\Ledger\Reasons;
use App\Ledger\Refusal;
use App\Ledger\Refused;
use App\Models\BankAccount;
use App\Models\BankImport;
use App\Models\BankImportRemoval;
use App\Models\BankLine;
use App\Models\BankStart;
use App\Models\LedgerAccount;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Bringing in the bank's lines (the bank import plan's sections B to D): from
 * a statement file, or typed by hand; and taking an import off whole. A bank
 * line is evidence: nothing here posts, and no balance in the books moves.
 *
 * A file goes through these steps, each a page of its own later on:
 *  - offer(): it is read once and refused, or put to wait (WaitingFiles);
 *  - preview(): what must be asked of the person, or every line in its group;
 *  - confirmAccount(): "Yes, this is the account ending 4410";
 *  - import(): its new lines come in, and it stops waiting; or cancel().
 *
 * Every write is one database transaction, all or nothing (the caller's when
 * one is open): the ledger's writer lock first and only, then the request key,
 * read plainly, then everything else, plainly under that lock. So two imports
 * of one account happen one after the other, and the second counts the lines
 * the first brought in. The file is read, and its lines sorted, again under
 * the lock: what the page showed is never what is written from.
 */
final class BankImports
{
    public const TYPED_LINES_LIMIT = 100;

    public const DESCRIPTION_LIMIT = 200;

    public const FILE_NAME_LIMIT = 255;

    public const REASON_LIMIT = 200;

    /** Rows written by one statement: under every engine's limit of values. */
    private const CHUNK = 500;

    public function __construct(
        private readonly Numbering $numbering,
        private readonly StatementIntake $intake,
        private readonly BankLineReading $reading,
        private readonly BankStartReading $starts,
        private readonly WaitingFiles $waiting,
    ) {}

    /**
     * Take a file for an account. It is read before it is put anywhere, so of
     * a file that is refused nothing is kept.
     *
     * @throws Refused
     */
    public function offer(int $accountId, string $fileName, string $bytes): WaitingFile
    {
        $this->waiting->sweep();
        [$account] = $this->accountAndStart($accountId);
        $named = $this->intake->read($account, $bytes, new ImportChoices)->fileAccount;
        $name = self::tidyName($fileName);

        return $this->waiting->put($account->id, $named?->hideIn($name) ?? $name, $bytes);
    }

    /**
     * What the file still needs, or what importing it would do. Writes and
     * locks nothing. A file that turns out to be refused (an amount that can't
     * be read once its columns are known) stops waiting.
     *
     * @throws Refused
     */
    public function preview(string $waitingId, ImportChoices $choices = new ImportChoices, ImportTicks $ticks = new ImportTicks): ImportPreview
    {
        $file = $this->waiting->find($waitingId) ?? throw Refused::because(Reasons::FILE_NOT_WAITING);
        [$account, $start] = $this->accountAndStart($file->accountId);
        $read = $this->readOrForget($file, $account, $choices);
        $sorted = $this->reading->sort($start, $read->lines);

        return new ImportPreview($file, $read, $sorted, $ticks->apply($sorted)[1]);
    }

    /**
     * Keep which account the bank means by the file's number: its digest and
     * its last four characters. Kept at once, whether or not a line comes in
     * (R5). It takes the place of a number kept before.
     *
     * @throws Refused
     */
    public function confirmAccount(string $waitingId, ImportChoices $choices = new ImportChoices): void
    {
        $file = $this->waiting->find($waitingId) ?? throw Refused::because(Reasons::FILE_NOT_WAITING);

        DB::transaction(function () use ($file, $choices): void {
            $this->numbering->holdLedger();
            [$account] = $this->accountAndStart($file->accountId);
            $named = $this->readOrForget($file, $account, $choices)->fileAccount ?? throw Refused::because(Reasons::FILE_NEEDS_ANSWERS);

            $this->remember($account, ['file_key' => $named->key, 'last_four' => $named->lastFour]);
        });
    }

    /**
     * Take back a "Yes, this is the account" that was wrong: the number's
     * digest and last four go, and the next file for the account is asked
     * about again. Its CSV answers stay, and so does every line brought in.
     * Harmless when no number is kept.
     */
    public function forgetFileAccount(int $accountId): void
    {
        DB::transaction(function () use ($accountId): void {
            $this->numbering->holdLedger();
            $this->remember(LedgerAccount::query()->findOrFail($accountId), ['file_key' => null, 'last_four' => null], Action::BANK_ACCOUNT_NUMBER_FORGOTTEN);
        });
    }

    /**
     * Bring in the file's lines: the new ones that are not unticked, and what
     * is ticked. The same form again answers with the first import. When no
     * line comes in, nothing is written at all (R5). Either way the file stops
     * waiting.
     *
     * @throws Refused nothing was written; the file still waits, unless it is the file that is refused
     */
    public function import(string $waitingId, ImportChoices $choices, ImportTicks $ticks, string $requestKey): ImportResult
    {
        $file = $this->waiting->find($waitingId);

        $result = $this->once($requestKey, function () use ($file, $choices, $ticks, $requestKey): ImportResult {
            $file ?? throw Refused::because(Reasons::FILE_NOT_WAITING);
            [$account, $start] = $this->accountAndStart($file->accountId);
            $read = $this->readOrForget($file, $account, $choices);

            if ($read->asks !== []) {
                throw Refused::because(Reasons::FILE_NEEDS_ANSWERS);
            }

            $result = $this->write($account, $start, $read, $ticks, $requestKey, [
                'file_name' => $read->fileAccount?->hideIn($file->name) ?? $file->name, 'size_bytes' => strlen($file->bytes), 'sha256' => hash('sha256', $file->bytes),
            ]);

            if ($result->import !== null && $read->csv !== null) {
                $this->remember($account, [
                    'csv_answers' => $read->csv->columns->toArray(),
                    'sign_answer' => $read->turned ? StatementIntake::PURCHASE_PLUS : ($read->signsInDoubt ? StatementIntake::PURCHASE_MINUS : null),
                ]);
            }

            return $result;
        });

        // Once it is certain: a transaction of the caller's may still be undone.
        DB::afterCommit(fn () => $this->waiting->forget($waitingId));

        return $result;
    }

    /** Put a waiting file away without importing it. Harmless when it is gone. */
    public function cancel(string $waitingId): void
    {
        if ($this->waiting->find($waitingId) !== null) {
            $this->waiting->forget($waitingId);
        }
    }

    /**
     * What typing these lines would do. $lines: [['date' => 'YYYY-MM-DD',
     * 'description' => string, 'check_number' => ?string, 'amount_minor' =>
     * int, with the ledger's sign], ...]; a row left empty is passed over.
     *
     * @param  array<array-key, mixed>  $lines
     *
     * @throws Refused
     */
    public function previewTyped(int $accountId, array $lines, ImportTicks $ticks = new ImportTicks): ImportPreview
    {
        [$account, $start] = $this->accountAndStart($accountId);
        $sorted = $this->reading->sort($start, $this->typed($account, $start, $lines));

        return new ImportPreview(null, self::ofTyped($sorted), $sorted, $ticks->apply($sorted)[1]);
    }

    /**
     * Bring in lines typed from a statement: one import of the format "typed",
     * its lines sorted as a file's are. One that is here, or looks like one
     * that is, comes in only when it is ticked.
     *
     * @param  array<array-key, mixed>  $lines  as previewTyped() takes them
     *
     * @throws Refused nothing was written
     */
    public function type(int $accountId, array $lines, ImportTicks $ticks, string $requestKey): ImportResult
    {
        return $this->once($requestKey, function () use ($accountId, $lines, $ticks, $requestKey): ImportResult {
            [$account, $start] = $this->accountAndStart($accountId);

            return $this->write($account, $start, new ReadStatement('typed', [], lines: $this->typed($account, $start, $lines)), $ticks, $requestKey);
        });
    }

    /**
     * Take an import off whole. Its rows stay and stop counting, and the file
     * can be read again. One already off stays as it was taken off, and that
     * removal is returned, so the form needs no key (R11).
     *
     * @throws Refused nothing was written
     */
    public function takeOff(BankImport|int $import, ?string $reason): BankImportRemoval
    {
        $id = $import instanceof BankImport ? $import->id : $import;
        $reason = SettlementForms::text($reason);

        try {
            return DB::transaction(function () use ($id, $reason): BankImportRemoval {
                $this->numbering->holdLedger();
                $import = BankImport::query()->findOrFail($id);
                $existing = $this->removalOf($id);

                if ($existing !== null) {
                    return $existing;
                }

                $refusals = $this->whyItStays($import);

                if ($reason === null) {
                    $refusals[] = Refusal::of(Reasons::REASON_REQUIRED, 'Say why the import is taken off.');
                } elseif (mb_strlen($reason) > self::REASON_LIMIT) {
                    $refusals[] = Refusal::of(Reasons::TOO_LONG, 'The reason is at most '.self::REASON_LIMIT.' characters.');
                }

                if ($refusals !== []) {
                    throw new Refused($refusals);
                }

                $removal = BankImportRemoval::query()->create([
                    'bank_import_id' => $id, 'reason' => $reason, 'removed_at' => Clock::utc(), 'removed_by' => auth()->id(),
                ]);

                History::record(Action::BANK_IMPORT_TAKEN_OFF, Action::SUBJECT_BANK_IMPORT, $id, null, [
                    'account_id' => $import->account_id, 'lines' => $import->new_count, 'reason' => $reason,
                ]);

                return $removal;
            });
        } catch (UniqueConstraintViolationException $collision) {
            return $this->removalOf($id) ?? throw $collision;
        }
    }

    /** The import a form already made, if any, taken off since or not (a plain read, under the ledger's lock). */
    public function byRequestKey(string $requestKey): ?BankImport
    {
        return BankImport::query()->where('request_key', $requestKey)->first();
    }

    /**
     * @param  Closure(): ImportResult  $write
     *
     * @throws Refused
     */
    private function once(string $requestKey, Closure $write): ImportResult
    {
        RequestKeys::require($requestKey);

        try {
            return DB::transaction(function () use ($requestKey, $write): ImportResult {
                $this->numbering->holdLedger();
                $existing = $this->byRequestKey($requestKey);

                return $existing === null ? $write() : ImportResult::of($existing);
            });
        } catch (UniqueConstraintViolationException $collision) {
            $existing = $this->byRequestKey($requestKey) ?? throw $collision;

            return ImportResult::of($existing);
        }
    }

    /**
     * @return array{0: LedgerAccount, 1: BankStart}
     *
     * @throws Refused not a bank or card account, or one with no bank start: nothing says yet which lines the books hold
     */
    private function accountAndStart(int $accountId): array
    {
        $account = LedgerAccount::query()->find($accountId);

        if ($account === null || ! ExpenseAccounts::isMoney($account)) {
            throw Refused::because(Reasons::ACCOUNT_NOT_MONEY, 'Choose a bank or card account that is in the chart and not retired.');
        }

        return [$account, $this->starts->standing($account->id) ?? throw Refused::because(
            Reasons::NO_BANK_START,
            "{$account->code} {$account->name} has no bank start yet. Give one first: it says from which day the bank's lines are kept.",
        )];
    }

    /**
     * Read a file that waits. One that is refused waits no longer.
     *
     * @throws Refused
     */
    private function readOrForget(WaitingFile $file, LedgerAccount $account, ImportChoices $choices): ReadStatement
    {
        try {
            return $this->intake->read($account, $file->bytes, $choices);
        } catch (Refused $refused) {
            $this->waiting->forget($file->id);

            throw $refused;
        }
    }

    /**
     * The typed rows as lines, numbered as they stand on the form.
     *
     * @param  array<array-key, mixed>  $rows
     * @return list<IncomingLine>
     *
     * @throws Refused every fault of every row
     */
    private function typed(LedgerAccount $account, BankStart $start, array $rows): array
    {
        if (count($rows) > self::TYPED_LINES_LIMIT) {
            throw Refused::because(Reasons::TOO_MANY_LINES, 'Type at most '.self::TYPED_LINES_LIMIT.' lines at a time.');
        }

        $through = $this->reading->reconciledThrough($account->id);
        $lines = [];
        $refusals = [];

        foreach (array_values($rows) as $index => $row) {
            $row = is_array($row) ? $row : [];
            $number = $index + 1;
            $date = SettlementForms::text($row['date'] ?? null);
            $description = SettlementForms::text($row['description'] ?? null);
            $checkNumber = SettlementForms::text($row['check_number'] ?? null);
            $typedAmount = $row['amount_minor'] ?? null;

            if ($date === null && $description === null && $checkNumber === null && ($typedAmount === null || $typedAmount === '')) {
                continue;
            }

            $amount = SettlementForms::integer($typedAmount);
            $wrong = [];

            $wrong[] = match (true) {
                $date === null || ! Dates::isDate($date) => Refusal::of(Reasons::DATE_INVALID, 'Give the date the bank shows for the line.', $number),
                $date > Clock::date() => Refusal::of(Reasons::BANK_LINE_IN_FUTURE, line: $number),
                $date <= $start->start_date => Refusal::of(Reasons::BEFORE_BANK_START, sprintf('%s %s starts after %s, and its balance on that day already holds this line.', $account->code, $account->name, Dates::words($start->start_date)), $number),
                $through !== null && $date <= $through => Refusal::of(Reasons::DATE_IN_RECONCILED_STATEMENT, sprintf('%s %s is reconciled through %s, so no line dated by then can come in. Undo that statement first.', $account->code, $account->name, Dates::words($through)), $number),
                default => null,
            };
            $wrong[] = match (true) {
                $amount === null => Refusal::of(Reasons::AMOUNT_INVALID, 'Give the line\'s amount, and whether it is money in or money out.', $number),
                $amount === 0 => Refusal::of(Reasons::ZERO_AMOUNT, 'A line is $0.00. Give its amount, or leave the row out.', $number),
                abs($amount) > SettlementForms::AMOUNT_LIMIT => Refusal::of(Reasons::AMOUNT_TOO_LARGE, 'A line is at most $999,999,999,999.99.', $number),
                default => null,
            };
            $wrong[] = match (true) {
                $description === null => Refusal::of(Reasons::DESCRIPTION_REQUIRED, 'Give the bank\'s words for the line, as the statement prints them.', $number),
                mb_strlen($description) > self::DESCRIPTION_LIMIT => Refusal::of(Reasons::TOO_LONG, 'The bank\'s words are at most '.self::DESCRIPTION_LIMIT.' characters.', $number),
                default => null,
            };
            $wrong[] = $checkNumber !== null && mb_strlen($checkNumber) > IncomingLine::CHECK_NUMBER_LIMIT
                ? Refusal::of(Reasons::TOO_LONG, 'A check number is at most '.IncomingLine::CHECK_NUMBER_LIMIT.' characters.', $number)
                : null;
            $wrong = array_values(array_filter($wrong));

            if ($wrong === []) {
                $lines[] = IncomingLine::typed($number, (string) $date, (int) $amount, (string) $description, $checkNumber);
            }

            array_push($refusals, ...$wrong);
        }

        if ($lines === [] && $refusals === []) {
            $refusals[] = Refusal::of(Reasons::NO_LINES, 'Type at least one line.');
        }

        return $refusals === [] ? $lines : throw new Refused($refusals);
    }

    /** @param  list<SortedLine>  $sorted */
    private static function ofTyped(array $sorted): ReadStatement
    {
        return new ReadStatement('typed', [], lines: array_map(static fn (SortedLine $line): IncomingLine => $line->line, $sorted));
    }

    /**
     * Sort the lines as the account is now, and write what comes in. Call it
     * with the ledger held.
     *
     * @param  array<string, mixed>  $file  file_name, size_bytes and sha256; nothing for typed lines
     *
     * @throws Refused
     */
    private function write(LedgerAccount $account, BankStart $start, ReadStatement $read, ImportTicks $ticks, string $requestKey, array $file = []): ImportResult
    {
        [$in, $counts] = $ticks->apply($this->reading->sort($start, $read->lines));

        if ($in === []) {
            return new ImportResult(null, $counts);
        }

        $dates = array_map(static fn (IncomingLine $line): string => $line->date, $read->lines);
        $values = [
            'account_id' => $account->id, 'format' => $read->format, ...$file,
            'first_date' => min($dates), 'last_date' => max($dates),
            'bank_balance_minor' => $read->balanceMinor, 'bank_balance_date' => $read->balanceDate,
            ...$counts->columns(),
        ];

        $import = BankImport::query()->create($values + [
            'id' => (int) BankImport::query()->max('id') + 1,
            'request_key' => $requestKey, 'imported_at' => Clock::utc(), 'imported_by' => auth()->id(),
        ]);

        $next = $this->reading->nextOrdinals($account->id, array_map(static fn (SortedLine $line): string => $line->line->identity, $in));
        $id = (int) BankLine::query()->max('id');

        foreach (array_chunk($in, self::CHUNK) as $some) {
            $rows = [];

            foreach ($some as $sorted) {
                $line = $sorted->line;
                $rows[] = [
                    'id' => ++$id, 'bank_import_id' => $import->id, 'account_id' => $account->id,
                    'line_date' => $line->date, 'amount_minor' => $line->amountMinor,
                    'description' => $line->description, 'memo' => $line->memo, 'check_number' => $line->checkNumber, 'fitid' => $line->fitid,
                    'identity' => $line->identity, 'ordinal' => $next[$line->identity]++, 'flag' => $sorted->flag,
                ];
            }

            BankLine::query()->insert($rows);
        }

        History::record(Action::BANK_IMPORTED, Action::SUBJECT_BANK_IMPORT, $import->id, null, $values);

        return new ImportResult($import, $counts);
    }

    /** @return list<Refusal> why the import cannot be taken off now, none when it can: what takeOff() asks, and its page before the question */
    public function whyItStays(BankImport $import): array
    {
        $start = $this->starts->standing($import->account_id);
        $first = $import->lines()->when($start !== null, static fn ($query) => $query->where('line_date', '>', $start?->start_date))->min('line_date');
        $through = $first === null ? null : $this->reading->reconciledOn($import->account_id, Dates::plain((string) $first));

        // A finished statement holds the lines after the start. Its matches are locked, so "take the match off" would mislead.
        if ($through !== null) {
            return [Refusal::of(Reasons::IMPORT_RECONCILED, sprintf('Lines of this import are on the statement reconciled through %s. Undo that statement first.', Dates::words($through)))];
        }

        $matched = $this->reading->matchedLines($import->id)->count();

        return $matched === 0 ? [] : [Refusal::of(Reasons::IMPORT_HAS_A_MATCH, sprintf(
            '%d of the import\'s %d %s matched. Take %s off first, then the import.',
            $matched,
            $import->new_count,
            $import->new_count === 1 ? 'line is' : 'lines are',
            $matched === 1 ? 'that match' : 'those matches',
        ))];
    }

    private function removalOf(int $importId): ?BankImportRemoval
    {
        return BankImportRemoval::query()->where('bank_import_id', $importId)->first();
    }

    /**
     * Keep something about the account for its next file, with a line of
     * history when it changes. The digest is not in the history, only that the
     * account ends in those four. Call it with the ledger held.
     *
     * @param  array<string, mixed>  $values
     */
    private function remember(LedgerAccount $account, array $values, string $action = Action::BANK_ACCOUNT_REMEMBERED): void
    {
        $settings = BankAccount::query()->where('account_id', $account->id)->first() ?? new BankAccount(['id' => (int) BankAccount::query()->max('id') + 1, 'account_id' => $account->id]);
        $lastFour = $settings->last_four;
        $before = [];
        $after = [];

        foreach ($values as $name => $value) {
            if ($settings->{$name} !== $value) {
                $before[$name] = $settings->{$name};
                $after[$name] = $value;
                $settings->{$name} = $value;
            }
        }

        if ($after === []) {
            return;
        }

        $new = ! $settings->exists;
        $settings->save();

        if (array_key_exists('file_key', $after)) {
            unset($before['file_key'], $after['file_key']);
            $before['last_four'] = $lastFour;
            $after['last_four'] = $settings->last_four;
        }

        History::record($action, Action::SUBJECT_BANK_ACCOUNT, $account->id, $new ? null : $before, $after);
    }

    /**
     * A file's own name, to be shown and kept: no path, no control characters, and cut to its column. A run of nine
     * digits or more, or four groups of four, may be an account's number, which a CSV file does not say: its last four
     * stay. (A date is eight.) A page that names a file that was refused, and so is kept nowhere, asks it too.
     */
    public static function tidyName(string $name): string
    {
        $name = mb_check_encoding($name, 'UTF-8') ? $name : mb_convert_encoding($name, 'UTF-8', 'Windows-1252');
        $name = (string) preg_replace('/^.*[\/\\\\]/su', '', $name);
        $name = trim((string) preg_replace('/[\p{Cc}\p{Cf}]+/u', '', $name));

        $name = (string) preg_replace('/(?<!\d)(?:\d{5,}|\d{4}([ ._-])\d{4}\1\d{4}\1)(\d{4})(?!\d)/', "\u{2026}\$2", $name);

        return $name === '' ? 'statement' : mb_substr($name, 0, self::FILE_NAME_LIMIT);
    }
}
