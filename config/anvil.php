<?php

use Anvil\Core\ProductDefinition;
use Anvil\Core\ReleaseFile;
use Anvil\Platform\Install\OrganizationStep;
use App\Install\ChartStep;
use App\Install\CurrencyStep;
use App\Install\FiscalYearStep;

/*
|--------------------------------------------------------------------------
| Anvil Books on the shared platform
|--------------------------------------------------------------------------
|
| What this product is comes from product.json (see ProductDefinition and
| docs/shared-platform.md). The platform's own settings (the data folder,
| backups, updates, payments, the logo) and the design system's (the
| palettes) have their defaults in packages/platform/config/anvil.php and
| packages/ui/config/anvil.php; a key set here wins over them.
|
*/

$product = ProductDefinition::load(dirname(__DIR__).DIRECTORY_SEPARATOR.'product.json');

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

    'name' => env('ANVIL_PRODUCT_NAME', $product->name),

    /*
    |--------------------------------------------------------------------------
    | Product key and id
    |--------------------------------------------------------------------------
    |
    | "product" is a short, fixed identifier for the product, and "id" the one
    | in file and folder names. Neither is shown to users or meant to be
    | changed by an install.
    |
    */

    'product' => $product->key,

    'id' => $product->id,

    'summary' => $product->summary,

    /*
    |--------------------------------------------------------------------------
    | Version
    |--------------------------------------------------------------------------
    |
    | The version of this copy of the application, read from RELEASE.json in
    | the application folder ({"version": "0.3.0"}), which the desktop build
    | and the package build write. A checkout from the repository has no such
    | file, so its version is unknown (null). Backups and exports record it, a
    | restore refuses a backup made by another version, and the updater refuses
    | to install anything when this install does not know its own version.
    |
    */

    'version' => ReleaseFile::version(dirname(__DIR__).DIRECTORY_SEPARATOR.'RELEASE.json'),

    /*
    |--------------------------------------------------------------------------
    | Accent color
    |--------------------------------------------------------------------------
    |
    | The one accent color, as a hex value.
    |
    */

    'accent' => env('ANVIL_ACCENT', $product->accent),

    /*
    |--------------------------------------------------------------------------
    | Palette
    |--------------------------------------------------------------------------
    |
    | The palette used when a person has not chosen another. The available
    | ones are listed in packages/ui/config/anvil.php ("palettes").
    |
    */

    'palette' => env('ANVIL_PALETTE', $product->palette),

    /*
    |--------------------------------------------------------------------------
    | Light and dark mode
    |--------------------------------------------------------------------------
    |
    | The mode used until a person chooses one: "light", "dark" or "system"
    | (follow the device).
    |
    */

    'theme' => env('ANVIL_THEME', $product->theme),

    /*
    |--------------------------------------------------------------------------
    | Words
    |--------------------------------------------------------------------------
    |
    | The product's words in the shared pages: "data" (your books were
    | restored), "organization" (the business setup asks the name of) and
    | "organization_help" (the hint under that name).
    |
    */

    'words' => $product->words,

    /*
    |--------------------------------------------------------------------------
    | Documents
    |--------------------------------------------------------------------------
    |
    | Books prints documents, so Settings > Branding asks for the business's
    | phone and email too, and says what they are printed on.
    |
    */

    'documents' => [
        'printed_on' => 'invoices, credit notes and estimates issued from now on, and on statements',
    ],

    /*
    |--------------------------------------------------------------------------
    | Icons
    |--------------------------------------------------------------------------
    |
    | The product's icons (product.json's "icons"): the folder, relative to the
    | application, the tile color, and the files in it (checked when product.json
    | is read). The pages, the favicon and the web manifest use them.
    |
    */

    'icons' => [
        'folder' => $product->iconFolder,
        'tile' => $product->iconTile,
        'files' => $product->iconFiles(),
    ],

    /*
    |--------------------------------------------------------------------------
    | The desktop app
    |--------------------------------------------------------------------------
    |
    | The name of its data folder and its loopback port. The desktop build
    | reads them from product.json too.
    |
    */

    'desktop' => [
        'data_folder' => $product->dataFolder,
        'port' => $product->port,
    ],

    /*
    |--------------------------------------------------------------------------
    | Export and backups
    |--------------------------------------------------------------------------
    |
    | "excluded_tables": tables of this product's own that an export and a
    | backup leave out, each with the reason. Every other table travels.
    |
    | "file_stores": the stores of files kept by their SHA-256 in the data
    | folder (Anvil\Platform\Files\FileStores), each carried by every export
    | and backup. "documents" holds every issued invoice's and credit note's
    | PDF, stored once at issue and never made again; the issued row keeps the
    | file's SHA-256. 10 MB per file. "receipts" is for the PDFs and pictures
    | kept with expenses and transfers, each named by the SHA-256 its row keeps.
    | 10 MB per file.
    |
    */

    'transfer' => [
        'excluded_tables' => $product->excludedTables,
        'file_stores' => [
            'documents' => ['max_bytes' => 10485760],
            'receipts' => ['max_bytes' => 10485760],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Where the source code is
    |--------------------------------------------------------------------------
    |
    | The project's address, and the address of one version's source with
    | {version} where the version goes, from product.json ("source"). Settings >
    | About links to it: the license gives everyone who uses the application the
    | right to its source. Null when the product names none.
    |
    */

    'source' => [
        'url' => $product->sourceUrl,
        'version_url' => $product->sourceVersionUrl,
    ],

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
    | Views of this application's own in the shared pages
    |--------------------------------------------------------------------------
    |
    | "navigation": the rail of the shared layout (App\Support\Navigation).
    | "settings_navigation": the list of Settings pages at the top of each one.
    | "general": the books' own part of Settings > General (currency, fiscal year
    | and the books' start date).
    | "about": the books' own part of Settings > About (the ledger check).
    |
    */

    'views' => [
        'navigation' => 'partials.navigation',
        'settings_navigation' => 'partials.settings-navigation',
        'general' => 'settings.books-general',
        'about' => 'settings.books-about',
    ],

    /*
    |--------------------------------------------------------------------------
    | The search box of the top line
    |--------------------------------------------------------------------------
    |
    | Every signed-in page has a box that searches the books (see
    | packages/ui/config/anvil.php).
    |
    */

    'search' => [
        'route' => 'search',
        'label' => 'Search the books',
        'gate' => 'view-books',
    ],

    /*
    |--------------------------------------------------------------------------
    | Setup
    |--------------------------------------------------------------------------
    |
    | "steps": the setup wizard's steps after the owner step, in order (see
    | docs/shared-platform.md, "The setup steps"): the business, the
    | platform's own, then how to start the chart of accounts, Books' own.
    |
    */

    'install' => [
        'steps' => [
            OrganizationStep::class,
            CurrencyStep::class,
            FiscalYearStep::class,
            ChartStep::class,
        ],
    ],

];
