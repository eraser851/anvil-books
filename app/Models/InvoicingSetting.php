<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;

/**
 * The install's invoicing defaults (invoicing_settings, one row with id 1):
 * the payment terms for a customer with none of its own, the note printed on
 * new invoices and the invoicing start date (NULL until set). Read and
 * written only through App\Invoicing\InvoicingSettings.
 *
 * @property int $id
 * @property int $terms_days
 * @property string|null $note
 * @property string|null $start_date
 */
#[Unguarded]
#[Table(name: 'invoicing_settings')]
class InvoicingSetting extends Model
{
    protected function casts(): array
    {
        return [
            'terms_days' => 'integer',
        ];
    }
}
