<?php

namespace App\Banking;

use App\Models\BankLine;
use App\Models\BankMatch;
use App\Models\Expense;
use App\Models\Transfer;

/**
 * "Remember this" (the bank import plan's section F): after a line was recorded
 * by hand, the rule that would suggest the same the next time the bank writes
 * those words. It only fills in a form; nothing is kept until the person sends
 * it to BankRules::make(), changed or not.
 */
final class RuleToRemember
{
    public function __construct(private readonly BankRules $rules) {}

    /**
     * The rule's fields, as BankRules::make() takes them: this account, the
     * description contains the bank's words, the way the money went, any amount.
     *
     * Null when there is nothing to offer: the line was matched and not
     * recorded, or as a rule suggested, or the match is off; a rule can't say
     * it (another kind, or several lines); or a rule in use says it already.
     *
     * @return array<string, mixed>|null
     */
    public function of(BankMatch $match): ?array
    {
        if ($match->made !== 'recorded' || $match->rule_id !== null || $match->removal()->exists()) {
            return null;
        }

        $line = BankLine::query()->findOrFail($match->lines()->whereNotNull('bank_line_id')->sole()->bank_line_id);
        $suggests = match ($match->document_type) {
            Expense::DOCUMENT_TYPE => self::expense(Expense::query()->findOrFail($match->document_id)),
            Transfer::DOCUMENT_TYPE => self::transfer(Transfer::query()->findOrFail($match->document_id), $line),
            default => null,
        };

        if ($suggests === null) {
            return null;
        }

        $words = trim((string) preg_replace('/\s+/u', ' ', (string) $line->description));
        $fields = [
            'account_id' => $line->account_id,
            'how' => 'contains',
            'text' => trim(mb_substr($words, 0, BankRules::TEXT_LIMIT)),
            'direction' => $line->amount_minor < 0 ? 'out' : 'in',
            'amount_minor' => null,
            // The bank's own words, kept as they were filled in, are each line's own: the rule then has no memo. A page fills them in as it shows them (BankWords::shown()).
            'memo' => in_array(IncomingLine::words((string) $suggests['memo']), array_map(IncomingLine::words(...), [$asWritten = mb_substr((string) $line->description, 0, BankRules::MEMO_LIMIT), BankWords::shown($asWritten)]), true) ? null : $suggests['memo'],
        ] + $suggests;

        return $this->rules->has($fields) ? null : $fields;
    }

    /** @return array{kind: string, contact_id: int|null, to_account_id: int, memo: string|null}|null */
    private static function expense(Expense $expense): ?array
    {
        $lines = $expense->lines()->get();

        return ! in_array($expense->kind, BankRules::KINDS, true) || $lines->count() !== 1 ? null : [
            'kind' => $expense->kind, 'contact_id' => $expense->contact_id, 'to_account_id' => $lines->sole()->account_id, 'memo' => $expense->memo,
        ];
    }

    /** @return array{kind: string, contact_id: null, to_account_id: int, memo: string|null} */
    private static function transfer(Transfer $transfer, BankLine $line): array
    {
        return [
            'kind' => RecordAs::Transfer->value, 'contact_id' => null, 'memo' => $transfer->memo,
            'to_account_id' => $line->amount_minor < 0 ? $transfer->to_account_id : $transfer->from_account_id,
        ];
    }
}
