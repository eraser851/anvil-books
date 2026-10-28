<?php

namespace Anvil\Ui;

/**
 * Follow Omarchy (R7, BM9, BM10): the colors of the desktop's current Omarchy
 * theme, made readable.
 *
 * Offered only on a Linux desktop install (the tarball, the AUR package or the
 * portable folder: the desktop app sets ANVIL_INSTALL_DIR) when the app's user has
 * an Omarchy theme, and nowhere else. Omarchy keeps the current theme as the
 * folder current/theme: in ~/.local/state/omarchy since Omarchy 4, and in
 * ~/.config/omarchy before it; the first that has one is used (ANVIL_OMARCHY_DIR
 * names another folder instead, for tests and unusual setups).
 *
 * Six colors are read from the theme folder, in the first of these files that has
 * all six (the reader accepts only what it knows; anything else reads as nothing):
 *
 *  - colors.toml: top-level "background" and "foreground", and the four colors by
 *    name, "red", "green", "yellow" and "blue" (Omarchy 4), or as the terminal
 *    colors "color1" (red), "color2" (green), "color3" (yellow) and "color4" (blue)
 *    (Omarchy 3);
 *  - alacritty.toml: [colors.primary] background and foreground, and
 *    [colors.normal] red, green, yellow and blue.
 *
 * The files Omarchy ships are checked against its current release at build time:
 * scripts/check-omarchy-themes.php runs this reader on every theme of the release
 * that CI pins (.github/workflows/ci.yml).
 *
 * They seed ThemeDeriver::fromSeeds(), the Custom theme's rule, so the result
 * always passes every contrast check. When nothing can be read, the caller uses
 * the look for everyone instead.
 *
 * Each read is a few small files (at most 64 KB each); it is made on every page
 * that follows Omarchy, so a changed theme shows on the next page.
 */
final class Omarchy
{
    /** The six colors, in the order they are shown. */
    public const COLORS = ['background', 'foreground', 'blue', 'green', 'yellow', 'red'];

    /** A theme file larger than this is not one. */
    private const MAX_BYTES = 65536;

    /**
     * Whether this is an install that may follow Omarchy: a Linux desktop install.
     * config('anvil.omarchy.desktop') true or false decides it outright (tests).
     */
    public static function desktop(): bool
    {
        $flag = config('anvil.omarchy.desktop');

        if (is_bool($flag)) {
            return $flag;
        }

        $installDir = config('anvil.update.install_dir');

        return PHP_OS_FAMILY === 'Linux' && is_string($installDir) && $installDir !== '';
    }

    /**
     * The folders that may hold Omarchy's current/theme, in the order they are tried:
     * ANVIL_OMARCHY_DIR alone when it is set; else ~/.local/state/omarchy (Omarchy 4)
     * and ~/.config/omarchy (Omarchy 3). None when there is no home folder.
     *
     * @return list<string>
     */
    public static function folders(): array
    {
        $folder = config('anvil.omarchy.folder');

        if (is_string($folder) && $folder !== '') {
            return [rtrim($folder, '/\\')];
        }

        $home = getenv('HOME');

        if (! is_string($home) || $home === '') {
            return [];
        }

        $home = rtrim($home, '/');

        return [$home.'/.local/state/omarchy', $home.'/.config/omarchy'];
    }

    /** Whether "Follow Omarchy" is offered: a Linux desktop install with a current Omarchy theme. */
    public static function offered(): bool
    {
        return self::desktop() && self::themeFolder() !== null;
    }

    /** The current theme's folder (current/theme, a copy or a link of the theme) in the first of folders() that has one, or null. */
    public static function themeFolder(): ?string
    {
        foreach (self::folders() as $folder) {
            $theme = $folder.DIRECTORY_SEPARATOR.'current'.DIRECTORY_SEPARATOR.'theme';

            if (is_dir($theme)) {
                return $theme;
            }
        }

        return null;
    }

    /**
     * The current theme, read and made readable, or null when it is not offered
     * or cannot be read.
     */
    public static function current(): ?OmarchyLook
    {
        if (! self::desktop()) {
            return null;
        }

        $folder = self::themeFolder();

        if ($folder === null) {
            return null;
        }

        $colors = self::colorsIn($folder);

        if ($colors === null) {
            return null;
        }

        $theme = ThemeDeriver::fromSeeds($colors);

        return $theme === null ? null : new OmarchyLook(self::nameOf($folder), $colors, $theme);
    }

