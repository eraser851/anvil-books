<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Product name
    |--------------------------------------------------------------------------
    |
    | The name shown to people using the application. A branded install can
    | change it with ANVIL_PRODUCT_NAME.
    |
    */

    'name' => env('ANVIL_PRODUCT_NAME', 'Anvil Books'),

    /*
    |--------------------------------------------------------------------------
    | Product key
    |--------------------------------------------------------------------------
    |
    | A short, fixed identifier for the product. It is not shown to users and
    | is not meant to be changed by an install.
    |
    */

    'product' => 'books',

    /*
    |--------------------------------------------------------------------------
    | Logo
    |--------------------------------------------------------------------------
    |
    | The path or URL of a logo image, or null to show the name only.
    |
    */

    'logo' => env('ANVIL_LOGO'),

    /*
    |--------------------------------------------------------------------------
    | Accent color
    |--------------------------------------------------------------------------
    |
    | The one accent color, as a hex value.
    |
    */

    'accent' => env('ANVIL_ACCENT', '#1d5fbf'),

    /*
    |--------------------------------------------------------------------------
    | Palettes
    |--------------------------------------------------------------------------
    |
    | "palette" is the one used when a person has not chosen another.
    | "palettes" lists every available key.
    |
    */

    'palette' => env('ANVIL_PALETTE', 'harbor'),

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
    | Light and dark mode
    |--------------------------------------------------------------------------
    |
    | The mode used until a person chooses one: "light", "dark" or "system"
    | (follow the device).
    |
    */

    'theme' => env('ANVIL_THEME', 'system'),

    /*
    |--------------------------------------------------------------------------
    | Design page
    |--------------------------------------------------------------------------
    |
    | The /design page shows every interface component in the current palette.
    | It is on everywhere except production, unless ANVIL_DESIGN_PAGE says
    | otherwise.
    |
    */

    'design_page' => env('ANVIL_DESIGN_PAGE', env('APP_ENV', 'production') !== 'production'),

    /*
    |--------------------------------------------------------------------------
    | Online payments
    |--------------------------------------------------------------------------
    |
    | "form_action" is the web address of a hosted payment page that a form
    | on this site may send people to, for example "https://pay.example.com".
    | Leave it empty (the default) and forms can only post to this site. Several
    | addresses can be given, separated by spaces.
    |
    */

    'payments' => [
        'form_action' => env('ANVIL_PAYMENTS_FORM_ACTION'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Data directory
    |--------------------------------------------------------------------------
    |
    | The folder where this installation keeps its own files. Setup writes
    | install.json and settings.json here (settings.json can hold the
    | database password), so it must be outside the web root.
    |
    */

    'data_dir' => env('ANVIL_DATA_DIR', storage_path('app')),

];
