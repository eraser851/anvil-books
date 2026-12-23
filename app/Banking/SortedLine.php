<?php

namespace App\Banking;

/** A line with the group it is in, and what the check page says beside it. */
final readonly class SortedLine
{
    /** The flag of a line whose bank id was seen before, on another line. */
    public const ID_USED_BEFORE = 'id_used_before';

    /**
     * @param  string|null  $flag  ID_USED_BEFORE; kept on the row when the line comes in
     * @param  list<int>  $like  the ids of the account's lines it looks like and that the file does not have itself, when it is in that group
     * @param  int  $held  how many lines alike the account holds now: "Import anyway" sends it back, so that two forms do not each add one
     * @param  LineGroup|null  $shut  BeforeStart or Reconciled when its date is there, whatever its group: such a line never comes in
     */
    public function __construct(
        public IncomingLine $line,
        public LineGroup $group,
        public ?string $flag,
        public array $like,
        public int $held,
        public ?LineGroup $shut,
    ) {}
}
