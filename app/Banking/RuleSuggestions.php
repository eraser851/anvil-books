<?php

namespace App\Banking;

/** What the rules suggest for an account's bank lines, oldest first; a line no rule speaks for is not here. */
final readonly class RuleSuggestions
{
    /** @param  list<SuggestedRecording>  $lines */
    public function __construct(public int $accountId, public array $lines) {}

    /**
     * What may be recorded together ("Record these 4"), after a question that lists each line's vendor, account and
     * amount: all but what could not be recorded as its rule has it.
     *
     * @return list<array{bank_line: int, kind: string, fields: array<string, mixed>, attempt: int, rule: int}>
     */
    public function toRecord(): array
    {
        return array_values(array_map(
            static fn (SuggestedRecording $line): array => $line->form(),
            array_filter($this->lines, static fn (SuggestedRecording $line): bool => $line->refusals === []),
        ));
    }
}
