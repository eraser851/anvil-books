<?php

namespace App\History;

use Closure;

/**
 * How one kind of record is told: under which choice of the filter it stands,
 * its sentence, and what its opened line lists. Each function is given the
 * record and may be called more than once for one (see Names), so it only reads.
 */
final readonly class Kind
{
    /**
     * @param  Closure(Record): string  $says  the sentence: plain words, no full stop
     * @param  Closure(Record): list<Row|null>  $lists  what the opened line lists, in order; one that is null or empty is left out
     * @param  (Closure(Record): (Row|null))|null  $about  what it is about, with a link to it
     * @param  (Closure(Record): string)|null  $title  the opened line's heading, where it is not the sentence
     */
    public function __construct(
        public Group $group,
        public Closure $says,
        public Closure $lists,
        public ?Closure $about = null,
        public ?Closure $title = null,
    ) {}
}
