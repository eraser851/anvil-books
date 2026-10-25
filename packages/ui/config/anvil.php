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
