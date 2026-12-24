<?php

namespace App\Banking;

/** One bank line to match, with every answer Books proposes for it: none, one, or several with none put first. */
final readonly class SuggestedLine
{
    /**
     * @param  int  $attempt  what a form that acts on the line carries (R11)
     * @param  list<SuggestedMatch>  $answers  in date order, at most BankSuggestions::ANSWERS_SHOWN of one line to one
     * @param  bool  $more  whether more lines in the books agree than are listed
     * @param  bool  $tooManyToTry  whether a group was not looked for, because too many lines are near it
     */
    public function __construct(
        public int $bankLineId,
        public string $date,
        public int $amountMinor,
        public int $attempt,
        public array $answers,
        public bool $more,
        public bool $tooManyToTry,
    ) {}
}
