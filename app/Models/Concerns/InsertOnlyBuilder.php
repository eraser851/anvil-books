<?php

namespace App\Models\Concerns;

use Closure;
use Illuminate\Database\Eloquent\Builder;

/**
 * The Eloquent query builder of an insert-only model: it reads and inserts as
 * usual, and refuses every way Eloquent has to change or delete rows in bulk
 * (update, upsert, touch, increment and decrement, delete, forceDelete,
 * truncate). Model events catch a change to one model; this catches the
 * queries that skip events (Model::withoutEvents, saveQuietly, deleteQuietly,
 * a relation's update). A query written with DB::table() does not come
 * through here: scripts/check-ledger-writes.php refuses those, and the guard
 * pack's triggers refuse them on MySQL and MariaDB.
 *
 * @template TModel of \Illuminate\Database\Eloquent\Model
 *
 * @extends Builder<TModel>
 */
class InsertOnlyBuilder extends Builder
{
    public function update(array $values)
    {
        $this->refuse('changed');
    }

    public function upsert(array $values, $uniqueBy, $update = null)
    {
        $this->refuse('changed');
    }

    public function updateOrInsert(array $attributes, array|Closure $values = [])
    {
        $this->refuse('changed');
    }

    public function touch($column = null)
    {
        $this->refuse('changed');
    }

    public function increment($column, $amount = 1, array $extra = [])
    {
        $this->refuse('changed');
    }

    public function decrement($column, $amount = 1, array $extra = [])
    {
        $this->refuse('changed');
    }

    public function incrementEach(array $columns, array $extra = [])
    {
        $this->refuse('changed');
    }

    public function decrementEach(array $columns, array $extra = [])
    {
        $this->refuse('changed');
    }

    public function delete()
    {
        $this->refuse('deleted');
    }

    public function forceDelete()
    {
        $this->refuse('deleted');
    }

    public function truncate(): never
    {
        $this->refuse('deleted');
    }

    private function refuse(string $what): never
    {
        throw InsertOnlyException::forTable($this->model->getTable(), $what);
    }
}
