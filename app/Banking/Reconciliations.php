<?php

namespace App\Banking;

use Anvil\Core\Clock;
use Anvil\Core\Money;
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
use App\Models\BankStart;
use App\Models\LedgerAccount;
use App\Models\Reconciliation;
use App\Models\ReconciliationUndo;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Finishing a bank's statement, and undoing the latest (the bank import plan's
 * section I, T16 to T18). It posts nothing, so it works in closed books.
 *
 * A statement is finished when every bank line after the bank start up to its
 * end date is matched, and the start's balance with all of them is the closing
 * balance to the cent. Nothing makes a difference go away but finding it.
 *
 * There is no statement begun and saved: a person works on one by matching,
 * and preview() says at any time how it stands for the end date and closing
 * balance on the form. What is written is a finished one.
 *
 * What it then holds is read from its rows by whoever has to refuse: its bank
 * lines and matches (BankLineReading::reconciledWith()), any line dated in it
 * (reconciledThrough()), the entries in its matches (EntriesAtTheBank) and the
 * bank start (BankStarts::takeOff()). So the last entry and the last match
 * there were are kept with it, and undoing it lets all of that go at once.
 *
 * One database transaction, all or nothing (the caller's when one is open),
 * that takes the ledger's writer lock first and only; then the request key,
 * then everything else is read plainly under it. Every writer of the bank's
 * side and every posting holds that lock, so what was read is what is true
 * when the row is written.
 */
final class Reconciliations
{
    public const REASON_LIMIT = 200;

    public function __construct(
        private readonly Numbering $numbering,
        private readonly BankStartReading $starts,
        private readonly BankLineReading $lines,
        private readonly StatementReading $reading,
    ) {}

    /**
     * Finish a statement, or return the one this form already finished, undone
     * since or not. $fields: ['account_id' => int, 'end_date' => 'YYYY-MM-DD',
     * 'closing_minor' => int, with the ledger's sign (BankBalance::stored())].
     *
     * @param  array<string, mixed>  $fields
     *
     * @throws Refused nothing was written
     */
    public function finish(array $fields, string $requestKey): Reconciliation
    {
        RequestKeys::require($requestKey);

        try {
            return DB::transaction(function () use ($fields, $requestKey): Reconciliation {
                $this->numbering->holdLedger();
                $existing = $this->byRequestKey($requestKey);

                if ($existing !== null) {
                    return $existing;
                }

                ['refusals' => $refusals, 'statement' => $statement] = $this->preview($fields);

                if ($refusals !== []) {
                    throw new Refused($refusals);
                }

                return $this->write($statement ?? throw new LogicException('A statement that can\'t be read is refused before it is written.'), $requestKey);
            });
        } catch (UniqueConstraintViolationException $collision) {
            return $this->byRequestKey($requestKey) ?? throw $collision;
        }
    }

    /**
     * How a statement stands now, writing nothing and locking nothing: why it
     * can't be finished yet (nothing when it can), and the statement itself
     * once its account and end date can be used, whatever its closing balance.
     *
     * @param  array<string, mixed>  $fields  as finish() takes them
     * @return array{refusals: list<Refusal>, statement: BankStatement|null}
     */
    public function preview(array $fields): array
    {
        $accountId = SettlementForms::integer($fields['account_id'] ?? null);
        $account = $accountId === null ? null : LedgerAccount::query()->find($accountId);

        if ($account === null || ! ExpenseAccounts::isMoney($account)) {
            return ['refusals' => [Refusal::of(Reasons::ACCOUNT_NOT_MONEY, 'Choose a bank or card account that is in the chart and not retired.')], 'statement' => null];
        }

        $start = $this->starts->standing($account->id);

        if ($start === null) {
            return ['refusals' => [Refusal::of(Reasons::NO_BANK_START, "{$account->code} {$account->name} has no bank start yet, so there is nothing to begin its first statement from. Give one first.")], 'statement' => null];
        }

        $given = $fields['end_date'] ?? null;
        $end = is_string($given) && Dates::isDate($given) ? $given : null;
        $closing = SettlementForms::integer($fields['closing_minor'] ?? null);
        $date = $this->endDate($account, $start, $end);
        $balance = match (true) {
            $closing === null => Refusal::of(Reasons::AMOUNT_INVALID, 'Give the statement\'s closing balance, as an amount.'),
            abs($closing) > SettlementForms::AMOUNT_LIMIT => Refusal::of(Reasons::AMOUNT_TOO_LARGE, 'The closing balance is at most $999,999,999,999.99.'),
            default => null,
        };
        $statement = $end === null || $date !== null ? null : $this->reading->upTo($start, $end, $balance === null ? $closing : null);

        return [
            'refusals' => array_values(array_filter([$date, $balance, ...($statement === null ? [] : self::notReady($statement))])),
            'statement' => $statement,
        ];
    }

    /**
     * Undo a finished statement: the account's latest that stands, with a
     * reason. Its matches stay and are only unlocked, and nothing posts. One
     * already undone stays as it was undone, and that undo is returned, so the
     * form needs no key (R11).
     *
     * @throws Refused nothing was written
     */
    public function undo(Reconciliation|int $statement, ?string $reason): ReconciliationUndo
    {
        $id = $statement instanceof Reconciliation ? $statement->id : $statement;
        $reason = SettlementForms::text($reason);

        try {
            return DB::transaction(function () use ($id, $reason): ReconciliationUndo {
                $this->numbering->holdLedger();
                $statement = Reconciliation::query()->findOrFail($id);
                $existing = $this->undoOf($id);

                if ($existing !== null) {
                    return $existing;
                }

                $refusals = $this->undoRefusalsOn($statement, (string) $reason);

                if ($refusals !== []) {
                    throw new Refused($refusals);
                }

                $undo = ReconciliationUndo::query()->create([
                    'reconciliation_id' => $id, 'reason' => $reason, 'undone_at' => Clock::utc(), 'undone_by' => auth()->id(),
                ]);

                History::record(Action::STATEMENT_UNDONE, Action::SUBJECT_STATEMENT, $id, null, [
                    'account_id' => $statement->account_id, 'end_date' => Dates::plain($statement->end_date), 'reason' => $reason,
                ]);

                return $undo;
            });
        } catch (UniqueConstraintViolationException $collision) {
            return $this->undoOf($id) ?? throw $collision;
        }
    }

    /**
     * Why a statement can't be undone now: every reason undo() would give,
     * writing nothing and locking nothing, for its page. With no reason given
     * (null) the reason is not asked about. One undone already has nothing in
     * its way: undo() gives back that undo.
     *
     * @return list<Refusal>
     */
    public function undoRefusalsOn(Reconciliation $statement, ?string $reason = null): array
    {
        if ($this->undoOf($statement->id) !== null) {
            return [];
        }

        $latest = $this->reading->latest($statement->account_id);
        $given = SettlementForms::text($reason);
        $refusals = [];

        if ($latest !== null && $latest->id !== $statement->id) {
            $refusals[] = Refusal::of(Reasons::NOT_THE_LATEST_STATEMENT, sprintf(
                'A later statement of this account is finished, to %s. Undo that one first: statements are undone from the latest back.',
                Dates::words(Dates::plain($latest->end_date)),
            ));
        }

        if ($reason !== null && $given === null) {
            $refusals[] = Refusal::of(Reasons::REASON_REQUIRED, 'Say why the statement is undone.');
        } elseif ($given !== null && mb_strlen($given) > self::REASON_LIMIT) {
            $refusals[] = Refusal::of(Reasons::TOO_LONG, 'The reason is at most '.self::REASON_LIMIT.' characters.');
        }

        return $refusals;
    }

    /** The statement a form already finished, if any, undone since or not (a plain read, under the ledger's lock). */
    public function byRequestKey(string $requestKey): ?Reconciliation
    {
        return Reconciliation::query()->where('request_key', $requestKey)->first();
    }

    private function undoOf(int $statementId): ?ReconciliationUndo
    {
        return ReconciliationUndo::query()->where('reconciliation_id', $statementId)->first();
    }

    /** What is wrong with an end date, or null: after the last statement's, or the bank start's, and not after today (R2). */
    private function endDate(LedgerAccount $account, BankStart $start, ?string $end): ?Refusal
    {
        if ($end === null) {
            return Refusal::of(Reasons::DATE_INVALID, 'Give the date the statement ends on.');
        }

        $through = $this->lines->reconciledThrough($account->id);
        $started = Dates::plain($start->start_date);

        return match (true) {
            $through !== null && $end <= $through => Refusal::of(Reasons::END_DATE_NOT_LATER, sprintf('%s %s is reconciled through %s already. Statements go forward only: give a later end date.', $account->code, $account->name, Dates::words($through))),
            $end <= $started => Refusal::of(Reasons::END_DATE_NOT_LATER, sprintf('The bank start of %s %s is on %s. Its first statement ends after that.', $account->code, $account->name, Dates::words($started))),
            $end > Clock::date() => Refusal::of(Reasons::STATEMENT_NOT_ENDED),
            default => null,
        };
    }

    /** @return list<Refusal> which of the two conditions do not hold */
    private static function notReady(BankStatement $statement): array
    {
        $left = count($statement->unmatched());
        $refusals = [];

        if ($left > 0) {
            $refusals[] = Refusal::of(Reasons::BANK_LINE_UNMATCHED, sprintf(
                '%s up to %s %s not matched yet. Match %s first, or record what %s.',
                $left === 1 ? 'One of the bank\'s lines' : number_format($left).' of the bank\'s lines',
                Dates::words($statement->endDate),
                $left === 1 ? 'is' : 'are',
                $left === 1 ? 'it' : 'them',
                $left === 1 ? 'it is' : 'they are',
            ));
        }

        $difference = $statement->difference();

        if ($statement->closing !== null && $difference !== null && $difference !== 0) {
            $refusals[] = Refusal::of(Reasons::CLOSING_BALANCE_DIFFERS, sprintf(
                'The bank\'s lines come to %s, and the closing balance given is %s: a difference of %s. Look for a line missing here, one brought in twice, or a wrong end date or closing balance.',
                BankBalance::words($statement->account, $statement->comesTo),
                BankBalance::words($statement->account, $statement->closing),
                Money::ofMinor($difference)->formatUnsigned(),
            ));
        }

        return $refusals;
    }

    private function write(BankStatement $statement, string $requestKey): Reconciliation
    {
        // It follows from the two conditions and from the bank start's own sum; if not, the rows are damaged, and no form can put that right.
        if ($statement->closing === null || ! $statement->addsUp()) {
            throw new LogicException('The books\' balance and what explains it do not come to the closing balance. Run anvil:ledger:check.');
        }

        $values = [
            'account_id' => $statement->account->id, 'end_date' => $statement->endDate, 'closing_minor' => $statement->closing, 'book_minor' => $statement->books,
            'outstanding_minor' => $statement->outstandingTotal(), 'straddling_minor' => $statement->straddlingTotal(),
            'bank_line_count' => $statement->bankLineCount, 'outstanding_count' => count($statement->outstanding), 'straddling_count' => count($statement->straddling),
            'last_entry_id' => $statement->lastEntryId, 'last_match_id' => $statement->lastMatchId,
        ];

        $finished = Reconciliation::query()->create($values + [
            'id' => (int) Reconciliation::query()->max('id') + 1,
            'request_key' => $requestKey, 'finished_at' => Clock::utc(), 'finished_by' => auth()->id(),
        ]);

        History::record(Action::STATEMENT_FINISHED, Action::SUBJECT_STATEMENT, $finished->id, null, $values);

        return $finished;
    }
}
