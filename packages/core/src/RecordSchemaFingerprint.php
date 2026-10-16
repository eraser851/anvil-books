<?php

namespace Anvil\Core;

use Illuminate\Database\Events\MigrationsEnded;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Listener for Laravel's MigrationsEnded event: after "php artisan migrate" (or
 * a rollback) has run, it records the live schema fingerprint in the
 * anvil_schema_fingerprint table. It is registered in AnvilServiceProvider.
 *
 * It does nothing for "migrate --pretend", and nothing when the fingerprint
 * table does not exist (for example after rolling everything back). It never
 * makes a migration fail: if recording goes wrong the error is reported to the
 * log and the migration run still counts as done.
 */
final class RecordSchemaFingerprint
{
    public function handle(MigrationsEnded $event): void
    {
        if (($event->options['pretend'] ?? false) === true) {
            return;
        }

        $version = config('anvil.version');

        try {
            // While "migrate --database=x" runs, x is the default connection.
            SchemaFingerprint::record(
                DB::connection(),
                is_string($version) && $version !== '' ? $version : null
            );
        } catch (Throwable $e) {
            report($e);
        }
    }
}
