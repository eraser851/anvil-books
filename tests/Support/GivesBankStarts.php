<?php

namespace Tests\Support;

use App\Banking\BankStarts;
use App\Ledger\EntryInput;
use App\Ledger\LineInput;
use App\Ledger\Posting;
use App\Ledger\Source;
use App\Models\BankStart;
use App\Models\LedgerEntry;
use App\Models\LedgerLine;
use Illuminate\Support\Facades\DB;

/**
 * Short ways to give a bank start on the small books of RecordsExpenses
 * (May 10, 2027), and to compare every table the bank's side and the ledger
 * write, before and after.
 */
trait GivesBankStarts
{
    use RecordsExpenses;

    /** What the account's lines add up to on a date, read here on its own. */
    protected function booksOn(string $code, string $date): int
    {
        return (int) DB::table('ledger_lines')->where('account_id', $this->accountId($code))->where('entry_date', '<=', $date)->sum('amount_minor');
    }

    /**
     * A start's form: checking on April 30, 2027, the bank's balance the books' less what is outstanding, unless said otherwise.
     *
     * @param  array<string, mixed>  $fields
     * @return array<string, mixed>
     */
    protected function startForm(array $fields = [], string $code = '1010'): array
    {
        $date = $fields['start_date'] ?? '2027-04-30';
        $outstanding = (int) LedgerLine::query()->whereIn('id', $fields['outstanding'] ?? [])->sum('amount_minor')
            + array_sum(array_map('intval', array_column($fields['old_items'] ?? [], 'amount_minor')));

        return $fields + [
            'account_id' => $this->accountId($code),
            'start_date' => $date,
            'bank_minor' => $this->booksOn($code, $date) - $outstanding,
            'outstanding' => [],
            'old_items' => [],
        ];
    }

    /** @param array<string, mixed> $form */
    protected function giveStart(array $form, string $key = 'start'): BankStart
    {
        return app(BankStarts::class)->give($form, md5($key));
    }

    /** Post a journal entry on two accounts, and return the first's line. */
    protected function moneyLine(string $date, int $amount, string $code = '1010', string $other = '6030'): LedgerLine
    {
        $entry = app(Posting::class)->post(new EntryInput(
            new Source('test', (int) LedgerEntry::query()->max('id') + 1, 'posted'), $date, 'For the bank start tests', 'journal',
            [new LineInput($this->accountId($code), $amount), new LineInput($this->accountId($other), -$amount)],
        ));

        return LedgerLine::query()->where('entry_id', $entry->id)->where('line_no', 1)->firstOrFail();
    }

    /** One digest of every row a bank start or a posting may write. */
    protected function digestOfTheBooks(): string
    {
        $rows = [];

        foreach (['bank_starts', 'bank_start_items', 'bank_start_removals', 'ledger_entries', 'ledger_lines', 'sequences', 'lock_changes', 'ledger_accounts', 'activity_history'] as $table) {
            $rows[$table] = DB::table($table)->orderBy('id')->get()->all();
        }

        return hash('sha256', (string) json_encode($rows, JSON_THROW_ON_ERROR));
    }
}
