<?php

namespace App\Support;

use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;

/**
 * Anvil Books' navigation, as the approved 0.6 mockups draw it (mockups/books-0.6,
 * NOTES.md section 1): one flat rail without labels, Home, Journal, Accounts,
 * Contacts, Reports and Close the books, with Settings pinned at its foot.
 * Invoicing adds Sales second, after Home (mockups/books-0.7), with its own
 * icon (App\Support\BooksIcons), and Invoicing to the Settings pages, after
 * General. Expenses comes third, after Sales (mockups/books-0.8), and Bank
 * fourth, after Expenses (mockups/books-0.9). Recurring comes after Journal
 * (mockups/books-0.12).
 *
 * A destination is shown only once its page exists: the rail lists a link only
 * when a route of its name is registered, so there is never a link to a page
 * that is not built yet. The ledger's screens take these route names for their
 * first pages: "sales", "expenses", "bank", "journal", "recurring", "accounts", "contacts", "reports" and "close" (each
 * link is current on its own route and on every "<name>.*" route under it;
 * Accounts also on the opening balances, "opening" and "opening.*"). The
 * ledger's destinations are listed only for someone who may see the books
 * (the "view-books" gate; the owner, today), so no one is shown a link that
 * answers 403.
 *
 * Settings has no page of its own: the rail's Settings link opens About (as the
 * mockups draw it; About is for everyone), and every Settings page shows the
 * list of Settings pages at its top (partials/settings-navigation).
 */
final class Navigation
{
    /** The rail's destinations in order: route name => [words, icon]. */
    private const DESTINATIONS = [
        'home' => ['Home', 'home'],
        'sales' => ['Sales', 'sales'],
        'expenses' => ['Expenses', 'expenses'],
        'bank' => ['Bank', 'bank'],
        'journal' => ['Journal', 'journal'],
        'recurring' => ['Recurring', 'recurring'],
        'accounts' => ['Accounts', 'accounts'],
        'contacts' => ['Contacts', 'contacts'],
        'reports' => ['Reports', 'reports'],
        'close' => ['Close the books', 'lock'],
    ];

    /** Other routes a destination is current on: the opening balances are a tab of Accounts. */
    private const ALSO_CURRENT = ['accounts' => ['opening']];

    /**
     * The Settings pages in the order the mockups list them: route name => [words, gate or null].
     * The design page joins them where it is on (config('anvil.design_page')).
     */
    private const SETTINGS = [
        'general.edit' => ['General', 'manage-general'],
        'invoicing-settings.edit' => ['Invoicing', 'manage-sales'],
        'bills-settings.edit' => ['Bills', 'record-expenses'],
        'security.edit' => ['Security', null],
        'appearance.edit' => ['Appearance', null],
        'branding.edit' => ['Branding', 'manage-branding'],
        'history' => ['History', 'view-books'],
        'export.show' => ['Export', 'manage-export'],
        'backups.show' => ['Backups', 'manage-backups'],
        'updates.show' => ['Updates', 'manage-updates'],
        'design' => ['Design system', null],
        'about.show' => ['About', null],
    ];

    /**
     * The rail's links whose pages exist.
     *
     * @return list<array{route: string, label: string, icon: string, current: bool}>
     */
    public function destinations(): array
    {
        $items = [];

        foreach (self::DESTINATIONS as $route => [$label, $icon]) {
            if (! Route::has($route) || ($route !== 'home' && Gate::denies('view-books'))) {
                continue;
            }

            $also = array_merge(...array_map(static fn (string $name): array => [$name, $name.'.*'], self::ALSO_CURRENT[$route] ?? []));
            $items[] = ['route' => $route, 'label' => $label, 'icon' => $icon, 'current' => request()->routeIs($route, $route.'.*', ...$also)];
        }

        return $items;
    }

    /**
     * The rail's Settings link: About, current on every Settings page.
     *
     * @return array{route: string, label: string, icon: string, current: bool}
     */
    public function settings(): array
    {
        return ['route' => 'about.show', 'label' => 'Settings', 'icon' => 'settings', 'current' => $this->onSettingsPage()];
    }

    /**
     * The Settings pages this person may open, in order.
     *
     * @return list<array{route: string, label: string, current: bool}>
     */
    public function settingsPages(): array
    {
        $pages = [];

        foreach (self::SETTINGS as $route => [$label, $gate]) {
            if (! Route::has($route) || ($gate !== null && ! Gate::allows($gate))) {
                continue;
            }

            $pages[] = ['route' => $route, 'label' => $label, 'current' => self::isCurrent($route)];
        }

        return $pages;
    }

    /** Whether the page being drawn is one of the Settings pages. */
    public function onSettingsPage(): bool
    {
        foreach (array_keys(self::SETTINGS) as $route) {
            if (self::isCurrent($route)) {
                return true;
            }
        }

        return false;
    }

    /** A Settings page is current on its own route and on the routes beside it ("about.license" for About). */
    private static function isCurrent(string $route): bool
    {
        $group = explode('.', $route)[0];

        return request()->routeIs($group, $group.'.*');
    }
}
