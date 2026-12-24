<?php

namespace App\Banking;

/** An account's bank lines to match, oldest first, with what Books proposes for each. */
final readonly class Suggestions
{
    /** @param  list<SuggestedLine>  $lines */
    public function __construct(public int $accountId, public array $lines) {}

    /**
     * The answers that may be confirmed together ("Confirm these 5"): each the only one its lines have. As
     * BankMatches::make() takes them, but for the request key, which the page gives each.
     *
     * @return list<array{account_id: int, bank_lines: list<array{id: int, attempt: int}>, ledger_lines: list<int>, start_items: list<int>}>
     */
    public function toConfirm(): array
    {
        $attempts = [];
        $forms = [];

        foreach ($this->lines as $line) {
            $attempts[$line->bankLineId] = $line->attempt;
        }

        foreach ($this->lines as $line) {
            foreach ($line->answers as $answer) {
                // A group is on each of its lines, and listed once, at its first.
                if ($answer->only && $answer->bankLineIds[0] === $line->bankLineId) {
                    $forms[] = [
                        'account_id' => $this->accountId,
                        'bank_lines' => array_map(static fn (int $id): array => ['id' => $id, 'attempt' => $attempts[$id]], $answer->bankLineIds),
                        'ledger_lines' => $answer->ledgerLineIds,
                        'start_items' => $answer->startItemIds,
                    ];
                }
            }
        }

        return $forms;
    }
}
