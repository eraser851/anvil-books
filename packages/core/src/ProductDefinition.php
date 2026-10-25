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
 *                  posts (Books: {"chart": {"chart": "template"}}); may be left out
 *     words        data: what a person keeps in the app ("books": "your books were restored");
 *                  organization: what setup asks the name of ("business");
 *                  organization_help: the hint under that name (may be empty);
 *                  prerelease: a sentence the setup page adds while the product is a
 *                  pre-release (may be empty)
 *     transfer     excluded_tables: tables of the product's own that exports and
 *                  backups leave out, each with the reason
 *
 * The desktop build reads the same file (packages/platform/desktop/product.php).
 * The version is not here: every build writes it into RELEASE.json (see ReleaseFile).
 */
final class ProductDefinition
{
    /** The words every product gives. */
    public const WORDS = ['data', 'organization', 'organization_help', 'prerelease'];

    /** The words that may be empty (or left out). */
    public const OPTIONAL_WORDS = ['organization_help', 'prerelease'];

    public const THEMES = ['light', 'dark', 'system'];

    /**
     * @param  array<string, string>  $words
     * @param  array<string, string>  $excludedTables  table => why it is left out
     * @param  array<string, array<string, string>>  $trialSetup  step => the form fields the desktop trial posts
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
    ) {}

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

        return self::fromArray($data);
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

        return new self(
            key: self::matching($data, 'key', '/^[a-z][a-z0-9-]{0,31}$/D', 'lower-case letters, digits and dashes'),
            name: self::text($data, 'name'),
            id: self::matching($data, 'id', '/^[a-z][a-z0-9-]{0,63}$/D', 'lower-case letters, digits and dashes'),
            summary: self::text($data, 'summary'),
            palette: self::matching($data, 'palette', '/^[a-z][a-z0-9-]{0,31}$/D', 'a palette key'),
            theme: $theme,
            accent: strtolower($accent),
            dataFolder: self::matching($desktop, 'data_folder', '/^[A-Za-z0-9][A-Za-z0-9._-]{0,63}$/D', 'letters, digits, dots, dashes and underscores', 'desktop.'),
            port: $port,
            words: $clean,
            excludedTables: $excluded,
            trialSetup: $trialSetup,
        );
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
