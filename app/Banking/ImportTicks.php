<?php

namespace App\Banking;

use App\Ledger\Reasons;
use App\Ledger\Refusal;
use App\Ledger\Refused;

/**
 * What the person changed on the check page, by the lines' numbers: new lines
 * unticked, look-alikes ticked, and lines already here brought in anyway.
 *
 * The lines are sorted again under the ledger's lock, so a tick may find its
 * line in another group than the page showed. One that asks for nothing more
 * (a new line unticked, a look-alike ticked, and the line is here by now) is
 * passed over: nothing is lost and nothing comes in twice. "Import anyway"
 * does ask for a second line alike, so it says how many the page saw, and is
 * refused when that has changed.
 */
final readonly class ImportTicks
{
    /**
     * @param  list<int>  $unticked  new lines left out
     * @param  list<int>  $ticked  look-alikes brought in
     * @param  array<int, int>  $anyway  lines already here brought in all the same: the line's number => SortedLine::$held as the page had it
     */
    public function __construct(
        public array $unticked = [],
        public array $ticked = [],
        public array $anyway = [],
    ) {}

    /**
     * @param  list<SortedLine>  $sorted
     * @return array{0: list<SortedLine>, 1: ImportCounts} the lines that come in, and the six counts
     *
     * @throws Refused
     */
    public function apply(array $sorted): array
    {
        $unticked = array_flip($this->unticked);
        $ticked = array_flip($this->ticked);
        $in = [];
        $refusals = [];
        $left = [];

        foreach ($sorted as $line) {
            $number = $line->line->number;

            if ($line->group === LineGroup::AlreadyHere && isset($this->anyway[$number])) {
                if ($line->shut !== null) {
                    $refusals[] = $line->shut === LineGroup::Reconciled
                        ? Refusal::of(Reasons::DATE_IN_RECONCILED_STATEMENT, line: $number)
                        : Refusal::of(Reasons::BEFORE_BANK_START, line: $number);
                } elseif ($line->held !== $this->anyway[$number]) {
                    $refusals[] = Refusal::of(Reasons::IMPORT_CHANGED, line: $number);
                }

                $in[] = $line;
            } elseif (($line->group === LineGroup::New && ! isset($unticked[$number])) || ($line->group === LineGroup::LooksAlike && isset($ticked[$number]))) {
                $in[] = $line;
            } else {
                $left[] = $line->group->value;
            }
        }

        if ($refusals !== []) {
            throw new Refused($refusals);
        }

        $count = array_count_values($left);

        return [$in, new ImportCounts(
            count($in),
            $count[LineGroup::AlreadyHere->value] ?? 0,
            $count[LineGroup::LooksAlike->value] ?? 0,
            $count[LineGroup::BeforeStart->value] ?? 0,
            $count[LineGroup::Reconciled->value] ?? 0,
            $count[LineGroup::New->value] ?? 0,
        )];
    }
}
