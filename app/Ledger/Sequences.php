<?php

namespace App\Ledger;

use InvalidArgumentException;

/**
 * The numbering sequences the install knows (prefix, padding, whether they
 * restart each fiscal year) and which sequence numbers an entry of each kind
 * (the framework plan's F12 and the fixture's conventions: the opening entry
 * from "opening", OB-0001; every other entry from "journal", J-0001).
 *
 * One instance lives in the container. A later version adds its own: an
 * invoice sequence for its documents (define()), and, if its entries are to be
 * numbered apart from journal entries, the kind it posts (useForKind()). An
 * entry of a kind nobody mapped is numbered from "journal".
 */
final class Sequences
{
    /** The sequence that numbers every kind not mapped to another one. It never restarts. */
    public const JOURNAL = 'journal';

    public const OPENING = 'opening';

    /** @var array<string, array{prefix: string, padding: int, yearly: bool}> */
    private array $definitions = [];

    /** @var array<string, string> kind => sequence key */
    private array $kinds = [];

    public function __construct()
    {
        $this->define(self::JOURNAL, 'J-', 4, false);
        $this->define(self::OPENING, 'OB-', 4, false);
        $this->useForKind('opening', self::OPENING);
    }

    /**
     * Say how a sequence writes its numbers. A yearly sequence restarts at 1
     * each fiscal year and carries the year in its numbers ("INV-2027-0001"),
     * so a number is never used twice across years.
     */
    public function define(string $key, string $prefix, int $padding, bool $yearly): void
    {
        if ($key === '' || strlen($key) > 20 || $prefix === '' || strlen($prefix) > 10 || $padding < 1 || $padding > 12) {
            throw new InvalidArgumentException("The sequence \"{$key}\" needs a key of 1 to 20 characters, a prefix of 1 to 10 and padding of 1 to 12.");
        }

        if ($key === self::JOURNAL && $yearly) {
            // The journal sequence's one row (year 0) is the ledger's writer lock (see Numbering::holdLedger()).
            throw new InvalidArgumentException('The journal sequence never restarts.');
        }

        $this->definitions[$key] = ['prefix' => $prefix, 'padding' => $padding, 'yearly' => $yearly];
    }

    /** Number entries of this kind from this sequence. */
    public function useForKind(string $kind, string $key): void
    {
        $this->definition($key);
        $this->kinds[$kind] = $key;
    }

    /** @return array{prefix: string, padding: int, yearly: bool} */
    public function definition(string $key): array
    {
        return $this->definitions[$key] ?? throw new InvalidArgumentException("No sequence \"{$key}\" is defined.");
    }

    public function has(string $key): bool
    {
        return isset($this->definitions[$key]);
    }

    /** The sequence that numbers an entry of this kind. */
    public function forKind(string $kind): string
    {
        return $this->kinds[$kind] ?? self::JOURNAL;
    }

    /** @return list<string> the sequences that number entries: the journal's, and each one a kind is mapped to */
    public function forEntries(): array
    {
        return array_values(array_unique([self::JOURNAL, ...array_values($this->kinds)]));
    }

    /** @return array<string, array{prefix: string, padding: int, yearly: bool}> */
    public function all(): array
    {
        return $this->definitions;
    }
}
