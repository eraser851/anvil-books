<?php

use Carbon\Carbon;
use Carbon\CarbonImmutable;

/*
 * The router of PHP's built-in server for the browser test's invoicing, expense and bank pages
 * (tests/browser/app.cjs, started with a "today"): the framework's own router, with
 * the clock held on the day in ANVIL_BROWSER_TODAY (noon UTC), so a fixture's pages
 * show its last day (April 30, July 31 or September 1, 2027) as today whatever day the test runs.
 *
 * The clock is held only on a data folder the browser test made for this run (see
 * test-folder.php); anywhere else this router refuses every request, so it cannot
 * move a real install's clock.
 */

require __DIR__.'/../../vendor/autoload.php';
require __DIR__.'/test-folder.php';

$today = (string) getenv('ANVIL_BROWSER_TODAY');

if (! isTheTestsDataFolder() || preg_match('/^\d{4}-\d{2}-\d{2}$/', $today) !== 1) {
    http_response_code(500);
    echo "This router serves only the browser test's own data folder, with ANVIL_BROWSER_TODAY set.\n";

    return true;
}

CarbonImmutable::setTestNow(CarbonImmutable::parse("{$today} 12:00:00", 'UTC'));
Carbon::setTestNow(Carbon::parse("{$today} 12:00:00", 'UTC'));

return require __DIR__.'/../../vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php';
