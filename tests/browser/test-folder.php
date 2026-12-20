<?php

/*
 * Whether this process runs on a data folder the browser test made for this run, and
 * nothing else: tests/browser/app.cjs writes a random token, new for each run, to
 * .anvil-browser-test in the folder it makes, and gives the same token to its own
 * processes only, in ANVIL_BROWSER_TOKEN. A real install has no such file, and no
 * process of a real install has the token, so what only the browser test may do (the
 * invoicing fixture's replay, a clock held on another day) cannot happen there by
 * accident: it needs both, and the database must be SQLite inside that folder.
 */

function isTheTestsDataFolder(): bool
{
    $token = (string) getenv('ANVIL_BROWSER_TOKEN');
    $folder = (string) getenv('ANVIL_DATA_DIR');

    if (strlen($token) < 32 || $folder === '' || getenv('DB_CONNECTION') !== 'sqlite') {
        return false;
    }

    $marker = $folder.DIRECTORY_SEPARATOR.'.anvil-browser-test';
    $database = realpath((string) getenv('DB_DATABASE'));
    $real = realpath($folder);

    return is_file($marker)
        && hash_equals(trim((string) file_get_contents($marker)), $token)
        && $database !== false && $real !== false
        && dirname($database) === $real;
}
