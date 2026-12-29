<?php

namespace App\Invoicing;

use Anvil\Core\Clock;
use App\History\Action;
use App\History\History;
use App\Ledger\Reasons;
use App\Ledger\Refusal;
use App\Ledger\Refused;
use App\Models\EstimateDraftLine;
use App\Models\EstimateLine;
use App\Models\Item;
use App\Models\LedgerAccount;
use App\Models\ScheduleLine;
use Illuminate\Support\Facades\DB;

/**
 * The items list (the invoicing plan's section B and V4): a short saved list
 * of what the business sells, which fills a line; the line keeps its own
 * copy, so changing, retiring or deleting an item never changes a document.
 *
 * Fields: ['name' => string (up to 120), 'description' => ?string,
 * 'unit_price_minor' => int (0 for one priced each time), 'account_id' =>
 * int (an income account in the chart, not retired), 'taxable' => bool]; for
 * a change, only the fields that change.
 *
 * Refused, with nothing written: no name (name_required), a field too long
 * (too_long), a unit price below zero or of a billion dollars or more
 * (price_invalid: a discount is a line typed with a negative price, not an
 * item), an account that is not an income account or is retired
 * (account_not_income), and deleting an item that any draft line, invoice
 * line, credit note line or schedule names (item_in_use: retire it instead). A
 * retired item can still be changed and brought back.
 *
 * Each write is one transaction and one history line. Each method joins the
 * caller's transaction when one is open.
 */
final class Items
{
    public const LIMITS = ['name' => 120, 'description' => 2000];

    /** The largest unit price, in minor units ($999,999,999.99). */
    public const MAX_UNIT_PRICE_MINOR = 99999999999;

    /**
     * @param  array{name: string, description?: string|null, unit_price_minor: int, account_id: int, taxable: bool}  $fields
     *
     * @throws Refused nothing was written
     */
    public function create(array $fields): Item
    {
        return DB::transaction(function () use ($fields): Item {
            $values = $this->normalised($fields, null);
            $this->refuse($values, null);

            $item = Item::query()->create($values + ['retired_at' => null]);
            History::record(Action::ITEM_CREATED, Action::SUBJECT_ITEM, $item->id, null, self::describe($item));

            return $item;
        });
    }

    /**
     * @param  array{name?: string, description?: string|null, unit_price_minor?: int, account_id?: int, taxable?: bool}  $fields
     *
     * @throws Refused nothing was written
     */
    public function change(Item|int $item, array $fields): Item
    {
        return DB::transaction(function () use ($item, $fields): Item {
            $item = $this->find($item);
            $values = $this->normalised($fields, $item);
            $before = self::describe($item);
            $changed = array_filter($values, static fn (mixed $value, string $key): bool => $before[$key] !== $value, ARRAY_FILTER_USE_BOTH);

            if ($changed === []) {
                return $item;
            }

            $this->refuse($values, $item);

            $item->fill($changed)->save();
            History::record(Action::ITEM_CHANGED, Action::SUBJECT_ITEM, $item->id, array_intersect_key($before, $changed), array_intersect_key(self::describe($item), $changed));

            return $item;
        });
    }

    /** Retire an item: it leaves the list a line is filled from. A retired item is left as it is. */
    public function retire(Item|int $item): Item
    {
        return DB::transaction(function () use ($item): Item {
            $item = $this->find($item);

            if ($item->retired_at !== null) {
                return $item;
            }

            $item->forceFill(['retired_at' => Clock::utc()])->save();
            History::record(Action::ITEM_RETIRED, Action::SUBJECT_ITEM, $item->id, ['retired_at' => null], ['retired_at' => $item->retired_at?->format('Y-m-d H:i:s')]);

            return $item;
        });
    }

    /** Bring a retired item back. One that is not retired is left as it is. */
    public function restore(Item|int $item): Item
    {
        return DB::transaction(function () use ($item): Item {
            $item = $this->find($item);

            if ($item->retired_at === null) {
                return $item;
            }

            $before = ['retired_at' => $item->retired_at->format('Y-m-d H:i:s')];
            $item->forceFill(['retired_at' => null])->save();
            History::record(Action::ITEM_RESTORED, Action::SUBJECT_ITEM, $item->id, $before, ['retired_at' => null]);

            return $item;
        });
    }

