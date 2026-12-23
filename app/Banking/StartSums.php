<?php

namespace App\Banking;

/**
 * A bank start's check, worked out (the bank import plan's section H): the
 * books' balance on the date, less what was outstanding, is what the bank's
 * balance comes to, to the cent. All in whole cents with the ledger's sign.
 */
final readonly class StartSums
{
    /**
     * @param  int  $books  the books' balance on the start date
     * @param  int  $outstanding  the items, added up: a check not cashed is a minus
     * @param  int|null  $bank  the bank's balance as given, null while it can't be read
     */
    public function __construct(
        public int $books,
        public int $outstanding,
        public ?int $bank,
    ) {}

    /** What the bank's balance comes to. */
    public function comesTo(): int
    {
        return $this->books - $this->outstanding;
    }

    /** The bank's balance less what it comes to: 0 when the two agree, null while there is no bank's balance. */
    public function difference(): ?int
    {
        return $this->bank === null ? null : $this->bank - $this->comesTo();
    }

    public function agree(): bool
    {
        return $this->difference() === 0;
    }
}
