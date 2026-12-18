<?php

namespace App\Ledger;

use App\Models\LedgerEntry;
use RuntimeException;

/**
 * The ledger refused a posting, a reversal, a close, a year close or a
 * reopen, and wrote nothing. It carries every reason that applied (at least
 * one), each with its name and a plain sentence; the message is the
 * sentences. When the refusal is because something already exists (an entry
 * already reversed), existing() is that thing.
 */
final class Refused extends RuntimeException
{
    /** @var non-empty-list<Refusal> */
    private array $refusals;

    /**
     * @param  non-empty-list<Refusal>  $refusals
     */
    public function __construct(array $refusals, private readonly ?LedgerEntry $existing = null)
    {
        $this->refusals = $refusals;

        parent::__construct(implode(' ', array_map(static fn (Refusal $refusal): string => $refusal->sentence, $refusals)));
    }

    public static function because(string $reason, ?string $sentence = null, ?LedgerEntry $existing = null): self
    {
        return new self([Refusal::of($reason, $sentence)], $existing);
    }

    /** The first reason's name. */
    public function reason(): string
    {
        return $this->refusals[0]->reason;
    }

    /** @return non-empty-list<string> every reason's name */
    public function reasons(): array
    {
        return array_map(static fn (Refusal $refusal): string => $refusal->reason, $this->refusals);
    }

    /** @return non-empty-list<Refusal> */
    public function refusals(): array
    {
        return $this->refusals;
    }

    public function existing(): ?LedgerEntry
    {
        return $this->existing;
    }
}
