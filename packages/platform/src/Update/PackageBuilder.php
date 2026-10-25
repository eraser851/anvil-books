<?php

namespace Anvil\Platform\Update;

use Anvil\Core\Product;
use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use ZipArchive;

/**
 * Makes an update package from a folder that holds a whole program folder: the
 * manifest (every file with its size, SHA-256 and mode), its signature, and the
 * ZIP with everything under the one top folder. It is what the package build
 * (packages/platform/desktop/package/make-package.php) and the tests use, so the packages
 * the build makes and the packages the updater reads are the same format by
 * construction.
 *
 * The folder must hold no links (a staged app has its links resolved), and must
 * not hold a manifest or signature of its own. Files are added in byte order of
 * their paths, with a fixed date, so the same folder gives the same ZIP. Unix
 * modes are stored in the ZIP too, so unpacking it by hand on Linux keeps the
 * programs runnable; the updater sets the modes from the manifest.
 */
final class PackageBuilder
{
    /** The date every file in the ZIP carries (2026-01-01 00:00 UTC), so a build can be repeated byte for byte. */
    private const FIXED_TIME = 1767225600;

    /**
     * The manifest of a folder.
     *
     * It needs no running application: the build script calls it with only the
     * autoloader and the product's names (see make-package.php). The product key
     * is this product's unless another is given.
     *
     * @param  list<string>  $executables  paths inside the folder that are programs (mode 0755)
     *
     * @throws UpdateException
     */
    public static function manifestFor(string $folder, string $version, string $platform, string $arch, array $executables = [], ?string $createdAt = null, ?string $product = null): UpdateManifest
    {
        if (! is_dir($folder)) {
            throw new UpdateException('There is no folder to make a package from.');
        }

        if (! ReleaseVersion::isValid($version)) {
            throw new UpdateException('"'.$version.'" is not a version number (MAJOR.MINOR.PATCH, such as 0.3.0).');
        }

        $base = rtrim(str_replace('\\', '/', (string) realpath($folder)), '/');
        $files = [];

        $items = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($folder, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST,
        );

        /** @var SplFileInfo $item */
        foreach ($items as $item) {
            $relative = ltrim(substr(str_replace('\\', '/', $item->getPathname()), strlen(rtrim(str_replace('\\', '/', $folder), '/'))), '/');

            if ($item->isLink()) {
                throw new UpdateException('"'.$relative.'" is a link. A package holds real files only: copy the app with its links resolved.');
            }

            if ($item->isDir()) {
                continue;
            }

            if (in_array($relative, [UpdateFormat::MANIFEST, UpdateFormat::SIGNATURE], true)) {
                throw new UpdateException('The folder already holds "'.$relative.'". Make the package from a clean copy.');
            }

            $problem = UpdateFormat::pathProblem($relative);

            if ($problem !== null) {
                throw new UpdateException('"'.$relative.'" cannot go in a package ('.$problem.').');
            }

            $files[] = [
                'path' => $relative,
                'size' => (int) $item->getSize(),
                'sha256' => (string) hash_file('sha256', $item->getPathname()),
                'mode' => in_array($relative, $executables, true) ? '0755' : '0644',
            ];
        }

        unset($items);

        if ($base === '' || $files === []) {
            throw new UpdateException('The folder is empty.');
        }

        usort($files, static fn (array $a, array $b): int => strcmp($a['path'], $b['path']));

        $manifest = new UpdateManifest(
            $product ?? Product::key(),
            $version,
            $platform,
            $arch,
            $createdAt ?? gmdate('Y-m-d\TH:i:s\Z'),
            $files,
        );

        // The same checks the updater makes, so a build can never write a package the updater would refuse to read.
        return UpdateManifest::fromJson($manifest->toJson());
    }

    /**
     * Write the package: the folder's files under the top folder, with the
     * manifest and its signature. Returns the manifest.
     *
     * @param  string|null  $secretKey  the signing key text, or null to write the signature given in $signature instead
     * @param  string|null  $signature  a ready signature text (for tests that need a wrong one); ignored when $secretKey is given
     *
     * @throws UpdateException
     */
    public static function write(string $folder, string $destination, UpdateManifest $manifest, ?string $secretKey, ?string $signature = null): string
    {
        $manifestBytes = $manifest->toJson();
        $signatureText = $secretKey !== null ? UpdateSignature::sign($manifestBytes, $secretKey) : (string) $signature;

        if (file_exists($destination)) {
            throw new UpdateException('The package file is already there; remove it first.');
        }

        $zip = new ZipArchive;

        if ($zip->open($destination, ZipArchive::CREATE | ZipArchive::EXCL) !== true) {
            throw new UpdateException('The package file could not be made.');
        }

        $root = UpdateFormat::root().'/';
        $add = static function (string $name, int $mode) use ($zip): void {
            $zip->setCompressionName($name, ZipArchive::CM_DEFLATE);
            $zip->setExternalAttributesName($name, ZipArchive::OPSYS_UNIX, (0100000 | $mode) << 16);
            $zip->setMtimeName($name, self::FIXED_TIME);
        };

        foreach ($manifest->files as $file) {
            $name = $root.$file['path'];

            if (! $zip->addFile($folder.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $file['path']), $name)) {
                $zip->close();
                @unlink($destination);

                throw new UpdateException('"'.$file['path'].'" could not be added to the package.');
            }

            $add($name, $file['mode'] === '0755' ? 0755 : 0644);
        }

        $zip->addFromString($root.UpdateFormat::MANIFEST, $manifestBytes);
        $add($root.UpdateFormat::MANIFEST, 0644);
        $zip->addFromString($root.UpdateFormat::SIGNATURE, $signatureText);
        $add($root.UpdateFormat::SIGNATURE, 0644);

        if (! $zip->close()) {
            @unlink($destination);

            throw new UpdateException('The package file could not be written.');
        }

        return $manifestBytes;
    }
}
