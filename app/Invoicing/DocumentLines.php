<?php

namespace App\Invoicing;

use App\Ledger\Reasons;
use App\Ledger\Refusal;
use App\Models\Item;
use App\Models\LedgerAccount;
use InvalidArgumentException;

/**
 * The lines of an invoice draft and of a credit note, read and checked by the
 * same rules (the invoicing plan's sections B, C and D: "lines as on an
 * invoice"). A line: ['item_id' => ?int, 'description' => ?string,
 * 'quantity' => ?string ("2.25"), 'unit_price_minor' => ?int (below zero for
 * a discount), 'account_id' => ?int, 'taxable' => bool]. A line that names an
 * item copies from it whatever it leaves out (its description, unit price,
 * account and taxable choice); the line keeps its own copy.
 *
 * kept() turns lines as given into lines as the tables keep them, and names
 * what cannot be kept; refusals() names what stops a document with those
 * lines from being issued.
 */
final class DocumentLines
{
    public const MAX_LINES = 200;

    public const DESCRIPTION_LIMIT = 2000;

    /** The largest unit price either way, in cents ($999,999,999.99). */
    public const MAX_PRICE_MINOR = 99999999999;

    /**
     * The lines as the tables keep them. Every problem is added to $refusals.
     *
     * @param  list<array<string, mixed>>  $given
     * @param  list<Refusal>  $refusals
     * @param  string  $document  "An invoice" or "A credit note", for the sentence about too many lines
     * @return list<array{item_id: int|null, description: string|null, quantity: string|null, unit_price_minor: mixed, account_id: mixed, taxable: bool}>
     */
    public static function kept(array $given, array &$refusals, string $document): array
    {
        $given = array_values($given);

        if (count($given) > self::MAX_LINES) {
            $refusals[] = Refusal::of(Reasons::TOO_LONG, $document.' has at most '.self::MAX_LINES.' lines.');

            return [];
        }

        $lines = [];

        foreach ($given as $index => $line) {
            $no = $index + 1;
            $item = null;

            if (($line['item_id'] ?? null) !== null) {
                $item = is_int($line['item_id']) ? Item::query()->find($line['item_id']) : null;

                if ($item === null) {
                    $refusals[] = Refusal::of(Reasons::UNKNOWN_ITEM, "Line {$no} names an item that is not in the items list.", $no);
                }
            }

            // What the line leaves out comes from its item.
            if ($item !== null) {
                $line += [
                    'description' => $item->description ?? $item->name,
                    'unit_price_minor' => $item->unit_price_minor,
                    'account_id' => $item->account_id,
                    'taxable' => (bool) $item->taxable,
                ];
            }

            $kept = [
                'item_id' => $item?->id,
                'description' => self::text($line['description'] ?? null),
                'quantity' => null,
                'unit_price_minor' => $line['unit_price_minor'] ?? null,
                'account_id' => $line['account_id'] ?? null,
                'taxable' => (bool) ($line['taxable'] ?? false),
            ];

            $quantity = self::text($line['quantity'] ?? null);

            if ($quantity !== null) {
                try {
                    $kept['quantity'] = Quantity::normalise($quantity);
                } catch (InvalidArgumentException) {
                    $refusals[] = Refusal::of(Reasons::QUANTITY_INVALID, "Line {$no}'s quantity is not a number with at most 10 digits before the point and 4 after.", $no);
                }
            }

            if ($kept['description'] !== null && mb_strlen($kept['description']) > self::DESCRIPTION_LIMIT) {
                $refusals[] = Refusal::of(Reasons::TOO_LONG, "Line {$no}'s description is at most ".self::DESCRIPTION_LIMIT.' characters.', $no);
            }

            $price = $kept['unit_price_minor'];

            if ($price !== null && (! is_int($price) || abs($price) > self::MAX_PRICE_MINOR)) {
                $refusals[] = Refusal::of(Reasons::PRICE_INVALID, "Line {$no}'s unit price must be less than \$1,000,000,000.00 either way.", $no);
            }

            if ($kept['account_id'] !== null && (! is_int($kept['account_id']) || ! LedgerAccount::query()->whereKey($kept['account_id'])->exists())) {
                $refusals[] = Refusal::of(Reasons::UNKNOWN_ACCOUNT, "Line {$no} names an account that is not in the chart.", $no);
            }

            $lines[] = $kept;
        }

        return $lines;
    }

    /**
     * What stops lines from being issued: none at all, a line with no
     * description, a quantity not above zero, no unit price or an amount of
     * $0.00, an account that is not an income account in the chart and not
     * retired. $lines carry their amount_minor, as the figures give it.
     *
     * @param  list<array<string, mixed>>  $lines
     * @param  string  $noLines  the sentence for a document with no lines
     * @return list<Refusal>
     */
    public static function refusals(array $lines, InvoiceFigures $figures, string $noLines): array
    {
        $refusals = [];

        if ($lines === []) {
            $refusals[] = Refusal::of(Reasons::NO_LINES, $noLines);
        }

        $accountIds = array_values(array_unique(array_filter(array_column($lines, 'account_id'), static fn (mixed $id): bool => $id !== null)));
        $accounts = $accountIds === [] ? [] : LedgerAccount::query()->whereIn('id', $accountIds)->get()->keyBy('id')->all();

        foreach ($lines as $index => $line) {
            $no = $index + 1;

            if ($line['description'] === null || trim($line['description']) === '') {
                $refusals[] = Refusal::of(Reasons::DESCRIPTION_REQUIRED, "Line {$no} needs a description.", $no);
            }

            if ($line['quantity'] === null) {
                $refusals[] = Refusal::of(Reasons::QUANTITY_NOT_ABOVE_ZERO, "Line {$no} has no quantity.", $no);
            } elseif (Quantity::decimal($line['quantity'])->isNegativeOrZero()) {
                $refusals[] = Refusal::of(Reasons::QUANTITY_NOT_ABOVE_ZERO, "Line {$no}'s quantity must be above zero.", $no);
            }

            if ($line['unit_price_minor'] === null) {
                $refusals[] = Refusal::of(Reasons::ZERO_LINE, "Line {$no} has no unit price.", $no);
            } elseif ($line['amount_minor'] === 0 && ! $figures->tooLarge) {
                $refusals[] = Refusal::of(Reasons::ZERO_LINE, "Line {$no} is \$0.00. Give it a quantity and a price, or remove it.", $no);
            }

            $account = $line['account_id'] === null ? null : ($accounts[$line['account_id']] ?? null);

            if ($account === null || $account->type !== 'income' || $account->isRetired()) {
                $refusals[] = Refusal::of(Reasons::ACCOUNT_NOT_INCOME, $account === null
                    ? "Line {$no} names no income account."
                    : "Line {$no} names {$account->code} {$account->name}. Choose an income account that is not retired.", $no);
            }
        }

        return $refusals;
    }

    /**
     * The lines with their amounts, as the figures give them.
     *
     * @param  list<array<string, mixed>>  $lines
     * @return list<array<string, mixed>>
     */
    public static function withAmounts(array $lines, InvoiceFigures $figures): array
    {
        foreach ($lines as $index => $line) {
            $lines[$index]['amount_minor'] = $figures->lineAmounts[$index];
        }

        return $lines;
    }

    private static function text(mixed $value): ?string
    {
        $value = $value === null ? '' : trim((string) $value);

        return $value === '' ? null : $value;
    }
}
