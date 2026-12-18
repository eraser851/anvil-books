<?php

namespace App\Models\Concerns;

use LogicException;

/**
 * Something tried to change or delete a row of an insert-only table (the
 * ledger's entries and lines, the lock changes, the history). It is a mistake
 * in the code, never something a person can cause, so nothing catches it: a
 * posted entry is corrected by a new entry that reverses it, never by changing
 * it.
 */
final class InsertOnlyException extends LogicException
{
    public static function forTable(string $table, string $what): self
    {
        return new self("The table {$table} is insert-only: its rows are never {$what}. A posted entry is corrected by a new entry that reverses it.");
    }
}
