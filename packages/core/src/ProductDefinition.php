<?php

namespace Anvil\Core;

use JsonException;
use RuntimeException;

/**
 * What an application built on the shared platform is: product.json at the root
 * of its repository. Every name the packages show, write or ship comes from here
 * (through config/anvil.php, see Product), so nothing in packages/ names a product.
 *
 *     key          the short id in install.json, export manifests, backup headers
 *                  and update manifests ("books")
 *     name         the name people see ("Anvil Books")
 *     id           the id in file and folder names ("anvil-books")
 *     summary      one sentence about the product, for the desktop menu entry
 *     palette      the theme a new browser starts with
 *     theme        light, dark or system: the mode a new browser starts with
 *     accent       the starting color of the Custom theme, as #rrggbb
 *     desktop      data_folder: the desktop app's data folder name; port: its loopback port;
 *                  trial_setup: for each of the product's own setup steps after the
 *                  business, in order, the answers the desktop trial's smoke test
 *                  posts (Books: {"chart": {"chart": "template"}}); may be left out;
 *                  menu (optional): the Linux menu entry's words: generic_name (what kind
 *                  of program it is, "Bookkeeping"), categories (freedesktop.org menu
 *                  categories, ["Office", "Finance"]) and keywords (what people may type
 *                  to find it); a line whose words are left out is left out of the entry
 *     words        data: what a person keeps in the app ("books": "your books were restored");
 *                  organization: what setup asks the name of ("business");
 *                  organization_help: the hint under that name (may be empty);
 *                  prerelease: a sentence the setup page adds while the product is a
 *                  pre-release (may be empty);
 *                  summary_accent: the one word of the summary the sign-in panel sets in
 *                  the sidebar's accent ("own"; may be empty)
 *     transfer     excluded_tables: tables of the product's own that exports and
 *                  backups leave out, each with the reason
 *     source       (optional) url: where the project's source code is (an https address);
 *                  version_url: the address of one version's source, with {version}
 *                  where the version goes (may be left out). Settings > About links
 *                  to it, so no page or class names the address or whose it is.
 *     contact      (optional) email: the project's contact address, which CODE_OF_CONDUCT.md
 *                  gives; a placeholder until the first public release. The app does not
 *                  read it; scripts/check-docs.php --public-release checks it is set.
 *     icons        (optional) folder: where the product's icons are, relative to the
 *                  application (resources/icons); tile: the icon's tile color, as #rrggbb.
 *                  The folder must hold every file of ICON_FILES (with <id> the product
 *                  id), each PNG the size its name says; load() checks them.
 *
 * The palette is the theme a new browser starts with, so it may not be a theme
 * with one mode only (Terminal, Hearth), the person's own Custom theme or the
 * desktop's Omarchy theme: NOT_A_DEFAULT.
 *
 * The desktop build reads the same file (packages/platform/desktop/product.php).
 * The version is not here: every build writes it into RELEASE.json (see ReleaseFile).
 */
final class ProductDefinition
{
    /** The words every product gives. */
    public const WORDS = ['data', 'organization', 'organization_help', 'prerelease', 'summary_accent'];

    /** The words that may be empty (or left out). */
    public const OPTIONAL_WORDS = ['organization_help', 'prerelease', 'summary_accent'];

    public const THEMES = ['light', 'dark', 'system'];

    /** Palettes that may never be a product's default: the dark-only presets, Custom and Follow Omarchy. */
    public const NOT_A_DEFAULT = ['terminal', 'hearth', 'custom', 'omarchy'];

    /**
     * The files of the icons folder, with <id> for the product id: the icon, its small
     * variant (16 to 32 px) and the mark (no tile) as SVG; PNGs at each size (16 to 32
     * from the small variant; 180 for Apple's home screen, 192 and 512 for the web
     * manifest); the full Windows icon (16 to 256) and a lighter favicon (16, 32, 48).
     *
     * @var list<string>
     */
    public const ICON_FILES = [
        '<id>.svg', '<id>-small.svg', '<id>-mark.svg',
        '<id>-16.png', '<id>-24.png', '<id>-32.png', '<id>-48.png', '<id>-64.png', '<id>-128.png',
        '<id>-180.png', '<id>-192.png', '<id>-256.png', '<id>-512.png', '<id>-1024.png',
        '<id>.ico', 'favicon.ico',
    ];

