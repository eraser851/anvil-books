<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;

/**
 * The payables start date (payables_settings, one row with id 1), NULL until
 * set. Read and written only through App\Bills\PayablesSettings.
 *
 * @property int $id
 * @property string|null $start_date
 */
#[Unguarded]
#[Table(name: 'payables_settings')]
class PayablesSetting extends Model {}
