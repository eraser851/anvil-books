<?php

/*
|--------------------------------------------------------------------------
| One of the two writers of SqliteWriteLockTest's two-process trial
|--------------------------------------------------------------------------
|
| Started by the test as a process of its own, with its own application and its
| own connection to the SQLite file named in the first argument. The connection is
| Tests\Support\ForcedWriteLockConnection, so the write lock is taken the way it is
| on PHP 8.3; it is registered here, in the test's own script.
|
| It prints READY, waits until the file named in the second argument is there (the
| start signal for both writers), and then runs the number of transactions in the
| third: each reads the highest number, stays a moment, and writes the next. It
| prints one line of JSON: how many it wrote and the error that stopped it, or null.
|
| Nothing in the app uses this file.
|
*/

use Anvil\Platform\DatabaseConnection;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Tests\Support\ForcedWriteLockConnection;

require __DIR__.'/../../vendor/autoload.php';

[, $file, $signal, $rounds] = $argv;

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

Connection::resolverFor('sqlite', static fn (...$arguments): ForcedWriteLockConnection => new ForcedWriteLockConnection(...$arguments));
config(['database.connections.trial' => DatabaseConnection::config(['driver' => 'sqlite', 'file' => $file], (array) config('database.connections.sqlite'))]);

$connection = DB::connection('trial');
$connection->select('select 1');

fwrite(STDOUT, "READY\n");
fflush(STDOUT);

$deadline = microtime(true) + 60;

while (! file_exists($signal) && microtime(true) < $deadline) {
    usleep(1_000);
    clearstatcache();
}

$written = 0;
$error = null;

try {
    while ($written < (int) $rounds) {
        $connection->transaction(static function () use ($connection): void {
            $highest = (int) $connection->table('notes')->max('number');
            usleep(5_000);
            $connection->table('notes')->insert(['number' => $highest + 1, 'writer' => getmypid()]);
        });
        $written++;
    }
} catch (Throwable $thrown) {
    $error = $thrown->getMessage();
}

fwrite(STDOUT, json_encode(['written' => $written, 'error' => $error, 'locks' => $connection->locksAskedFor], JSON_INVALID_UTF8_SUBSTITUTE)."\n");
