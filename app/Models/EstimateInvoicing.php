<?php

namespace App\Models;

use App\Invoicing\RequestKeys;
use App\Models\Concerns\InsertOnly;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One line of an estimate copied to an invoice draft (estimate_invoicings).
 * INSERT-ONLY. It names the draft by a plain number, since a discarded draft is
 * deleted; draft_line_no is the line's place in it as it was copied. The rows of
 * one copy share a request_key. Whether the line counts as invoiced now is
 * App\Estimates\LinePlaces' to say.
 *
 * @property int $id
 * @property int $estimate_line_id
 * @property int $invoice_draft_id
 * @property int $draft_line_no
 * @property string $request_key
 * @property CarbonImmutable $recorded_at
 * @property int|null $recorded_by
 */
#[Unguarded]
#[Table(name: 'estimate_invoicings', timestamps: false)]
class EstimateInvoicing extends Model
{
    use InsertOnly;

    protected function casts(): array
    {
        return [
            'estimate_line_id' => 'integer',
            'invoice_draft_id' => 'integer',
            'draft_line_no' => 'integer',
            'recorded_at' => 'immutable_datetime',
            'recorded_by' => 'integer',
        ];
    }

    /** @return BelongsTo<EstimateLine, $this> */
    public function line(): BelongsTo
    {
        return $this->belongsTo(EstimateLine::class, 'estimate_line_id');
    }

    /** Whether a draft with this row's number is the one the line was copied to, and not a later one that was given the number again. */
    public function isTo(?InvoiceDraft $draft): bool
    {
        return $draft !== null && $draft->id === $this->invoice_draft_id && $draft->form_key === RequestKeys::asFormKey($this->request_key);
    }
}
