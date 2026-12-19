<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;

/**
 * A sales tax rate (sales_tax_rates): its name, the rate in millionths (8% is
 * 80000) and the date it starts. It is in force from that date until the next
 * rate starts; one start date per rate (a unique key). Written only through
 * App\Invoicing\SalesTaxRates.
 *
 * @property int $id
 * @property string $name
 * @property int $rate_millionths
 * @property string $starts_on
 */
#[Unguarded]
#[Table(name: 'sales_tax_rates')]
class SalesTaxRate extends Model
{
    protected function casts(): array
    {
        return [
            'rate_millionths' => 'integer',
        ];
    }
}
