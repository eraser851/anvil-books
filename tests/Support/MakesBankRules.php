<?php

namespace Tests\Support;

use App\Banking\BankRules;
use App\Banking\BankRuleSuggestions;
use App\Banking\BankSuggestions;
use App\Banking\RuleSuggestions;
use App\Models\BankRule;
use Illuminate\Support\Facades\DB;

/** Short ways to make bank rules (App\Banking\BankRules) and to read what they suggest, on the small books of MakesDeposits. */
trait MakesBankRules
{
    use RecordsFromBankLines;

    /**
     * A rule's fields: parking out of checking is an expense on 6030, unless said otherwise.
     *
     * @param  array<string, mixed>  $fields
     * @return array<string, mixed>
     */
    protected function ruleForm(array $fields = []): array
    {
        return $fields + [
            'account_id' => $this->accountId('1010'), 'how' => 'contains', 'text' => 'QUARRY PARKING', 'direction' => 'out', 'amount_minor' => null,
            'kind' => 'expense', 'contact_id' => null, 'to_account_id' => $this->accountId('6030'), 'memo' => 'Parking',
        ];
    }

    /** @param array<string, mixed> $fields */
    protected function makeRule(array $fields = []): BankRule
    {
        return app(BankRules::class)->make($this->ruleForm($fields));
    }

    protected function byRules(string $code = '1010'): RuleSuggestions
    {
        return app(BankRuleSuggestions::class)->read(app(BankSuggestions::class)->read($this->accountId($code)));
    }

    /** @return array<int, int> each bank line a rule speaks for => that rule */
    protected function ruleOfEach(string $code = '1010'): array
    {
        return array_column($this->byRules($code)->lines, 'ruleId', 'bankLineId');
    }

    /** @return list<array{string, int|null, array<string, mixed>|null, array<string, mixed>|null}> the rules' history: what was done, to which, before and after */
    protected function historyOfRules(): array
    {
        return DB::table('activity_history')->where('subject_type', 'bank_rule')->orderBy('id')->get()->map(static fn (object $row): array => [
            $row->action, $row->subject_id === null ? null : (int) $row->subject_id,
            $row->old_values === null ? null : json_decode($row->old_values, true), $row->new_values === null ? null : json_decode($row->new_values, true),
        ])->all();
    }
}
