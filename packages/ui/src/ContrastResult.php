<?php

namespace Anvil\Ui;

/**
 * The outcome of one contrast check: one text token on one background token.
 */
final class ContrastResult
{
    public function __construct(
        public readonly string $foreground,
        public readonly string $background,
        public readonly float $minimum,
        public readonly float $ratio,
    ) {}

    /** Whether the pair meets its minimum ratio. */
    public function passed(): bool
    {
        return $this->ratio >= $this->minimum;
    }

    /** A short description, for example "accent on accent-soft". */
    public function label(): string
    {
        return $this->foreground.' on '.$this->background;
    }
}
