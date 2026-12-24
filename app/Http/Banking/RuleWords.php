<?php

namespace App\Http\Banking;

use App\Banking\RecordAs;
use App\Banking\SuggestedRecording;
use App\Http\Sales\Settling;
use App\Models\BankRule;
use App\Models\Contact;
use App\Models\LedgerAccount;
use Illuminate\Support\Collection;

/** A bank rule, and what it suggests for a line, in the words of the pages (mockups/books-0.9: rules, bank-no-suggestion). */
final class RuleWords
{
    public const HOW = ['contains' => 'contains', 'starts_with' => 'starts with', 'exactly' => 'is exactly'];

    public const WAY = ['out' => 'Money out', 'in' => 'Money in', 'either' => 'Either way'];

    /** "The description contains it, and the amount is 10.00" */
    public static function when(BankRule $rule): string
    {
        return 'The description '.(self::HOW[$rule->how] ?? $rule->how).' it'.($rule->amount_minor === null ? '' : ', and the amount is '.Settling::plain($rule->amount_minor));
    }

    /**
     * "1010 Checking, money out"
     *
     * @param  Collection<int, LedgerAccount>  $chart  by id
     */
    public static function on(BankRule $rule, Collection $chart): string
    {
        return self::account($chart, $rule->account_id, 'Any account').', '.lcfirst(self::WAY[$rule->direction] ?? $rule->direction);
    }

    /**
     * @param  Collection<int, LedgerAccount>  $chart  by id
     * @param  Collection<int, Contact>  $contacts  by id
     * @return array{name: string, words: string} "Expense, 6030 Van fuel and upkeep" and 'No vendor, memo "Parking"'
     */
    public static function suggests(BankRule $rule, Collection $chart, Collection $contacts): array
    {
        return self::words(RecordAs::from($rule->kind), self::account($chart, $rule->to_account_id, 'no account'), $contacts->get($rule->contact_id)?->name, $rule->memo, $rule->direction !== 'in');
    }

    /**
     * The same for one line: what is recorded is the form, so its own memo is named.
     *
     * @param  Collection<int, LedgerAccount>  $chart  by id
     * @param  Collection<int, Contact>  $contacts  by id
     * @return array{name: string, words: string}
     */
    public static function suggestion(SuggestedRecording $says, Collection $chart, Collection $contacts): array
    {
        $out = $says->amountMinor < 0;
        $to = $says->kind === RecordAs::Transfer ? $says->fields[$out ? 'to_account_id' : 'from_account_id'] : $says->fields['lines'][0]['account_id'];

        return self::words($says->kind, self::account($chart, $to, 'no account'), $contacts->get($says->fields['contact_id'] ?? 0)?->name, $says->fields['memo'], $out);
    }

    /** @return array{name: string, words: string} */
    private static function words(RecordAs $kind, string $account, ?string $contact, ?string $memo, bool $out): array
    {
        $memo = $memo === null || $memo === '' ? 'the bank\'s words as the memo' : 'memo "'.BankPages::shown($memo).'"';

        return $kind === RecordAs::Transfer
            ? ['name' => 'Transfer, '.($out ? 'to' : 'from')." {$account}", 'words' => ucfirst($memo)]
            : ['name' => RecordWords::name($kind).", {$account}", 'words' => ($contact ?? 'No vendor').", {$memo}"];
    }

    /** @param  Collection<int, LedgerAccount>  $chart */
    private static function account(Collection $chart, ?int $id, string $none): string
    {
        $account = $id === null ? null : $chart->get($id);

        return $account === null ? $none : BankPages::account($account);
    }
}
