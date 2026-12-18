<?php

namespace App\Models\Concerns;

use App\Ledger\InsertOnlyTables;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;

/**
 * For a model whose table is insert-only: a row is added once and never
 * changed or deleted. Saving a changed model, deleting one, and every bulk
 * change through the model's queries throw InsertOnlyException.
 *
 * Three layers keep the rule, and the application never depends on the last:
 * this trait (model events and InsertOnlyBuilder), the static check
 * scripts/check-ledger-writes.php (no query-builder update or delete on these
 * tables anywhere in the code), and on MySQL and MariaDB the guard pack's
 * triggers (database/guards). All three read their tables from the one list,
 * App\Ledger\InsertOnlyTables: a model whose table is not on it is refused.
 *
 * @mixin Model
 */
trait InsertOnly
{
    public static function bootInsertOnly(): void
    {
        static::updating(static function (Model $model): never {
            throw InsertOnlyException::forTable($model->getTable(), 'changed');
        });

        static::deleting(static function (Model $model): never {
            throw InsertOnlyException::forTable($model->getTable(), 'deleted');
        });
    }

    /**
     * A model whose table is not on the list is a mistake: the check script and the guard pack would not know it.
     * Checked when the model first queries (its #[Table] attribute is not yet read while it is being built).
     */
    protected function assertListedAsInsertOnly(): void
    {
        if (! InsertOnlyTables::contains($this->getTable())) {
            throw new \LogicException(static::class.' uses InsertOnly, but its table '.$this->getTable().' is not in App\Ledger\InsertOnlyTables::TABLES.');
        }
    }

    /**
     * @param  Builder  $query
     * @return InsertOnlyBuilder<static>
     */
    public function newEloquentBuilder($query): InsertOnlyBuilder
    {
        $this->assertListedAsInsertOnly();

        return new InsertOnlyBuilder($query);
    }
}
