<?php

namespace Anvil\Ui;

use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;

/**
 * The search box of the top line (config('anvil.search')): a product that
 * names a page that searches has it on every signed-in page but that one.
 */
final readonly class TopSearch
{
    private function __construct(public string $action, public string $label) {}

    /**
     * The box of the page being drawn, or null: the product names no search,
     * nobody is signed in, this person may not search, or this is the page
     * that searches, which has a box of its own.
     */
    public static function here(): ?self
    {
        $search = config('anvil.search');

        if (! is_array($search) || ! auth()->check() || ! Route::has($search['route']) || request()->routeIs($search['route'])) {
            return null;
        }

        return ($search['gate'] ?? null) !== null && Gate::denies($search['gate']) ? null : new self(route($search['route']), $search['label']);
    }
}
