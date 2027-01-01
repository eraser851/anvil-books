<?php

namespace App\History;

/** One thing an opened line of the history tells: what it was, and when it changed, what it had been. */
final readonly class Row
{
    /** What stands where there was nothing, or is nothing any more. */
    public const NONE = 'None';

    /**
     * @param  string  $text  what was recorded, or what it is after the change
     * @param  string|null  $before  what it was before, or null when this row is no change
     * @param  string|null  $url  the page of what it names, when it has one that can be opened
     */
    public function __construct(
        public string $label,
        public string $text,
        public ?string $before = null,
        public ?string $url = null,
    ) {}

    public static function change(string $label, string $before, string $after): self
    {
        return new self($label, $after === '' ? self::NONE : $after, $before === '' ? self::NONE : $before);
    }

    public function isChange(): bool
    {
        return $this->before !== null;
    }

    public function isEmpty(): bool
    {
        return $this->text === '' && $this->before === null;
    }
}
