<?php

namespace App\Banking;

use Anvil\Core\Money;
use App\Models\BankRule;

/**
 * One bank rule, read once to be tried against many bank lines: whether it
 * fits one, and why, in words.
 *
 * The words are compared without case, a run of spaces as one, as an import
 * compares two descriptions. A rule never fits a line it could not be recorded
 * from: an expense from money in, or a transfer to the line's own account.
 */
final readonly class RuleToTry
{
    public ?RecordAs $kind;

    private string $words;

    /** @param  int  $place  where it is in the person's order, from 1 */
    public function __construct(public BankRule $rule, public int $place)
    {
        $this->kind = in_array($rule->kind, BankRules::KINDS, true) ? RecordAs::from($rule->kind) : null;
        $this->words = IncomingLine::words($rule->text);
    }

    /** @param  string  $words  the line's description, as IncomingLine::words() gives it */
    public function fits(int $accountId, int $amountMinor, string $words): bool
    {
        $rule = $this->rule;

        return $this->kind?->fits($amountMinor) === true
            && ($rule->account_id === null || $rule->account_id === $accountId)
            && ($rule->direction === 'either' || $rule->direction === ($amountMinor < 0 ? 'out' : 'in'))
            && ($rule->amount_minor === null || $rule->amount_minor === abs($amountMinor))
            && ($this->kind !== RecordAs::Transfer || $rule->to_account_id !== $accountId)
            && $this->words !== ''
            && match ($rule->how) {
                'contains' => str_contains($words, $this->words),
                'starts_with' => str_starts_with($words, $this->words),
                'exactly' => $words === $this->words,
                default => false,
            };
    }

    /** "the description contains NORTHGATE PARKING, and money goes out" */
    public function why(): string
    {
        $parts = array_filter([
            'the description '.match ($this->rule->how) {
                'starts_with' => 'starts with',
                'exactly' => 'is exactly',
                default => 'contains',
            }." {$this->rule->text}",
            $this->rule->amount_minor === null ? null : 'the amount is exactly '.Money::ofMinor($this->rule->amount_minor)->format(),
            match ($this->rule->direction) {
                'out' => 'money goes out',
                'in' => 'money comes in',
                default => null,
            },
        ]);
        $last = array_pop($parts);

        return $parts === [] ? $last : implode(', ', $parts).", and {$last}";
    }
}
