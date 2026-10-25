<?php

namespace Anvil\Platform\Update;

use Anvil\Core\Product;

/**
 * The update package format, version 1 ("anvil-update/1"). docs/updates.md
 * describes it for people; this class holds the fixed values and the rules for
 * the names of the files inside a package.
 *
 * A package is a ZIP file. Everything in it is under one top folder (root(), the
 * product's id), so
 * unpacking the portable ZIP by hand gives one folder, the program folder. That
 * folder holds the program files and two more:
 *
 *   anvil-update.json  the manifest: product, version, platform, processor, and
 *                      for every other file its path, size, SHA-256 and mode
 *   anvil-update.sig   an Ed25519 signature of the manifest (UpdateSignature)
 *
 * The signature makes the manifest trustworthy, and the manifest makes every
 * file trustworthy: a file whose bytes differ from the manifest, a file the
 * manifest does not list, and a listed file that is missing are each refused.
 * The portable ZIP for a person to unpack and the package the updater installs
 * are the same file.
 */
final class UpdateFormat
{
    public const NAME = 'anvil-update';

    public const VERSION = 1;

    public const MANIFEST = 'anvil-update.json';

    public const SIGNATURE = 'anvil-update.sig';

    /** The longest manifest that is read at all (a full app lists about ten thousand files). */
    public const MAX_MANIFEST_BYTES = 16 * 1048576;

    public const MAX_SIGNATURE_BYTES = 4096;

    public const MAX_FILES = 60000;

    public const MAX_FILE_BYTES = 1024 * 1048576;

    public const MAX_TOTAL_BYTES = 4 * 1024 * 1048576;

    /** The longest path inside the program folder: room for a long install folder before Windows' 260-character limit. */
    public const MAX_PATH_CHARS = 180;

    /** What is signed: this, a line break, then the manifest's bytes exactly as they are in the package. */
    public const SIGNATURE_CONTEXT = 'anvil-update/1/manifest';

    /** The update's own files in the data folder. */
    public const STATE_FOLDER = 'update';

    public const STATE_FILE = 'update.json';

    /** Present while an update is being put in place (written by the launchers' update helper). */
    public const APPLYING_FILE = 'applying';

    /** The program folder's siblings: the new version waiting to go in, the old one kept for going back, and a version that failed. */
    public const STAGING_SUFFIX = '.next';

    public const PREVIOUS_SUFFIX = '.previous';

    public const FAILED_SUFFIX = '.failed';

    /** Every package must hold these, for every platform. */
    public const REQUIRED_FILES = ['Caddyfile', 'app/artisan', 'app/artisan.php', 'app/RELEASE.json', 'app/public/index.php', 'app/vendor/autoload.php'];

    /** The one top folder of every package: the product's id, such as anvil-books. */
    public static function root(): string
    {
        return Product::id();
    }

    /** The Linux runner's name in a package, such as anvil-books-run. */
    public static function runner(): string
    {
        return Product::id().'-run';
    }

    /**
     * What every package must hold for its platform, besides REQUIRED_FILES: the
     * launcher and its start file, or the runner.
     *
     * @return list<string>
     */
    public static function platformFiles(string $platform): array
    {
        return match ($platform) {
            'windows' => ['launcher.ps1', 'start.cmd', 'php.ini', 'php.exe'],
            'linux' => [self::runner()],
            default => [],
        };
    }

    /** The file name a package is published under, such as anvil-books-0.3.0-windows-x86_64.zip. */
    public static function packageName(string $version, string $platform, string $arch): string
    {
        return sprintf('%s-%s-%s-%s.zip', self::root(), $version, $platform, $arch);
    }

    /**
     * Why a path inside the program folder is not acceptable, or null when it is.
     *
     * A path is relative, uses "/" between its parts, and every part is a name
     * that both Windows and Linux can hold and that cannot reach outside the
     * folder: no "." or "..", no empty part, no backslash or colon (a drive, or
     * a second stream of a file on Windows), no control characters, nothing
     * Windows forbids in a name (< > " | ? *), no part that ends in a space or a
     * dot, and none of the device names Windows reserves (CON, NUL, COM1 and the
     * rest, with or without an extension).
     */
    public static function pathProblem(string $path): ?string
    {
        if ($path === '' || strlen($path) > self::MAX_PATH_CHARS || ! mb_check_encoding($path, 'UTF-8')) {
            return 'an empty, too long or badly encoded name';
        }

        if (preg_match('/[\x00-\x1F\x7F\\\\:<>"|?*]/', $path) === 1) {
            return 'a character that is not allowed in a file name';
        }

        foreach (explode('/', $path) as $part) {
            if ($part === '' || $part === '.' || $part === '..') {
                return 'an empty part, or a part that points at a folder above';
            }

            if (str_ends_with($part, ' ') || str_ends_with($part, '.') || str_starts_with($part, ' ')) {
                return 'a name that starts with a space or ends with a space or a dot';
            }

            if (preg_match('/^(CON|PRN|AUX|NUL|COM[0-9]|LPT[0-9])(\..*)?$/i', $part) === 1) {
                return 'a name that Windows reserves for a device';
            }
        }

        return null;
    }

    /** The form two names take when compared the way Windows compares them (ignoring case). */
    public static function foldCase(string $path): string
    {
        return mb_strtolower($path, 'UTF-8');
    }
}