    /**
     * The six colors in a theme folder, or null when no file the reader knows has all six.
     *
     * @return array{background: string, foreground: string, blue: string, green: string, yellow: string, red: string}|null
     */
    public static function colorsIn(string $folder): ?array
    {
        $toml = self::read($folder.DIRECTORY_SEPARATOR.'colors.toml');

        if ($toml !== null) {
            $values = self::tomlValues($toml)[''] ?? [];
            // Omarchy 4 names the colors; Omarchy 3 wrote them as the terminal's numbered colors.
            $colors = self::pick([
                'background' => $values['background'] ?? null,
                'foreground' => $values['foreground'] ?? null,
                'blue' => $values['blue'] ?? $values['color4'] ?? null,
                'green' => $values['green'] ?? $values['color2'] ?? null,
                'yellow' => $values['yellow'] ?? $values['color3'] ?? null,
                'red' => $values['red'] ?? $values['color1'] ?? null,
            ]);

            if ($colors !== null) {
                return $colors;
            }
        }

        $alacritty = self::read($folder.DIRECTORY_SEPARATOR.'alacritty.toml');

        if ($alacritty !== null) {
            $values = self::tomlValues($alacritty);

            return self::pick([
                'background' => $values['colors.primary']['background'] ?? null,
                'foreground' => $values['colors.primary']['foreground'] ?? null,
                'blue' => $values['colors.normal']['blue'] ?? null,
                'green' => $values['colors.normal']['green'] ?? null,
                'yellow' => $values['colors.normal']['yellow'] ?? null,
                'red' => $values['colors.normal']['red'] ?? null,
            ]);
        }

        return null;
    }

    /**
     * The theme's name: the folder current/theme points to (Omarchy's themes are
     * folders named after them), in plain letters, digits, spaces and dashes.
     */
    public static function nameOf(string $folder): string
    {
        $real = realpath($folder);
        $name = basename($real === false ? $folder : $real);
        $name = (string) preg_replace('/[^A-Za-z0-9 ._-]+/', '', str_replace('_', ' ', $name));
        $name = trim(substr($name, 0, 40));

        return $name === '' || $name === 'theme' ? 'your theme' : $name;
    }

    /**
     * The values of a small TOML file that are quoted strings, by table: "" for
     * the top level, "colors.primary" for [colors.primary]. Everything else
     * (arrays, inline tables, numbers) is left out.
     *
     * @return array<string, array<string, string>>
     */
    private static function tomlValues(string $text): array
    {
        $values = [];
        $table = '';

        foreach (preg_split('/\r\n|\r|\n/', $text) ?: [] as $line) {
            $line = trim($line);

            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }

            if (preg_match('/^\[\s*([A-Za-z0-9_.-]+)\s*\]$/', $line, $match) === 1) {
                $table = $match[1];

                continue;
            }

            if (preg_match('/^([A-Za-z0-9_-]+)\s*=\s*(["\'])([^"\']*)\2\s*(#.*)?$/', $line, $match) === 1) {
                $values[$table][$match[1]] = $match[3];
            }
        }

        return $values;
    }

    /**
     * The six colors when every one is a color, normalized to #rrggbb ("0x" is
     * accepted for "#", as terminals write it).
     *
     * @param  array<string, string|null>  $raw
     * @return array{background: string, foreground: string, blue: string, green: string, yellow: string, red: string}|null
     */
    private static function pick(array $raw): ?array
    {
        $colors = [];

        foreach (self::COLORS as $key) {
            $value = $raw[$key] ?? null;

            if (! is_string($value)) {
                return null;
            }

            $value = (string) preg_replace('/^0x/i', '#', trim($value));

            if (! Color::isHex($value)) {
                return null;
            }

            $colors[$key] = Color::normalize($value);
        }

        /** @var array{background: string, foreground: string, blue: string, green: string, yellow: string, red: string} $colors */
        return $colors;
    }

    private static function read(string $path): ?string
    {
        clearstatcache(true, $path);

        if (! is_file($path) || ! is_readable($path)) {
            return null;
        }

        $size = filesize($path);

        if ($size === false || $size > self::MAX_BYTES) {
            return null;
        }

        $text = @file_get_contents($path);

        return $text === false ? null : $text;
    }
}
