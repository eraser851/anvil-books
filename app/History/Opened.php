<?php

namespace App\History;

/** A line of the history opened: what it tells, who did it, and what was recorded with it. */
final readonly class Opened
{
    /** @param  list<Told>  $with */
    public function __construct(public Told $line, public string $who, public array $with) {}
}
