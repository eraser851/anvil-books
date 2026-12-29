<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

/**
 * An estimate being written (estimate_drafts). It may be incomplete and has
 * no number. Once issued, issued_estimate_id names the estimate it became and
 * the draft is read-only: changing or deleting an issued draft throws. Marking
 * a draft issued is the last change it takes.
 *
 * @property int $id
 * @property int|null $contact_id
 * @property string|null $estimate_date
 * @property string|null $good_until
 * @property string|null $introduction
 * @property string|null $notes
 * @property string|null $terms
 * @property int|null $replaces_estimate_id
 * @property int $version
 * @property int|null $issued_estimate_id
 * @property string|null $form_key
 * @property int|null $created_by
 */
#[Unguarded]
#[Table(name: 'estimate_drafts')]
class EstimateDraft extends Model
{
    protected static function booted(): void
    {
        static::updating(static function (self $draft): void {
            if ($draft->isIssued()) {
                throw new LogicException('An issued draft is read-only: it is the source of its estimate.');
            }
        });

        static::deleting(static function (self $draft): void {
            if ($draft->isIssued()) {
                throw new LogicException('An issued draft is never deleted: it is the source of its estimate.');
            }
        });
    }

    protected function casts(): array
    {
        return [
            'contact_id' => 'integer',
            'replaces_estimate_id' => 'integer',
            'version' => 'integer',
            'issued_estimate_id' => 'integer',
            'created_by' => 'integer',
        ];
    }

    public function isIssued(): bool
    {
        return $this->getOriginal('issued_estimate_id') !== null;
    }

    /** @return HasMany<EstimateDraftLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(EstimateDraftLine::class, 'draft_id')->orderBy('line_no');
    }

    /** @return BelongsTo<Contact, $this> */
    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class, 'contact_id');
    }

    /** @return BelongsTo<Estimate, $this> */
    public function issuedEstimate(): BelongsTo
    {
        return $this->belongsTo(Estimate::class, 'issued_estimate_id');
    }

    /** @return BelongsTo<Estimate, $this> */
    public function replaces(): BelongsTo
    {
        return $this->belongsTo(Estimate::class, 'replaces_estimate_id');
    }
}
