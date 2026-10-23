<?php

namespace App\Support;

/**
 * RELEASE.json, the file a build writes into the app folder to say which
 * version it is: {"version": "0.3.0"}. config/anvil.php reads this app's own
 * (its "version"), and the updater reads the one in a program folder or in an
 * unpacked package. The launchers read the same file to decide when to run the
 * migrations.
 */
final class ReleaseFile
{
    /** The version a RELEASE.json names, trimmed, or null when the file is missing, too big, not JSON or names none. */
    public static function version(string $path): ?string
    {
        if (! is_file($path) || filesize($path) > 4096) {
            return null;
        }

        $data = json_decode((string) @file_get_contents($path), true);
        $version = is_array($data) ? ($data['version'] ?? null) : null;

        return is_string($version) && trim($version) !== '' ? trim($version) : null;
    }
}
