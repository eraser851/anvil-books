<?php

/*
 * "php artisan ..." with the clock pinned, for a test that starts artisan as its own
 * process (Tests\Feature\SchedulerCommandTest). Pinning the clock in the test itself
 * does not reach a child process, so the child pins its own before artisan starts.
 *
 * Usage: php tests/Fixtures/artisan-at.php "2026-11-16 14:20:00" <data folder> <artisan arguments...>
 *
 * The time is UTC. Carbon's test time is what Laravel's scheduler asks (Date::now())
 * and what Anvil\Core\Clock is built on, so both see this time. The data folder is
 * the test's own, so the child never reads or writes the checkout's storage/app.
 */

use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Application;
use Symfony\Component\Console\Input\ArgvInput;

require __DIR__.'/../../vendor/autoload.php';

$at = $argv[1] ?? '';
$dataDirectory = $argv[2] ?? '';

if ($at === '' || $dataDirectory === '') {
    fwrite(STDERR, "Usage: php tests/Fixtures/artisan-at.php \"YYYY-MM-DD HH:MM:SS\" <data folder> <artisan arguments...>\n");
    exit(2);
}

Carbon::setTestNow(Carbon::parse($at, 'UTC'));
CarbonImmutable::setTestNow(CarbonImmutable::parse($at, 'UTC'));

putenv('ANVIL_DATA_DIR='.$dataDirectory);
$_ENV['ANVIL_DATA_DIR'] = $dataDirectory;
$_SERVER['ANVIL_DATA_DIR'] = $dataDirectory;

// From here on, what the artisan file itself does, with "artisan" and the arguments
// after the two above as the command line.
define('LARAVEL_START', microtime(true));

/** @var Application $app */
$app = require_once __DIR__.'/../../bootstrap/app.php';

exit($app->handleCommand(new ArgvInput(['artisan', ...array_slice($argv, 3)])));
