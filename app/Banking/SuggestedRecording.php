<?php

namespace App\Banking;

use App\Ledger\Refusal;

/** What a rule suggests recording a bank line as: the rule that spoke, and the whole form, for a person to look at and send. */
final readonly class SuggestedRecording
{
    /**
     * @param  int  $attempt  what the form carries (R11)
     * @param  int  $ruleId  the first rule in the person's order that fits the line
     * @param  int  $place  that rule's place in the order, from 1
     * @param  string  $why  "the description contains NORTHGATE PARKING, and money goes out"
     * @param  array<string, mixed>  $fields  the kind's own form, filled in
     * @param  list<Refusal>  $refusals  why it can't be recorded as the rule has it (the vendor or the account is retired since); none as a rule
     */
    public function __construct(
        public int $bankLineId,
        public string $date,
        public int $amountMinor,
        public string $description,
        public int $attempt,
        public int $ruleId,
        public int $place,
        public string $why,
        public RecordAs $kind,
        public array $fields,
        public array $refusals,
    ) {}

    /**
     * As BankRecordings::recordEach() takes it. What the person saw is what is sent: a rule changed since changes nothing in it.
     *
     * @return array{bank_line: int, kind: string, fields: array<string, mixed>, attempt: int, rule: int}
     */
    public function form(): array
    {
        return ['bank_line' => $this->bankLineId, 'kind' => $this->kind->value, 'fields' => $this->fields, 'attempt' => $this->attempt, 'rule' => $this->ruleId];
    }
}
