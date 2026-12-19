<?php

namespace App\Http\Controllers\Sales;

use Anvil\Core\AmountException;
use Anvil\Core\AmountParser;
use Anvil\Core\Money;
use App\Http\Books\Problems;
use App\Http\Controllers\Controller;
use App\Http\Sales\SalesChoices;
use App\Invoicing\InvoicingSettings;
use App\Invoicing\Items;
use App\Ledger\Reasons;
use App\Ledger\Refused;
use App\Models\Item;
use App\Models\LedgerAccount;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Sales › Items (mockups/books-0.7: items, items-empty, item-form): what the
 * business sells, saved so a line is filled in one choice, and an item's
 * form, with retiring and bringing back. The rules are App\Invoicing\Items'.
 */
class ItemsController extends Controller
{
    public function __construct(
        private readonly Items $items,
        private readonly InvoicingSettings $settings,
    ) {}

    public function index(): Response
    {
        $items = Item::query()->orderBy('name')->orderBy('id')->get();
        $startDate = $this->settings->startDate();

        if ($items->isEmpty()) {
            return response()->view('invoicing.items.empty', ['startDate' => $startDate]);
        }

        return response()->view('invoicing.items.index', [
            'items' => $items,
            'accounts' => LedgerAccount::query()->whereIn('id', $items->pluck('account_id')->all())->orderBy('id')->get()->keyBy('id'),
            'startDate' => $startDate,
        ]);
    }

    public function create(): Response
    {
        return $this->form(null, self::values(null), new Problems);
    }

    public function store(Request $request): Response|RedirectResponse
    {
        $values = self::typed($request);
        $problems = new Problems;
        $fields = self::fields($values, $problems);

        if ($fields === null) {
            return $this->form(null, $values, $problems, 422);
        }

        try {
            $item = $this->items->create($fields);
        } catch (Refused $refused) {
            return $this->form(null, $values, self::problems($refused), 422);
        }

        return redirect()->route('sales.items')->with('status', "{$item->name} is added.");
    }

    public function edit(Item $item): Response
    {
        return $this->form($item, self::values($item), new Problems);
    }

    public function update(Request $request, Item $item): Response|RedirectResponse
    {
        $values = self::typed($request);
        $problems = new Problems;
        $fields = self::fields($values, $problems);

        if ($fields === null) {
            return $this->form($item, $values, $problems, 422);
        }

        try {
            $this->items->change($item, $fields);
        } catch (Refused $refused) {
            return $this->form($item, $values, self::problems($refused), 422);
        }

        return redirect()->route('sales.items.edit', $item)->with('status', 'Saved.');
    }

    public function retire(Item $item): RedirectResponse
    {
        $this->items->retire($item);

        return redirect()->route('sales.items.edit', $item)->with('status', "{$item->name} is retired: no longer offered on new lines.");
    }

    public function restore(Item $item): RedirectResponse
    {
        $this->items->restore($item);

        return redirect()->route('sales.items.edit', $item)->with('status', "{$item->name} is back in the list.");
    }

    /** @param array{name: string, price: string, description: string, account: string, taxable: bool} $values */
    private function form(?Item $item, array $values, Problems $problems, int $code = 200): Response
    {
        return response()->view('invoicing.items.form', [
            'item' => $item,
            'values' => $values,
            'problems' => $problems,
            'accounts' => SalesChoices::incomeAccounts(ctype_digit($values['account']) ? [(int) $values['account']] : []),
        ], $code);
    }

    /** @return array{name: string, price: string, description: string, account: string, taxable: bool} */
    private static function values(?Item $item): array
    {
        return [
            'name' => (string) $item?->name,
            'price' => $item === null || (int) $item->unit_price_minor === 0 ? '' : Money::ofMinor((int) $item->unit_price_minor)->toPlainString(),
            'description' => (string) $item?->description,
            'account' => $item === null ? '' : (string) $item->account_id,
            'taxable' => (bool) $item?->taxable,
        ];
    }

    /** @return array{name: string, price: string, description: string, account: string, taxable: bool} */
    private static function typed(Request $request): array
    {
        $text = static fn (string $key): string => is_string($request->input($key)) ? trim((string) $request->input($key)) : '';

        return [
            'name' => $text('name'),
            'price' => $text('unit_price'),
            'description' => $text('description'),
            'account' => $text('account'),
            'taxable' => $request->boolean('taxable'),
        ];
    }

    /**
     * The item's fields as Items takes them, or null when the price can't be read.
     *
     * @param  array{name: string, price: string, description: string, account: string, taxable: bool}  $values
     * @return array<string, mixed>|null
     */
    private static function fields(array $values, Problems $problems): ?array
    {
        $price = 0;

        if ($values['price'] !== '') {
            try {
                $price = AmountParser::parse($values['price'])->minor();
            } catch (AmountException $exception) {
                $problems->add("The unit price can't be read as an amount: {$exception->getMessage()}", 'it-price');

                return null;
            }
        }

        return [
            'name' => $values['name'],
            'description' => $values['description'] === '' ? null : $values['description'],
            'unit_price_minor' => $price,
            'account_id' => ctype_digit($values['account']) ? (int) $values['account'] : 0,
            'taxable' => $values['taxable'],
        ];
    }

    private static function problems(Refused $refused): Problems
    {
        $problems = new Problems;

        foreach ($refused->refusals() as $refusal) {
            $field = match ($refusal->reason) {
                Reasons::NAME_REQUIRED => 'it-name',
                Reasons::PRICE_INVALID => 'it-price',
                Reasons::ACCOUNT_NOT_INCOME => 'it-account',
                Reasons::TOO_LONG => str_contains($refusal->sentence, 'escription') ? 'it-desc' : 'it-name',
                default => null,
            };
            $problems->add($refusal->sentence, $field);
        }

        return $problems;
    }
}