    /**
     * Delete an item no line names (one added by mistake). Refused while any
     * draft line, invoice line, credit note line, schedule or estimate names it.
     *
     * @throws Refused nothing was written
     */
    public function delete(Item|int $item): void
    {
        DB::transaction(function () use ($item): void {
            $item = $this->find($item);

            if ($this->inUse($item->id)) {
                throw Refused::because(Reasons::ITEM_IN_USE, "{$item->name} is on a draft or an invoice, so it can't be deleted. Retire it instead.");
            }

            if (ScheduleLine::query()->where('item_id', $item->id)->exists()) {
                throw Refused::because(Reasons::ITEM_IN_USE, "{$item->name} is on a schedule, so it can't be deleted. Retire it instead.");
            }

            if (self::onAnEstimate($item->id)) {
                throw Refused::because(Reasons::ITEM_IN_USE, "{$item->name} is on an estimate, so it can't be deleted. Retire it instead.");
            }

            $before = self::describe($item);
            $id = $item->id;
            $item->delete();
            History::record(Action::ITEM_DELETED, Action::SUBJECT_ITEM, $id, $before, null);
        });
    }

    /** Whether any draft line, invoice line or credit note line names the item. */
    public function inUse(int $itemId): bool
    {
        foreach (['invoice_draft_lines', 'invoice_lines', 'credit_note_lines'] as $table) {
            if (DB::table($table)->where('item_id', $itemId)->exists()) {
                return true;
            }
        }

        return false;
    }

    /** Whether any line of an estimate or its draft names the item. */
    private static function onAnEstimate(int $itemId): bool
    {
        return EstimateDraftLine::query()->where('item_id', $itemId)->exists() || EstimateLine::query()->where('item_id', $itemId)->exists();
    }

    /** @return array{name: string, description: string|null, unit_price_minor: int, account_id: int, taxable: bool} */
    public static function describe(Item $item): array
    {
        return [
            'name' => $item->name,
            'description' => $item->description,
            'unit_price_minor' => (int) $item->unit_price_minor,
            'account_id' => (int) $item->account_id,
            'taxable' => (bool) $item->taxable,
        ];
    }

    /**
     * @param  array<string, mixed>  $fields
     * @return array{name: string, description: string|null, unit_price_minor: mixed, account_id: mixed, taxable: bool}
     */
    private function normalised(array $fields, ?Item $existing): array
    {
        $description = array_key_exists('description', $fields) ? $fields['description'] : $existing?->description;
        $description = $description === null || trim((string) $description) === '' ? null : trim((string) $description);

        return [
            'name' => array_key_exists('name', $fields) ? trim((string) $fields['name']) : (string) $existing?->name,
            'description' => $description,
            'unit_price_minor' => array_key_exists('unit_price_minor', $fields) ? $fields['unit_price_minor'] : $existing?->unit_price_minor,
            'account_id' => array_key_exists('account_id', $fields) ? $fields['account_id'] : $existing?->account_id,
            'taxable' => array_key_exists('taxable', $fields) ? (bool) $fields['taxable'] : (bool) $existing?->taxable,
        ];
    }

    /**
     * @param  array{name: string, description: string|null, unit_price_minor: mixed, account_id: mixed, taxable: bool}  $values
     *
     * @throws Refused
     */
    private function refuse(array $values, ?Item $existing): void
    {
        $refusals = [];

        if ($values['name'] === '') {
            $refusals[] = Refusal::of(Reasons::NAME_REQUIRED, 'Give the item a name.');
        }

        foreach (self::LIMITS as $field => $limit) {
            if ($values[$field] !== null && mb_strlen($values[$field]) > $limit) {
                $refusals[] = Refusal::of(Reasons::TOO_LONG, ($field === 'name' ? 'An item\'s name' : 'An item\'s description')." is at most {$limit} characters.");
            }
        }

        $price = $values['unit_price_minor'];

        if (! is_int($price) || $price < 0 || $price > self::MAX_UNIT_PRICE_MINOR) {
            $refusals[] = Refusal::of(Reasons::PRICE_INVALID);
        }

        $account = is_int($values['account_id']) ? LedgerAccount::query()->find($values['account_id']) : null;
        $accountChanges = $existing === null || $existing->account_id !== $values['account_id'];

        // An item kept on an account retired since is still an item; a new or changed one needs a live income account.
        if ($account === null || $account->type !== 'income' || ($accountChanges && $account->isRetired())) {
            $refusals[] = Refusal::of(Reasons::ACCOUNT_NOT_INCOME);
        }

        if ($refusals !== []) {
            throw new Refused($refusals);
        }
    }

    private function find(Item|int $item): Item
    {
        return Item::query()->whereKey($item instanceof Item ? $item->id : $item)->lockForUpdate()->firstOrFail();
    }
}
