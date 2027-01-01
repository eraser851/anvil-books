<?php

namespace App\History\Kinds;

use App\History\Record;
use App\History\Row;
use App\History\Values;
use App\Http\Books\Figures;
use App\Http\Sales\Settling;
use App\Models\Expense;
use Closure;

/** What the kinds of record have in common: small words, documents by their type and number, and a draft's lines. */
final class Words
{
    /** " from Pinecrest Senior Living", or nothing when there is no name. */
    public static function after(string $word, string $name): string
    {
        return $name === '' ? '' : "{$word}{$name}";
    }

    /** "a", "a and b", "a, b and c" @param  list<string>  $of */
    public static function listed(array $of): string
    {
        $last = array_pop($of);

        return $of === [] ? (string) $last : implode(', ', $of)." and {$last}";
    }

    /** "added" when nothing was there, "removed" when nothing is, "changed" otherwise: for a value that may be empty. */
    public static function verb(Record $of, string ...$keys): string
    {
        $was = array_filter($keys, static fn (string $key): bool => ! in_array($of->was->raw($key), [null, ''], true));
        $is = array_filter($keys, static fn (string $key): bool => ! in_array($of->is->raw($key), [null, ''], true));

        return match (true) {
            $was === [] && count($is) === count($keys) => 'added',
            $is === [] && count($was) === count($keys) => 'removed',
            default => 'changed',
        };
    }

    /** "Expense 12", "Refund 27", "Tax payment 21" */
    public static function expense(Record $of, ?int $id): string
    {
        return $id === null ? 'Expense' : match ($of->names->get('expense', $id)?->kind) {
            Expense::KIND_VENDOR_REFUND => "Refund {$id}",
            Expense::KIND_SALES_TAX_PAYMENT => "Tax payment {$id}",
            default => "Expense {$id}",
        };
    }

    /** What a credit or a payment that was drawn from is called: "CI-0001", "Payment 3", "Vendor credit 2", "Bill payment 4". */
    public static function source(Values $of, bool $vendors): string
    {
        $id = $of->whole('from_id');
        $type = $of->oneOf('from_type', $vendors
            ? ['payment' => 'Bill payment', 'credit' => 'Vendor credit']
            : ['payment' => 'Payment', 'credit_note' => 'credit_note', 'write_off' => 'the write-off']);

        return match (true) {
            $type === 'credit_note' => (string) $of->names->get('credit_note', $id)?->number,
            $type === 'the write-off' => $type,
            default => trim("{$type} {$id}"),
        };
    }

    /** "$330.00 from CI-0001" */
    public static function drawn(Values $of, bool $vendors): string
    {
        $of->leave('application_id', 'invoice_id');

        return $of->money('amount_minor').self::after(' from ', self::source($of, $vendors));
    }

    /** "1044: $495.00", and where the credit came from when it is another than the record's own: "INV-1052: $175.00 from Payment 3". */
    public static function onInvoice(Values $of, bool $source = false): string
    {
        $of->leave('application_id');
        $number = $of->text('number');
        $invoice = $of->names->get('invoice', $of->whole('invoice_id'));
        $number = $number === '' ? (string) $invoice?->number : $number;
        $from = self::source($of, false);

        return ($number === '' ? 'An invoice' : $number).': '.$of->money('amount_minor').($source ? self::after(' from ', $from) : '');
    }

    /** "Bill 3: $265.60" */
    public static function onBill(Values $of, bool $source = false): string
    {
        $of->leave('application_id');
        $from = self::source($of, true);

        return trim('Bill '.$of->whole('vendor_bill_id')).': '.$of->money('amount_minor').($source ? self::after(' from ', $from) : '');
    }

    /** "6030 Van fuel: $48.00": where the amount of a document went. */
    public static function onAccount(Values $of): string
    {
        $account = $of->account('account_id');

        return ($account === '' ? 'An account' : $account).': '.$of->money('amount_minor');
    }