    /**
     * @param  array<string, string>  $words
     * @param  array<string, string>  $excludedTables  table => why it is left out
     * @param  array<string, array<string, string>>  $trialSetup  step => the form fields the desktop trial posts
     * @param  list<string>  $menuCategories  the menu entry's categories
     * @param  list<string>  $menuKeywords  the menu entry's keywords
     */
    public function __construct(
        public readonly string $key,
        public readonly string $name,
        public readonly string $id,
        public readonly string $summary,
        public readonly string $palette,
        public readonly string $theme,
        public readonly string $accent,
        public readonly string $dataFolder,
        public readonly int $port,
        public readonly array $words,
        public readonly array $excludedTables,
        public readonly array $trialSetup = [],
        public readonly ?string $iconFolder = null,
        public readonly ?string $iconTile = null,
        public readonly string $menuGenericName = '',
        public readonly array $menuCategories = [],
        public readonly array $menuKeywords = [],
        public readonly ?string $sourceUrl = null,
        public readonly ?string $sourceVersionUrl = null,
    ) {}

    /**
     * The icon files this product has, by name, or [] when product.json names no icons.
     *
     * @return list<string>
     */
    public function iconFiles(): array
    {
        return $this->iconFolder === null ? [] : array_map(fn (string $file): string => str_replace('<id>', $this->id, $file), self::ICON_FILES);
    }

    /**
     * Check that the icons folder under the application folder $root holds every
     * file, that each PNG is the size its name says and is square, that each .ico
     * is an icon file, and that each SVG is a drawing with no script in it.
     *
     * @throws RuntimeException a file is missing or wrong (the message names it)
     */
    public function checkIcons(string $root): void
    {
        if ($this->iconFolder === null) {
            return;
        }

        $folder = rtrim($root, '/\\').DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $this->iconFolder);

