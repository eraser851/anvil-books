<?php

/*
|--------------------------------------------------------------------------
| Test bootstrap
|--------------------------------------------------------------------------
|
| ANVIL_TEST_DB chooses the database engine the tests run on:
|
|   sqlite    SQLite in memory. This is the default and needs nothing else.
|   mysql     MySQL. Needs DB_HOST, DB_DATABASE and DB_USERNAME.
|   mariadb   MariaDB. Needs DB_HOST, DB_DATABASE and DB_USERNAME.
|
| DB_PORT and DB_PASSWORD are optional. Set all of these in the shell or in the
| CI job, not in .env, because this file runs before Laravel reads .env. If a
| required value is missing, the tests run on SQLite and are skipped with a
| message that says what to set. An unknown engine name stops the run.
|
| Tests that need a migrated database use Tests\Concerns\RunsOnEngines, which
| runs "migrate:fresh" first. On MySQL and MariaDB that drops every table in
| DB_DATABASE, so it refuses a database whose name does not contain "test"
| unless ANVIL_TEST_DB_ALLOW_WIPE=1 is set. Use a database made for testing.
|
*/

require __DIR__.'/../vendor/autoload.php';

(static function (): void {
    $env = static function (string $name): string {
        $value = getenv($name);

        return $value === false ? '' : trim($value);
    };

    $set = static function (string $name, string $value): void {
        putenv($name.'='.$value);
        $_ENV[$name] = $value;
        $_SERVER[$name] = $value;
    };

    $engine = strtolower($env('ANVIL_TEST_DB'));
    $engine = $engine === '' ? 'sqlite' : $engine;

    if (! in_array($engine, ['sqlite', 'mysql', 'mariadb'], true)) {
        throw new RuntimeException(
            "ANVIL_TEST_DB is \"{$engine}\". Use sqlite, mysql or mariadb."
        );
    }

    // Read the shell's values before anything below changes them.
    // phpunit.xml sets DB_DATABASE to :memory: when the shell has none.
    $missing = [];

    if ($engine !== 'sqlite') {
        foreach (['DB_HOST', 'DB_DATABASE', 'DB_USERNAME'] as $name) {
            if ($env($name) === '' || ($name === 'DB_DATABASE' && $env($name) === ':memory:')) {
                $missing[] = $name;
            }
        }
    }

    if ($engine !== 'sqlite' && $missing === []) {
        $set('DB_CONNECTION', $engine);
        $set('ANVIL_TEST_DB_ENGINE', $engine);

        return;
    }

    // SQLite in memory: the default, and the fallback when an engine is skipped.
    $set('DB_CONNECTION', 'sqlite');
    $set('DB_DATABASE', ':memory:');
    $set('ANVIL_TEST_DB_ENGINE', 'sqlite');

    if ($missing !== []) {
        $set('ANVIL_TEST_DB_SKIP', sprintf(
            'ANVIL_TEST_DB=%s is set, but %s %s not set in the environment. Set %s to run the tests on %s. Skipped.',
            $engine,
            implode(', ', $missing),
            count($missing) === 1 ? 'is' : 'are',
            count($missing) === 1 ? 'it' : 'them',
            $engine === 'mysql' ? 'MySQL' : 'MariaDB'
        ));
    }
})();
