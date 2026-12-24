<?php

namespace Tests\Support;

use App\Banking\BankMatches;
use App\Banking\Reconciliations;
use App\Models\BankLine;
use App\Models\LedgerAccount;
use App\Models\Reconciliation;
use App\Models\ReconciliationUndo;
use Illuminate\Support\Facades\DB;

/**
 * Short ways to finish a bank's statement and to undo it
 * (App\Banking\Reconciliations), on the small books of RecordsExpenses. The
 * closing balance is what the rows give, added up here on its own.
 */
trait FinishesStatements
{
    /** The bank's balance on a day: the standing start's, and every line after it of an import that stands. */
    protected function bankOn(string $code, string $date): int
    {
        $start = DB::table('bank_starts')->where('account_id', $this->accountId($code))->whereNotIn('id', DB::table('bank_start_removals')->select('bank_start_id'))->sole();

        return (int) $start->bank_minor + (int) DB::table('bank_lines')->where('account_id', $start->account_id)->where('line_date', '>', $start->start_date)->where('line_date', '<=', $date)
            ->whereNotIn('bank_import_id', DB::table('bank_import_removals')->select('bank_import_id'))->sum('amount_minor');
    }

    /**
     * A statement's form, its closing balance the bank's on the end date unless said otherwise.
     *
     * @param  array<string, mixed>  $fields
     * @return array<string, mixed>
     */
    protected function statementForm(string $end, array $fields = [], string $code = '1010'): array
    {
        return $fields + ['account_id' => $this->accountId($code), 'end_date' => $end, 'closing_minor' => $this->bankOn($code, $end)];
    }

    /** Post what each bank line is, on its own day, and match the two. */
    protected function explained(BankLine ...$lines): void
    {
        foreach ($lines as $line) {
            $money = $this->moneyLine(substr($line->line_date, 0, 10), $line->amount_minor, LedgerAccount::query()->findOrFail($line->account_id)->code);
            $attempt = DB::table('bank_match_lines')->where('bank_line_id', $line->id)->count();
            app(BankMatches::class)->make(['account_id' => $line->account_id, 'bank_lines' => [['id' => $line->id, 'attempt' => $attempt]], 'ledger_lines' => [$money->id], 'start_items' => []], bin2hex(random_bytes(16)));
        }
    }

    /** Finish the account's statement to a day, once every bank line up to it that is still not matched is explained. */
    protected function finishStatement(string $code, string $end): Reconciliation
    {
        $standing = DB::table('bank_match_lines')->whereNotNull('bank_line_id')->whereNotIn('bank_match_id', DB::table('bank_match_removals')->select('bank_match_id'));
        $start = DB::table('bank_starts')->where('account_id', $this->accountId($code))->whereNotIn('id', DB::table('bank_start_removals')->select('bank_start_id'))->sole();
        $this->explained(...BankLine::query()->where('account_id', $start->account_id)->where('line_date', '>', $start->start_date)->where('line_date', '<=', $end)
            ->whereNotIn('id', $standing->select('bank_line_id'))->whereNotIn('bank_import_id', DB::table('bank_import_removals')->select('bank_import_id'))->orderBy('id')->get()->all());

        return app(Reconciliations::class)->finish($this->statementForm($end, [], $code), bin2hex(random_bytes(16)));
    }

    protected function undoStatement(Reconciliation $statement, ?string $reason = 'A wrong match'): ReconciliationUndo
    {
        return app(Reconciliations::class)->undo($statement, $reason);
    }
}