        foreach ($this->iconFiles() as $file) {
            $path = $folder.DIRECTORY_SEPARATOR.$file;
            $name = $this->iconFolder.'/'.$file;

            if (! is_file($path) || filesize($path) === 0 || filesize($path) > 1048576) {
                throw new RuntimeException("The product's icon {$name} is missing, empty or too big.");
            }

            $head = (string) file_get_contents($path, false, null, 0, 32);

            if (str_ends_with($file, '.png')) {
                preg_match('/-(\d+)\.png$/', $file, $size);

                if (! str_starts_with($head, "\x89PNG\r\n\x1a\n") || strlen($head) < 24) {
                    throw new RuntimeException("The product's icon {$name} is not a PNG picture.");
                }

                $width = unpack('N', substr($head, 16, 4))[1];
                $height = unpack('N', substr($head, 20, 4))[1];

                if ($width !== (int) $size[1] || $height !== (int) $size[1]) {
                    throw new RuntimeException("The product's icon {$name} is {$width} x {$height} pixels, not {$size[1]} x {$size[1]}.");
                }
            } elseif (str_ends_with($file, '.ico')) {
                if (! str_starts_with($head, "\x00\x00\x01\x00")) {
                    throw new RuntimeException("The product's icon {$name} is not a Windows icon file.");
                }
            } else {
                $svg = (string) file_get_contents($path);

                if (! str_starts_with(ltrim($svg), '<svg') || preg_match('/<script|\son[a-z]+\s*=|javascript:/i', $svg) === 1) {
                    throw new RuntimeException("The product's icon {$name} is not a plain SVG drawing.");
                }
            }
        }
    }

    /**
     * Read and check a product.json.
     *
     * @throws RuntimeException the file is missing, is not JSON, or a field is missing or wrong (the message names it)
     */
    public static function load(string $path): self
    {
        if (! is_file($path) || filesize($path) > 65536) {
            throw new RuntimeException('The product definition '.$path.' is missing or too big.');
        }

        try {
            $data = json_decode((string) file_get_contents($path), true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new RuntimeException('The product definition '.$path.' is not JSON.');
        }

        if (! is_array($data)) {
            throw new RuntimeException('The product definition '.$path.' is not a list of fields.');
        }

        $product = self::fromArray($data);
        $product->checkIcons(dirname($path));

        return $product;
    }

    /**
     * @param  array<string, mixed>  $data
     *
     * @throws RuntimeException a field is missing or wrong
     */
    public static function fromArray(array $data): self
    {
        $desktop = self::section($data, 'desktop');
        $words = self::section($data, 'words');
        $transfer = self::section($data, 'transfer');

        $clean = [];

        foreach (self::WORDS as $word) {
            $optional = in_array($word, self::OPTIONAL_WORDS, true);
            $value = $words[$word] ?? ($optional ? '' : null);

            if (! is_string($value) || (! $optional && trim($value) === '')) {
                throw new RuntimeException('The product definition needs words.'.$word.' as text.');
            }

            $clean[$word] = $value;
        }

        $excluded = $transfer['excluded_tables'] ?? [];

        if (! is_array($excluded)) {
            throw new RuntimeException('The product definition\'s transfer.excluded_tables must be a list of table names and reasons.');
        }

        foreach ($excluded as $table => $reason) {
            if (! is_string($table) || preg_match('/^[A-Za-z0-9_]{1,64}$/D', $table) !== 1 || ! is_string($reason) || trim($reason) === '') {
                throw new RuntimeException('The product definition\'s transfer.excluded_tables must name each table (letters, digits and underscores) with a reason.');
            }
        }

        $trialSetup = $desktop['trial_setup'] ?? [];

        if (! is_array($trialSetup)) {
            throw new RuntimeException('The product definition\'s desktop.trial_setup must list setup steps and their answers.');
        }

        foreach ($trialSetup as $step => $fields) {
            if (! is_string($step) || preg_match('/^[a-z][a-z0-9-]{0,31}$/D', $step) !== 1 || ! is_array($fields) || $fields === []) {
                throw new RuntimeException('The product definition\'s desktop.trial_setup must name each step (lower-case letters, digits and dashes) with its answers.');
            }

            foreach ($fields as $field => $value) {
                if (! is_string($field) || preg_match('/^[a-z_][a-z0-9_]{0,63}$/D', $field) !== 1 || ! is_string($value) || preg_match('/[\x00-\x1f\x7f]/', $value) === 1) {
                    throw new RuntimeException('The product definition\'s desktop.trial_setup must give each answer as a field name and one line of text.');
                }
            }
        }

        [$menuGenericName, $menuCategories, $menuKeywords] = self::menu($desktop);

        $port = $desktop['port'] ?? null;

        if (! is_int($port) || $port < 1024 || $port > 65535) {
            throw new RuntimeException('The product definition needs desktop.port as a whole number from 1024 to 65535.');
        }

        $theme = self::text($data, 'theme');

        if (! in_array($theme, self::THEMES, true)) {
            throw new RuntimeException('The product definition\'s theme must be light, dark or system.');
        }

        $accent = self::text($data, 'accent');

        if (preg_match('/^#[0-9a-f]{6}$/iD', $accent) !== 1) {
            throw new RuntimeException('The product definition\'s accent must be a color like #1d5fbf.');
        }

        $palette = self::matching($data, 'palette', '/^[a-z][a-z0-9-]{0,31}$/D', 'a palette key');

        if (in_array($palette, self::NOT_A_DEFAULT, true)) {
            throw new RuntimeException("The product definition's palette cannot be {$palette}: a product starts in one of the twelve themes or High contrast.");
        }

        [$sourceUrl, $sourceVersionUrl] = self::source($data);

        [$iconFolder, $iconTile] = [null, null];

        if (array_key_exists('icons', $data)) {
            $icons = self::section($data, 'icons');
            $iconFolder = self::matching($icons, 'folder', '~^[A-Za-z0-9_-]+(/[A-Za-z0-9_-]+)*$~D', 'a folder inside the application (letters, digits, dashes and underscores, separated by /)', 'icons.');
            $iconTile = self::text($icons, 'tile', 'icons.');

            if (preg_match('/^#[0-9a-f]{6}$/iD', $iconTile) !== 1) {
                throw new RuntimeException("The product definition's icons.tile must be a color like #0b2a4f.");
            }

            $iconTile = strtolower($iconTile);
        }

        return new self(
            key: self::matching($data, 'key', '/^[a-z][a-z0-9-]{0,31}$/D', 'lower-case letters, digits and dashes'),
            name: self::text($data, 'name'),
            id: self::matching($data, 'id', '/^[a-z][a-z0-9-]{0,63}$/D', 'lower-case letters, digits and dashes'),
            summary: self::text($data, 'summary'),
            palette: $palette,
            theme: $theme,
            accent: strtolower($accent),
            dataFolder: self::matching($desktop, 'data_folder', '/^[A-Za-z0-9][A-Za-z0-9._-]{0,63}$/D', 'letters, digits, dots, dashes and underscores', 'desktop.'),
            port: $port,
            words: $clean,
            excludedTables: $excluded,
            trialSetup: $trialSetup,
            iconFolder: $iconFolder,
            iconTile: $iconTile,
            menuGenericName: $menuGenericName,
            menuCategories: $menuCategories,
            menuKeywords: $menuKeywords,
            sourceUrl: $sourceUrl,
            sourceVersionUrl: $sourceVersionUrl,
        );
    }

    /**
     * source: where the source code is, and where one version's is. Both are put
     * into a link, so each must be a plain https address: no spaces, quotes, angle
     * brackets or control characters.
     *
     * @param  array<string, mixed>  $data
     * @return array{0: string|null, 1: string|null}
     *
     * @throws RuntimeException an address is wrong
     */
    private static function source(array $data): array
    {
        if (! array_key_exists('source', $data)) {
            return [null, null];
        }

        $source = $data['source'];
        $address = '~^https://[^\s"\'<>\\\\\x00-\x1f\x7f]{1,300}$~D';

        if (! is_array($source) || ! is_string($source['url'] ?? null) || preg_match($address, $source['url']) !== 1) {
            throw new RuntimeException('The product definition\'s source.url must be an https address, with no spaces or quotes.');
        }

        $version = $source['version_url'] ?? null;

        if ($version !== null && (! is_string($version) || preg_match($address, $version) !== 1 || ! str_contains($version, '{version}'))) {
            throw new RuntimeException('The product definition\'s source.version_url must be an https address with {version} where the version goes.');
        }

        return [$source['url'], $version];
    }

    /**
     * desktop.menu: the menu entry's generic name, categories and keywords. Each is
     * written into a desktop entry, so none may hold a semicolon (the list separator
     * there), a backslash (its escape) or a control character; a category is a name
     * of letters, digits and dashes, as the menu specification's are.
     *
     * @param  array<string, mixed>  $desktop
     * @return array{0: string, 1: list<string>, 2: list<string>}
     *
     * @throws RuntimeException a word is wrong
     */
    private static function menu(array $desktop): array
    {
        if (! array_key_exists('menu', $desktop)) {
            return ['', [], []];
        }

        $menu = $desktop['menu'];

        if (! is_array($menu)) {
            throw new RuntimeException('The product definition\'s desktop.menu must hold generic_name, categories and keywords.');
        }

        $plain = '/^[^;\\\\\x00-\x1f\x7f]{1,80}$/uD';
        $genericName = $menu['generic_name'] ?? '';

        if (! is_string($genericName) || ($genericName !== '' && (trim($genericName) === '' || preg_match($plain, $genericName) !== 1))) {
            throw new RuntimeException('The product definition\'s desktop.menu.generic_name must be one line of text, with no semicolon or backslash.');
        }

        $lists = [];

        foreach (['categories' => '/^[A-Za-z][A-Za-z0-9-]{0,63}$/D', 'keywords' => $plain] as $name => $pattern) {
            $list = $menu[$name] ?? [];

            if (! is_array($list) || ! array_is_list($list) || count($list) > 32) {
                throw new RuntimeException("The product definition's desktop.menu.{$name} must be a list of words.");
            }

            foreach ($list as $word) {
                if (! is_string($word) || trim($word) === '' || preg_match($pattern, $word) !== 1) {
                    throw new RuntimeException($name === 'categories'
                        ? "The product definition's desktop.menu.categories must be menu category names (letters, digits and dashes), such as Office."
                        : "The product definition's desktop.menu.keywords must each be a word or phrase, with no semicolon or backslash.");
                }
            }

            $lists[$name] = $list;
        }

        return [$genericName, $lists['categories'], $lists['keywords']];
    }

    /** @return array<string, mixed> */
    private static function section(array $data, string $name): array
    {
        $section = $data[$name] ?? null;

        if (! is_array($section)) {
            throw new RuntimeException('The product definition needs the section "'.$name.'".');
        }

        return $section;
    }

    private static function text(array $data, string $name, string $prefix = ''): string
    {
        $value = $data[$name] ?? null;

        if (! is_string($value) || trim($value) === '' || preg_match('/[\x00-\x1f\x7f]/', $value) === 1) {
            throw new RuntimeException('The product definition needs '.$prefix.$name.' as one line of text.');
        }

        return $value;
    }

    private static function matching(array $data, string $name, string $pattern, string $what, string $prefix = ''): string
    {
        $value = self::text($data, $name, $prefix);

        if (preg_match($pattern, $value) !== 1) {
            throw new RuntimeException('The product definition\'s '.$prefix.$name.' may hold '.$what.' only.');
        }

        return $value;
    }
}
