<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;

/**
 * A numbering sequence (sequences): the key ("journal", "opening"), the prefix
 * ("J-"), the next number and how many digits it is padded to. A sequence
 * that resets each year has one row per year; one that never resets has year 0.
 * The row is locked and advanced only inside the posting transaction.
 *
 * @property int $id
 * @property string $key
 * @property string $prefix
 * @property int $next_number
 * @property int $padding
 * @property bool $yearly
 * @property int $year
 */
#[Unguarded]
#[Table(name: 'sequences')]
class Sequence extends Model
{
    protected function casts(): array
    {
        return [
            'next_number' => 'integer',
            'padding' => 'integer',
            'yearly' => 'boolean',
            'year' => 'integer',
        ];
    }

    /** A number as this sequence writes it: "J-0042", or "INV-2027-0042" for a sequence that restarts each year. */
    public function format(int $number): string
    {
        $year = $this->yearly && $this->year > 0 ? $this->year.'-' : '';

        return $this->prefix.$year.str_pad((string) $number, $this->padding, '0', STR_PAD_LEFT);
    }
}
