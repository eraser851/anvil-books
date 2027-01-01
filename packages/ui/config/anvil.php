<?php

/*
|--------------------------------------------------------------------------
| The design system's defaults
|--------------------------------------------------------------------------
|
| Merged under "anvil" by Anvil\Ui\UiServiceProvider. An application's own
| config/anvil.php wins for every key it sets.
|
*/

return [

    /*
    |--------------------------------------------------------------------------
    | Palettes
    |--------------------------------------------------------------------------
    |
    | Every available palette key. The one a new browser starts with is the
    | product's ("palette" in config/anvil.php, from product.json).
    |
    */

    'palettes' => [
        'harbor',
        'fern',
        'clay',
        'glacier',
        'orchid',
        'volt',
        'saffron',
        'lagoon',
        'claret',
        'pewter',
        'lichen',
        'linen',
    ],

    /*
    |--------------------------------------------------------------------------
    | Follow Omarchy
    |--------------------------------------------------------------------------
    |
    | "folder": Omarchy's folder (the one that holds current/theme). Empty means
    | the user's own: ~/.local/state/omarchy (Omarchy 4), else ~/.config/omarchy
    | (Omarchy 3), of the user the app runs as.
    |
    | "desktop": whether this install may follow Omarchy. Null works it out:
    | a Linux desktop install (the desktop app sets ANVIL_INSTALL_DIR). Only
    | there, and only when a current Omarchy theme is found, is it offered.
    |
    */

    'omarchy' => [
        'folder' => env('ANVIL_OMARCHY_DIR'),
        'desktop' => null,
    ],

    /*
    |--------------------------------------------------------------------------
    | Views the application gives
    |--------------------------------------------------------------------------
    |
    | "navigation": the sidebar navigation of the shared layout
    | (anvil-ui::layouts.app). Without one of the application's own, it lists
    | the home page and Settings > Appearance.
    |
    | "settings_navigation": optional, drawn at the top of every page's content;
    | the view decides whether it shows (a list of the Settings pages, on a
    | Settings page). Null draws nothing.
    |
    */

    'views' => [
        'navigation' => 'anvil-ui::partials.navigation',
        'settings_navigation' => null,
    ],

    /*
    |--------------------------------------------------------------------------
    | The search box of the top line
    |--------------------------------------------------------------------------
    |
    | A product with a page that searches names it here, and the top line of
    | every signed-in page then has a box that opens it: "route" is the page's
    | route, which takes what was typed as ?q=; "label" the box's words; "gate"
    | (or null) who has the box. The page itself has a box of its own, so the top
    | line leaves it out there. Null: no box.
    |
    */

    'search' => null,

];
