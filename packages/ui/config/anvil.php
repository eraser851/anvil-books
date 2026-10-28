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
    */

    'views' => [
        'navigation' => 'anvil-ui::partials.navigation',
    ],

];
