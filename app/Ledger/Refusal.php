<?php

namespace App\Ledger;

/**
 * One reason the ledger refused something: its name (one of Reasons' names,
 * the same names the fixture uses) and a plain sentence for the person.
 */
final readonly class Refusal
{
    public function __construct(
        public string $reason,
        public string $sentence,
    ) {}

    /** A refusal with the reason's own sentence. */
    public static function of(string $reason, ?string $sentence = null): self
    {
        return new self($reason, $sentence ?? Reasons::sentence($reason));
    }
}