    /** "$150.00 debit" */
    public static function side(Values $of): string
    {
        $minor = $of->whole('amount_minor');

        return $minor === null ? '' : Settling::words(abs($minor)).($minor < 0 ? ' credit' : ' debit');
    }

    /** One line of an invoice or an estimate: "Piano tuning, 2 at $165.00, 4010 Tuning income, taxed". */
    public static function saleLine(Values $line): string
    {
        $line->item('item_id');
        $line->yesOrNo('taxable');
        $at = trim($line->quantity('quantity').self::after(' at ', $line->money('unit_price_minor')));

        return implode(', ', array_filter([$line->text('description'), $at, $line->account('account_id'), $line->yes('taxable') === '' ? '' : 'taxed'], static fn (string $part): bool => $part !== ''));
    }

    /** One line of a journal entry: "1010 Checking, $150.00 debit, Keyline Parts Supply, Parts for May". */
    public static function entryLine(Values $line): string
    {
        return implode(', ', array_filter([$line->account('account_id'), self::side($line), $line->contact('contact_id'), $line->text('memo')], static fn (string $part): bool => $part !== ''));
    }

    /**
     * The fields of a line of an invoice or an estimate, for a change (gap G24).
     *
     * @return array<string, array{string, Closure(Values): string}>
     */
    public static function saleFields(): array
    {
        return [
            'Description' => ['description', static fn (Values $of): string => $of->text('description')],
            'Quantity' => ['quantity', static fn (Values $of): string => $of->quantity('quantity')],
            'Unit price' => ['unit_price_minor', static fn (Values $of): string => $of->money('unit_price_minor')],
            'Account' => ['account_id', static fn (Values $of): string => $of->account('account_id')],
            'Taxed' => ['taxable', static fn (Values $of): string => $of->yesOrNo('taxable')],
            'Item' => ['item_id', static fn (Values $of): string => $of->item('item_id')],
        ];
    }

    /** What a void holds, whatever was voided. @return list<Row|null> */
    public static function void(Record $of, ?Row ...$more): array
    {
        $of->is->leave('void_id');

        return [
            new Row('Date of the void', $of->is->date('void_date')),
            new Row('Reason', $of->is->text('reason')),
            $of->entryNumbered('Reversed by', $of->is, 'reversal'),
            ...$more,
        ];
    }

    /** Retired on which day, or no longer. */
    public static function retired(Record $of): ?Row
    {
        $of->was->leave('version');
        $of->is->leave('version');

        return $of->change('Retired on', 'retired_at', static fn (Values $values): string => $values->dayOf('retired_at'));
    }

    /** Where a draft is today: what it became, or the draft itself; nothing when it was discarded. */
    public static function draftNow(Record $of, string $draft, ?int $id): ?Row
    {
        $now = $of->names->get($draft, $id);

        if ($now === null || ! $of->names->isLastDraft($draft, $id, $of->entry->id)) {
            return null;
        }

        [$label, $edit, $became, $number, $page] = match ($draft) {
            'estimate_draft' => ['Estimate draft', 'sales.estimates.drafts.edit', $now->issued_estimate_id, 'estimate', 'sales.estimates.show'],
            'journal_draft' => ['Journal entry draft', 'journal.edit', $now->posted_entry_id, 'entry', 'journal.entry'],
            default => ['Invoice draft', 'sales.drafts.edit', $now->issued_invoice_id, 'invoice', 'sales.invoice'],
        };

        return $became === null
            ? $of->link($label, 'The draft as it is now', $edit, $id)
            : $of->link('The draft became', (string) $of->names->get($number, (int) $became)?->number, $page, (int) $became);
    }

    public static function numbered(string $what, ?int $id): string
    {
        return $id === null ? $what : "{$what} {$id}";
    }

    public static function counted(?int $count, string $one, string $many): string
    {
        return $count === null ? '' : Figures::count($count, $one, $many);
    }
}
