<?php

/*
|--------------------------------------------------------------------------
| artisan.php: the artisan command line for the Linux desktop program
|--------------------------------------------------------------------------
|
| This does what "artisan" does, under a name that ends in .php, for the
| Linux runner (packages/platform/desktop/linux/run.sh.template), which runs it as
| "<program> php-cli artisan.php <command>". Use "artisan" everywhere else.
|
| Two things about FrankenPHP's php-cli make it needed:
|
|  - In a program with the app embedded in it, php-cli finds the app's own
|    copy of a script only when the name ends in .php. "artisan" would be
|    looked for in the current folder instead.
|  - FrankenPHP 1.13.0 (on PHP 8.5) passes its own program name first, before
|    the script's, so a command line arrives one place to the right. When the
|    second item is this file, the first is dropped, and the command line reads
|    as usual. FrankenPHP 1.13.1 and later do not need this.
|
| It also gives the file's own name to Laravel (ARTISAN_BINARY), so the commands
| that artisan starts as separate processes are started as "artisan.php" too. The
| desktop scheduler (anvil:scheduler) does this every minute with "schedule:run",
| and the runner points PHP_BINARY at a one-line script that runs the program's
| php-cli, because the single program has no "php" to find.
|
*/

use Illuminate\Foundation\Application;
use Symfony\Component\Console\Input\ArgvInput;

if (isset($_SERVER['argv'][1]) && is_string($_SERVER['argv'][1]) && realpath($_SERVER['argv'][1]) === __FILE__) {
    array_shift($_SERVER['argv']);
    $_SERVER['argc'] = count($_SERVER['argv']);
    $argv = $_SERVER['argv'];
    $argc = $_SERVER['argc'];
}

define('LARAVEL_START', microtime(true));

// The commands that artisan starts for itself (the desktop scheduler runs "schedule:run", and that
// runs the scheduled commands) must be started the same way this one was: as "artisan.php".
// Laravel only fills this in when it is not set, with "artisan".
define('ARTISAN_BINARY', 'artisan.php');

// Register the Composer autoloader...
require __DIR__.'/vendor/autoload.php';

// Bootstrap Laravel and handle the command...
/** @var Application $app */
$app = require_once __DIR__.'/bootstrap/app.php';

$status = $app->handleCommand(new ArgvInput);

exit($status);
