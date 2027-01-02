<?php

namespace App\Ledger;

/**
 * What a fault of the documents check is about: the document (or the contact,
 * or the schedule) by its type, id and name, and which line, date or file of
 * it. Only plain facts: never a digest, a path or what a file holds.
 */
final readonly class FaultPlace
{
    public function __construct(
        public ?string $type = null,
        public ?int $id = null,
        public ?string $name = null,
        public ?int $line = null,
        public ?string $date = null,
        public ?string $file = null,
        /** The file is there and could not be read, so whether it changed is not known. */
        public bool $unreadable = false,
    ) {}

    /** @return array<string, string|int|true> what there is of it, as the history keeps it */
    public function facts(): array
    {
        return array_filter(get_object_vars($this), static fn (mixed $fact): bool => $fact !== null && $fact !== false);
    }
}
