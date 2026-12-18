<?php

namespace App\Models;

use App\Ledger\Chart;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * An account of the chart (ledger_accounts). Its type, subtype and role come
 * from the fixed lists in App\Ledger\Chart. An account with lines is never
 * deleted (the lines' foreign key refuses it); it is retired.
 *
 * @property int $id
 * @property string $code
 * @property string $name
 * @property string $type
 * @property string $subtype
 * @property bool $contra
 * @property string|null $role
 * @property string|null $description
 * @property CarbonImmutable|null $retired_at
 */
#[Unguarded]
#[Table(name: 'ledger_accounts')]
class LedgerAccount extends Model
{
    protected function casts(): array
    {
        return [
            'contra' => 'boolean',
            'retired_at' => 'immutable_datetime',
        ];
    }

    /** @return HasMany<LedgerLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(LedgerLine::class, 'account_id');
    }

    /** "debit" or "credit": the side this account grows on. */
    public function normalSide(): string
    {
        return Chart::normalSide($this->type, $this->contra);
    }

    public function isRetired(): bool
    {
        return $this->retired_at !== null;
    }
}
