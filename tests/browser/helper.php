<?php

/*
 * Small jobs inside the app under test, for the browser test (tests/browser).
 * It runs with the same environment as the test's servers, so it uses the same
 * key and the same throwaway database. It never runs against a real install:
 * tests/browser/app.cjs makes the data folder and starts it.
 *
 *   php tests/browser/helper.php custom-cookie <json>
 *       The anvil_custom cookie's value for a Custom theme, encrypted as the app
 *       encrypts it, so the setup pages can be seen in a Custom theme before there
 *       is an account to save one with.
 *
 *   php tests/browser/helper.php add-person <name> <email>
 *       A second person, who is not the owner (the owner is the first account),
 *       with the password in ANVIL_BROWSER_PASSWORD. For the pages only the owner
 *       may open, which answer anyone else with the 403 page.
 *
 *   php tests/browser/helper.php failed-backup
 *       A failed backup in the run log, as the newest run, so the sidebar's backup
 *       line is the one that asks for attention ("Backup failed ...").
 */

use Anvil\Core\Clock;
use Anvil\Platform\Backup\BackupRuns;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Cookie\CookieValuePrefix;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$command = $argv[1] ?? '';

if ($command === 'custom-cookie' && isset($argv[2])) {
    $encrypter = app('encrypter');
    echo $encrypter->encrypt(CookieValuePrefix::create('anvil_custom', $encrypter->getKey()).$argv[2], false);
    exit(0);
}

if ($command === 'add-person' && isset($argv[2], $argv[3])) {
    $password = (string) getenv('ANVIL_BROWSER_PASSWORD');

    if (strlen($password) < 12) {
        fwrite(STDERR, "ANVIL_BROWSER_PASSWORD must hold a password of 12 characters or more.\n");
        exit(2);
    }

    DB::table('users')->insert([
        'name' => $argv[2],
        'email' => $argv[3],
        'password' => Hash::make($password),
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    exit(0);
}

if ($command === 'failed-backup') {
    app(BackupRuns::class)->record([
        'at' => Clock::utc()->format('Y-m-d\TH:i:s\Z'),
        'trigger' => 'scheduled',
        'status' => BackupRuns::STATUS_FAILED,
        'file' => null,
        'bytes' => null,
        'error' => 'The backups folder could not be written to.',
    ]);
    exit(0);
}

fwrite(STDERR, "Usage: php tests/browser/helper.php custom-cookie <json> | add-person <name> <email> | failed-backup\n");
exit(2);
