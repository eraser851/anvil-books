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

/**
 * Money paid out of a bank or card account (expenses). kind is "expense",
 * "vendor_refund" (money a vendor paid back, into the account) or
 * "sales_tax_payment" (money paid to a tax agency). INSERT-ONLY: one recorded
 * by mistake is voided; a refund, a void or a receipt is a row of its own,
 * and its status is worked out from them. Its lines add up to its amount.
 *
 * @property int $id
 * @property string $kind
 * @property int|null $contact_id the vendor; NULL only for an expense
 * @property string $expense_date
 * @property int $account_id the bank or card account the money left, or came into for a refund
 * @property int $amount_minor
 * @property string|null $method
 * @property string|null $reference
 * @property string|null $memo
 * @property int|null $refunds_expense_id the expense a vendor refund gives back, when it names one
 * @property string|null $tax_from the first day a sales tax payment covers
 * @property string|null $tax_to the last day a sales tax payment covers
 * @property int|null $copied_from_expense_id the voided expense this one corrects
 * @property int $entry_id
 * @property string $request_key
 * @property CarbonImmutable $recorded_at
 * @property int|null $recorded_by
 */
#[Unguarded]
#[Table(name: 'expenses', timestamps: false)]
class Expense extends Model
{
    use InsertOnly;

    public const KIND_EXPENSE = 'expense';

    public const KIND_VENDOR_REFUND = 'vendor_refund';

    public const KIND_SALES_TAX_PAYMENT = 'sales_tax_payment';

    /** What a void or a receipt calls a row of this table, whatever its kind (their document_type). */
    public const DOCUMENT_TYPE = 'expense';

    /** The methods a payment is labelled with: labels only, nothing is processed. */
    public const METHODS = ['check', 'debit_card', 'card', 'bank_transfer', 'cash', 'other'];

    protected function casts(): array
    {
        return [
            'contact_id' => 'integer',
            'account_id' => 'integer',
            'amount_minor' => 'integer',
            'refunds_expense_id' => 'integer',
            'copied_from_expense_id' => 'integer',
            'entry_id' => 'integer',
            'recorded_at' => 'immutable_datetime',
            'recorded_by' => 'integer',
        ];
    }

    public function amount(): Money
    {
        return Money::ofMinor($this->amount_minor);
    }

    /** "Expense 14", "Refund 7", "Tax payment 21": what it is known by. The three kinds share one run of ids. */
    public function label(): string
    {
        return match ($this->kind) {
            self::KIND_VENDOR_REFUND => "Refund {$this->id}",
            self::KIND_SALES_TAX_PAYMENT => "Tax payment {$this->id}",
            default => "Expense {$this->id}",
        };
    }

    /** @return HasMany<ExpenseLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(ExpenseLine::class, 'expense_id')->orderBy('line_no');
    }

    /** @return BelongsTo<Contact, $this> */
    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class, 'contact_id');
    }

    /** The bank or card account. @return BelongsTo<LedgerAccount, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(LedgerAccount::class, 'account_id');
    }

    /** @return BelongsTo<LedgerEntry, $this> */
    public function entry(): BelongsTo
    {
        return $this->belongsTo(LedgerEntry::class, 'entry_id');
    }

    /** The expense a vendor refund gives back. @return BelongsTo<Expense, $this> */
    public function refundedExpense(): BelongsTo
    {
        return $this->belongsTo(self::class, 'refunds_expense_id');
    }

    /** The vendor refunds that name this expense, void ones included. @return HasMany<Expense, $this> */
    public function refunds(): HasMany
    {
        return $this->hasMany(self::class, 'refunds_expense_id')->orderBy('id');
    }

    /** The voided expense this one was copied from. @return BelongsTo<Expense, $this> */
    public function copiedFrom(): BelongsTo
    {
        return $this->belongsTo(self::class, 'copied_from_expense_id');
    }
}
