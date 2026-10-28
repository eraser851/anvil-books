<?php

declare(strict_types=1);

/*
 * check-omarchy-themes.php - checks that the app's Follow Omarchy reader can read
 * every theme an Omarchy release ships (plan scope 5: "the files Omarchy keeps are
 * checked against its current release at build time").
 *
 * Omarchy keeps the current theme as a copy of one of its themes' folders
 * (current/theme), so the reader (Anvil\Ui\Omarchy) is run on each theme folder of a
 * release as it is: the six colors must be read (colors.toml, else alacritty.toml),
 * and the theme worked out from them must pass every contrast check. A theme the
 * reader cannot read is a theme a person on that release would pick and see the
 * app ignore (it falls back to the look for everyone), so it fails here, and the
 * reader is taught the new form before the release that ships the change.
 *
 * Usage:   php scripts/check-omarchy-themes.php THEMES_DIR
 *          THEMES_DIR is the release's own themes/ folder (one folder per theme).
 *          Run it from a checkout after "composer install" (it uses the autoloader).
 * Output:  one PASS: or FAIL: line per theme, then a summary.
 * Exit:    0 every theme read and passing, 1 a theme fails or there is none,
 *          2 setup or usage error.
 *
 * CI fetches the pinned release (.github/workflows/ci.yml, "Omarchy's themes") and
 * runs it. It reads files only; it runs nothing from the release.
 */

use Anvil\Ui\Omarchy;
use Anvil\Ui\ThemeDeriver;

exit(run($argv));

function run(array $argv): int
{
    if (count($argv) !== 2 || str_starts_with((string) $argv[1], '-')) {
        fwrite(STDERR, "Usage: php scripts/check-omarchy-themes.php THEMES_DIR\n");

        return 2;
    }

    $autoload = dirname(__DIR__).'/vendor/autoload.php';

    if (! is_file($autoload)) {
        fwrite(STDERR, "ERROR: vendor/autoload.php is missing; run composer install first.\n");

        return 2;
    }

    require $autoload;

    $folder = rtrim((string) $argv[1], '/\\');

    if (! is_dir($folder)) {
        fwrite(STDERR, "ERROR: {$folder} is not a folder.\n");

        return 2;
    }

    $themes = array_values(array_filter(
        scandir($folder) ?: [],
        static fn (string $name): bool => $name !== '.' && $name !== '..' && is_dir($folder.DIRECTORY_SEPARATOR.$name),
    ));
    sort($themes, SORT_STRING);

    $failed = 0;

    foreach ($themes as $name) {
        $theme = $folder.DIRECTORY_SEPARATOR.$name;
        $colors = Omarchy::colorsIn($theme);

        if ($colors === null) {
            $files = implode(', ', array_filter(['colors.toml', 'alacritty.toml'], static fn (string $file): bool => is_file($theme.DIRECTORY_SEPARATOR.$file)));
            echo "FAIL: {$name}: the reader finds no six colors in it (".($files === '' ? 'it has neither colors.toml nor alacritty.toml' : 'it has '.$files).").\n";
            $failed++;

            continue;
        }

        $derived = ThemeDeriver::fromSeeds($colors);

        if ($derived === null) {
            echo "FAIL: {$name}: its colors were read, but no theme could be worked out from them.\n";
            $failed++;

            continue;
        }

        $failures = array_map(static fn ($result): string => $result->label(), $derived->failures());

        if ($failures !== []) {
            echo "FAIL: {$name}: the theme worked out from it fails ".count($failures).' contrast checks: '.implode('; ', array_slice($failures, 0, 5))."\n";
            $failed++;

            continue;
        }

        $adjusted = count($derived->adjustments);
        echo "PASS: {$name}: {$colors['foreground']} on {$colors['background']}, ".($derived->only ?? 'light and dark')
            .', every contrast check passes'.($adjusted === 0 ? '' : " ({$adjusted} ".($adjusted === 1 ? 'color' : 'colors').' adjusted)').".\n";
    }

    if ($themes === []) {
        echo "FAIL: no theme folders in {$folder}.\n";

        return 1;
    }

    if ($failed > 0) {
        echo "FAIL: {$failed} of ".count($themes)." Omarchy themes cannot be followed.\n";

        return 1;
    }

    echo 'PASS: all '.count($themes)." Omarchy themes are read, and each passes every contrast check.\n";

    return 0;
}
