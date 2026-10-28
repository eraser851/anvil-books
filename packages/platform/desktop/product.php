<?php

declare(strict_types=1);

/*
 * product.php - prints what an application's product.json says, as shell
 * variables, for the desktop build: package/package.sh, trial/run-trial.sh and
 * trial/smoke.sh read it through product.sh (beside this file). See
 * docs/shared-platform.md, "The product definition".
 *
 * Usage:   php product.php <product.json>
 * Output:  one line per variable, each value quoted for sh:
 *            product_key          the product key (books)
 *            product_name         the name people see (Anvil Books)
 *            product_id           the id in file and folder names (anvil-books)
 *            product_summary      the one-line description
 *            product_data_folder  the desktop data folder's name (anvil-books)
 *            product_port         the desktop port (48080)
 *            product_data_noun    what a person keeps in the app (books)
 *            product_setup_steps  the product's own setup steps the trial answers, in order
 *            product_setup_<step> each one's answers, as form fields (chart=template)
 *            product_icon_folder  the icons folder, relative to the application
 *                                 (resources/icons), or empty when it has none
 *            product_menu_generic_name, product_menu_categories, product_menu_keywords
 *                                 the menu entry's words (Bookkeeping; Office;Finance;;
 *                                 bookkeeping;invoices;accounting;), each empty when left out
 * Exit:    0 printed, 1 the file is missing or wrong (the reason on standard
 *          error), 2 usage.
 *
 * It reads the file with the application's own class (packages/core), so the
 * build and the app agree, and needs no autoloader and no running application.
 */

use Anvil\Core\ProductDefinition;

require dirname(__DIR__, 2).'/core/src/ProductDefinition.php';

if ($argc !== 2) {
    fwrite(STDERR, "Usage: php product.php <product.json>\n");
    exit(2);
}

try {
    $product = ProductDefinition::load($argv[1]);
} catch (RuntimeException $exception) {
    fwrite(STDERR, 'ERROR: '.$exception->getMessage()."\n");
    exit(1);
}

$variables = [
    'product_key' => $product->key,
    'product_name' => $product->name,
    'product_id' => $product->id,
    'product_summary' => $product->summary,
    'product_data_folder' => $product->dataFolder,
    'product_port' => (string) $product->port,
    'product_data_noun' => $product->words['data'],
    'product_setup_steps' => implode(' ', array_keys($product->trialSetup)),
    'product_icon_folder' => $product->iconFolder ?? '',
    'product_menu_generic_name' => $product->menuGenericName,
    // Lists in a desktop entry end with a semicolon.
    'product_menu_categories' => implode('', array_map(static fn (string $word): string => $word.';', $product->menuCategories)),
    'product_menu_keywords' => implode('', array_map(static fn (string $word): string => $word.';', $product->menuKeywords)),
];

foreach ($product->trialSetup as $step => $fields) {
    $variables['product_setup_'.str_replace('-', '_', $step)] = http_build_query($fields, '', '&', PHP_QUERY_RFC3986);
}

foreach ($variables as $name => $value) {
    echo $name, "='", str_replace("'", "'\\''", $value), "'\n";
}
