<?php

namespace App\Ledger;

/**
 * One reason the ledger refused something: its name (one of Reasons' names,
 * the same names the fixture uses), a plain sentence for the person, and,
 * when the reason is about one line of an entry, that line's number as a
 * person reads it (the first line is line 1), so a screen can mark the line.
 */
final readonly class Refusal
{
    public function __construct(
        public string $reason,
        public string $sentence,
        public ?int $line = null,
    ) {}

    /** A refusal with the reason's own sentence, unless another is given. */
    public static function of(string $reason, ?string $sentence = null, ?int $line = null): self
    {
        return new self($reason, $sentence ?? Reasons::sentence($reason), $line);
    }
}
