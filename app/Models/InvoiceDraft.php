<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

/**
 * An invoice being written (invoice_drafts). It may be incomplete, posts
 * nothing and has no number. Once issued, issued_invoice_id names the invoice
 * it became and the draft is read-only: changing or deleting an issued draft
 * throws. Marking a draft issued is the last change it takes.
 *
 * @property int $id
 * @property int|null $contact_id
 * @property string|null $issue_date
 * @property string|null $due_date
 * @property int|null $terms_days
 * @property string|null $note
 * @property string|null $memo
 * @property int|null $copied_from_invoice_id
 * @property int $version
 * @property int|null $issued_invoice_id
 * @property string|null $form_key
 * @property int|null $created_by
 */
#[Unguarded]
#[Table(name: 'invoice_drafts')]
class InvoiceDraft extends Model
{
    protected static function booted(): void
    {
        static::updating(static function (self $draft): void {
            if ($draft->getOriginal('issued_invoice_id') !== null) {
                throw new LogicException('An issued draft is read-only: it is the source of its invoice.');
            }
        });

        static::deleting(static function (self $draft): void {
            if ($draft->getOriginal('issued_invoice_id') !== null) {
                throw new LogicException('An issued draft is never deleted: it is the source of its invoice.');
            }
        });
    }

    protected function casts(): array
    {
        return [
            'contact_id' => 'integer',
            'terms_days' => 'integer',
            'copied_from_invoice_id' => 'integer',
            'version' => 'integer',
            'issued_invoice_id' => 'integer',
            'created_by' => 'integer',
        ];
    }

    public function isIssued(): bool
    {
        return $this->getOriginal('issued_invoice_id') !== null;
    }

    /** @return HasMany<InvoiceDraftLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(InvoiceDraftLine::class, 'draft_id')->orderBy('line_no');
    }

    /** @return BelongsTo<Contact, $this> */
    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class, 'contact_id');
    }

    /** @return BelongsTo<Invoice, $this> */
    public function issuedInvoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class, 'issued_invoice_id');
    }

    /** @return BelongsTo<Invoice, $this> */
    public function copiedFrom(): BelongsTo
    {
        return $this->belongsTo(Invoice::class, 'copied_from_invoice_id');
    }
}
