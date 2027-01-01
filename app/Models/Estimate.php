<?php

namespace App\Models;

use Anvil\Core\Money;
use App\Models\Concerns\InsertOnly;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * An issued estimate (estimates). INSERT-ONLY: once issued it never changes.
 * It posts nothing and names no entry. It keeps its own copy of everything
 * printed on it, and the SHA-256 of its stored PDF. replaces_estimate_id is
 * the earlier estimate it takes the place of; that one's row does not change.
 * What is invoiced of it is App\Estimates\EstimateReader's to say.
 *
 * @property int $id
 * @property string $number
 * @property int $contact_id
 * @property string $estimate_date
 * @property string|null $good_until
 * @property int|null $replaces_estimate_id
 * @property string $to_name
 * @property string|null $to_address
 * @property string|null $to_email
 * @property string $seller_name
 * @property string|null $seller_address
 * @property string|null $seller_phone
 * @property string|null $seller_email
 * @property string|null $tax_rate_name
 * @property int|null $tax_rate_millionths
 * @property bool $tax_exempt
 * @property string|null $tax_exempt_note
 * @property int $subtotal_minor
 * @property int $taxable_minor
 * @property int $exempt_minor
 * @property int $tax_minor
 * @property int $total_minor
 * @property string|null $introduction
 * @property string|null $notes
 * @property string|null $terms
 * @property string $pdf_sha256
 * @property CarbonImmutable $issued_at
 * @property int|null $issued_by
 */
#[Unguarded]
#[Table(name: 'estimates', timestamps: false)]
class Estimate extends Model
{
    use InsertOnly;

    protected function casts(): array
    {
        return [
            'contact_id' => 'integer',
            'replaces_estimate_id' => 'integer',
            'tax_rate_millionths' => 'integer',
            'tax_exempt' => 'boolean',
            'subtotal_minor' => 'integer',
            'taxable_minor' => 'integer',
            'exempt_minor' => 'integer',
            'tax_minor' => 'integer',
            'total_minor' => 'integer',
            'issued_at' => 'immutable_datetime',
            'issued_by' => 'integer',
        ];
    }

    public function total(): Money
    {
        return Money::ofMinor($this->total_minor);
    }

    /** @return HasMany<EstimateLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(EstimateLine::class, 'estimate_id')->orderBy('line_no');
    }

    /** @return BelongsTo<Contact, $this> */
    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class, 'contact_id');
    }

    /** @return BelongsTo<Estimate, $this> */
    public function replaces(): BelongsTo
    {
        return $this->belongsTo(self::class, 'replaces_estimate_id');
    }

    /** The estimate that took its place, if one was issued. @return HasOne<Estimate, $this> */
    public function replacedBy(): HasOne
    {
        return $this->hasOne(self::class, 'replaces_estimate_id');
    }

    /** Its answers, in the order recorded: the last one counts. @return HasMany<EstimateAnswer, $this> */
    public function answers(): HasMany
    {
        return $this->hasMany(EstimateAnswer::class, 'estimate_id')->orderBy('id');
    }
}
