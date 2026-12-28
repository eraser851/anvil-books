<?php

namespace App\Recurring;

/**
 * A date of a schedule that was answered: every answer it had, the first
 * attempt first. When the last one no longer stands, the date is due again.
 */
final readonly class PastDate
{
    /** @param  non-empty-list<PastAnswer>  $answers */
    public function __construct(
        public string $dueDate,
        public array $answers,
    ) {}

    /** The answer that counts: the last one. */
    public function last(): PastAnswer
    {
        return $this->answers[count($this->answers) - 1];
    }

    public function isAnswered(): bool
    {
        return $this->last()->stands();
    }
}
