<?php

namespace Anvil\Platform\Update;

use Throwable;
use ZipArchive;

/**
 * An update package, opened and checked (see UpdateFormat for the format).
 *
 * open() checks, in this order, before anything is unpacked:
 *
 *  1. it is a ZIP file, not encrypted, with a sane number of entries, and every
 *     entry is under the one top folder with a name the format allows (see
 *     UpdateFormat::pathProblem), none twice (letter case ignored) and none a
 *     link;
 *  2. the signature (anvil-update.sig) is an Ed25519 signature of the manifest's
 *     exact bytes by a trusted key (see UpdateSignature, TrustedKeys). This comes
 *     before the manifest is even read as JSON;
 *  3. the manifest is well formed (UpdateManifest::fromJson);
 *  4. the files in the ZIP are exactly the files the manifest lists, no more and
 *     no fewer, with the sizes it lists.
 *
 * extractTo() then unpacks into a folder that must not exist yet, one file at a
 * time, counting and hashing the bytes as they are written: a file longer than
 * the manifest says is stopped there, and any SHA-256 that differs refuses the
 * whole package and removes what was unpacked. What is left afterwards is exactly
 * what the signed manifest lists, plus the manifest and the signature.
 */
final class UpdatePackage
{
    private const CHUNK = 1048576;

    /**
     * @param  array<string, int>  $entries  path inside the program folder => index in the ZIP, for the listed files
     */
    private function __construct(
        private ZipArchive $zip,
        public readonly UpdateManifest $manifest,
        public readonly string $manifestBytes,
        public readonly string $signature,
        public readonly string $keyId,
        private readonly array $entries,
    ) {}

    /**
     * @param  array<string, string>  $trusted  key id => public key (TrustedKeys::all())
     *
     * @throws UpdateException
     */
    public static function open(string $path, array $trusted): self
    {
        if (! class_exists(ZipArchive::class)) {
            throw new UpdateException('PHP\'s zip extension is not loaded, so update packages cannot be read here.');
        }

        if (! is_file($path) || ! is_readable($path)) {
            throw new UpdateException('The package file cannot be found or read.');
        }

        $zip = new ZipArchive;

        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            throw new UpdateException('This file is not a ZIP file, or it is damaged, so it is not an update package. Nothing was installed.');
        }

        try {
            [$files, $folders] = self::entries($zip);

            $manifestIndex = $files[UpdateFormat::MANIFEST]['index'] ?? null;
            $signatureIndex = $files[UpdateFormat::SIGNATURE]['index'] ?? null;

            if ($manifestIndex === null || $signatureIndex === null) {
                throw new UpdateException('This ZIP file has no signed list of files in its top folder, so it is not an update package for this app. Nothing was installed.');
            }

            $manifestBytes = self::read($zip, $manifestIndex, UpdateFormat::MAX_MANIFEST_BYTES);
            $signature = self::read($zip, $signatureIndex, UpdateFormat::MAX_SIGNATURE_BYTES);

            // The signature first: nothing in the manifest is read before it is known to be the publisher's.
            $keyId = UpdateSignature::verify($manifestBytes, $signature, $trusted);
            $manifest = UpdateManifest::fromJson($manifestBytes);

            unset($files[UpdateFormat::MANIFEST], $files[UpdateFormat::SIGNATURE]);

            $entries = self::match($manifest, $files, $folders);
        } catch (Throwable $exception) {
            $zip->close();

            throw $exception instanceof UpdateException ? $exception : new UpdateException('The package could not be read ('.class_basename($exception).'). Nothing was installed.');
        }

        return new self($zip, $manifest, $manifestBytes, $signature, $keyId, $entries);
    }

    /**
     * Unpack the package into $folder, which must not exist yet. On any problem
     * the folder is removed again and the exception says why.
     *
     * @throws UpdateException
     */
    public function extractTo(string $folder): void
    {
        clearstatcache();

        if (file_exists($folder)) {
            throw new UpdateException('The folder for the new version is already there, so nothing was unpacked.');
        }

        if (! @mkdir($folder, 0755, true)) {
            throw new UpdateException('The folder for the new version could not be made beside the program folder. Check that you may write there and that the disk has room.');
        }

        try {
            foreach ($this->manifest->files as $file) {
                $this->extractOne($file, $folder);
            }

            self::writeFile($folder.DIRECTORY_SEPARATOR.UpdateFormat::MANIFEST, $this->manifestBytes);
            self::writeFile($folder.DIRECTORY_SEPARATOR.UpdateFormat::SIGNATURE, $this->signature);
        } catch (Throwable $exception) {
            Folders::removeTree($folder);

            throw $exception instanceof UpdateException ? $exception : new UpdateException('The package could not be unpacked ('.class_basename($exception).'). Nothing was installed. Check that the disk has room.');
        }
    }

    /**
     * A small listed file's contents, checked against its signed checksum, without
     * unpacking anything (the version the package's app says it is, for one).
     *
     * @throws UpdateException
     */
    public function readListed(string $path, int $limit = 65536): string
    {
        $file = $this->manifest->file($path);

        if ($file === null || $file['size'] > $limit) {
            throw new UpdateException('"'.$path.'" is not in the package, or is far too big. Nothing was installed.');
        }

        $bytes = self::read($this->zip, $this->entries[$path], $limit);

        if (strlen($bytes) !== $file['size'] || ! hash_equals($file['sha256'], hash('sha256', $bytes))) {
            throw new UpdateException('"'.$path.'" in the package does not match its signed checksum, so the package was changed or is damaged. Nothing was installed.');
        }

        return $bytes;
    }

    public function close(): void
    {
        $this->zip->close();
    }

    /**
     * Every entry of the ZIP, checked: files (path => index, size) and folders,
     * by their path inside the top folder.
     *
     * @return array{0: array<string, array{index: int, size: int}>, 1: array<string, true>}
     *
     * @throws UpdateException
     */
    private static function entries(ZipArchive $zip): array
    {
        $count = $zip->numFiles;

        if ($count < 3 || $count > UpdateFormat::MAX_FILES * 2) {
            throw new UpdateException('This ZIP file is empty or far too big to be an update package. Nothing was installed.');
        }

        $prefix = UpdateFormat::root().'/';
        $files = [];
        $folders = [];
        $seen = [];

        for ($index = 0; $index < $count; $index++) {
            $stat = $zip->statIndex($index, ZipArchive::FL_UNCHANGED);

            if ($stat === false) {
                throw new UpdateException('An entry of the ZIP file cannot be read. Nothing was installed.');
            }

            $name = (string) $stat['name'];

            if (($stat['encryption_method'] ?? 0) !== 0) {
                throw new UpdateException('The package is encrypted, which an update package never is. Nothing was installed.');
            }

            if (! str_starts_with($name, $prefix) && $name !== $prefix) {
                throw new UpdateException('Something in the ZIP file is not inside its "'.UpdateFormat::root().'" folder, so it is not an update package for this app. Nothing was installed.');
            }

            $opsys = 0;
            $attributes = 0;

            if ($zip->getExternalAttributesIndex($index, $opsys, $attributes, ZipArchive::FL_UNCHANGED) && $opsys === ZipArchive::OPSYS_UNIX && (($attributes >> 16) & 0170000) === 0120000) {
                throw new UpdateException('The package holds a link, which an update package never does. Nothing was installed.');
            }

            $isFolder = str_ends_with($name, '/');
            $path = rtrim(substr($name, strlen($prefix)), '/');

            if ($path === '') {
                if (! $isFolder) {
                    throw new UpdateException('The ZIP file\'s top folder is not a folder. Nothing was installed.');
                }

                continue;
            }

            $problem = UpdateFormat::pathProblem($path);

            if ($problem !== null) {
                throw new UpdateException('A name in the package is not acceptable ('.$problem.'). Nothing was installed.');
            }

            $folded = UpdateFormat::foldCase($path);

            if (isset($seen[$folded])) {
                throw new UpdateException('The package holds "'.$path.'" twice (letter case is ignored, as Windows does). Nothing was installed.');
            }

            $seen[$folded] = true;

            if ($isFolder) {
                if ((int) $stat['size'] !== 0) {
                    throw new UpdateException('A folder in the package has contents of its own, which a folder cannot. Nothing was installed.');
                }

                $folders[$path] = true;
            } else {
                $files[$path] = ['index' => $index, 'size' => (int) $stat['size']];
            }
        }

        return [$files, $folders];
    }

    /**
     * The files in the ZIP must be the listed files exactly, with the listed sizes.
     *
     * @param  array<string, array{index: int, size: int}>  $files
     * @param  array<string, true>  $folders
     * @return array<string, int>
     *
     * @throws UpdateException
     */
    private static function match(UpdateManifest $manifest, array $files, array $folders): array
    {
        $entries = [];
        $needed = [];

        foreach ($manifest->files as $file) {
            $entry = $files[$file['path']] ?? null;

            if ($entry === null) {
                throw new UpdateException('The package\'s list names "'.$file['path'].'", which is not in the package. Nothing was installed.');
            }

            if ($entry['size'] !== $file['size']) {
                throw new UpdateException('"'.$file['path'].'" in the package is not the size its list says, so the package was changed or is damaged. Nothing was installed.');
            }

            $entries[$file['path']] = $entry['index'];
            unset($files[$file['path']]);

            // Every folder above a listed file may have an entry of its own.
            $parts = explode('/', $file['path']);
            array_pop($parts);
            $folder = '';

            foreach ($parts as $part) {
                $folder = $folder === '' ? $part : $folder.'/'.$part;
                $needed[$folder] = true;
            }
        }

        if ($files !== []) {
            throw new UpdateException('The package holds "'.array_key_first($files).'", which its signed list does not name, so it was not installed.');
        }

        foreach (array_keys($folders) as $folder) {
            if (! isset($needed[$folder])) {
                throw new UpdateException('The package holds the folder "'.$folder.'", which its signed list does not account for, so it was not installed.');
            }
        }

        return $entries;
    }

    /**
     * Read a small entry whole, but never more than $limit bytes.
     *
     * @throws UpdateException
     */
    private static function read(ZipArchive $zip, int $index, int $limit): string
    {
        $stream = $zip->getStreamIndex($index);

        if ($stream === false) {
            throw new UpdateException('A file in the package cannot be read. Nothing was installed.');
        }

        try {
            $bytes = stream_get_contents($stream, $limit + 1);
        } finally {
            fclose($stream);
        }

        if ($bytes === false || strlen($bytes) > $limit) {
            throw new UpdateException('The package\'s list of files or its signature is far too big. Nothing was installed.');
        }

        return $bytes;
    }

    /**
     * @param  array{path: string, size: int, sha256: string, mode: string}  $file
     *
     * @throws UpdateException
     */
    private function extractOne(array $file, string $folder): void
    {
        $target = $folder.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $file['path']);
        $parent = dirname($target);

        if (! is_dir($parent) && ! @mkdir($parent, 0755, true) && ! is_dir($parent)) {
            throw new UpdateException('A folder for the new version could not be made. Check that the disk has room.');
        }

        $source = $this->zip->getStreamIndex($this->entries[$file['path']]);
        $handle = @fopen($target, 'xb');

        if ($source === false || $handle === false) {
            if ($source !== false) {
                fclose($source);
            }

            throw new UpdateException('"'.$file['path'].'" could not be unpacked. Check that the disk has room.');
        }

        $hash = hash_init('sha256');
        $written = 0;

        try {
            while (! feof($source)) {
                $chunk = fread($source, self::CHUNK);

                if ($chunk === false) {
                    throw new UpdateException('"'.$file['path'].'" in the package is damaged. Nothing was installed.');
                }

                $written += strlen($chunk);

                // A file that unpacks to more than its list says is stopped here, before it can fill the disk.
                if ($written > $file['size']) {
                    throw new UpdateException('"'.$file['path'].'" in the package is bigger than its list says, so the package was changed or is damaged. Nothing was installed.');
                }

                hash_update($hash, $chunk);

                if ($chunk !== '' && @fwrite($handle, $chunk) !== strlen($chunk)) {
                    throw new UpdateException('The new version could not be unpacked. Check that the disk has room.');
                }
            }
        } finally {
            fclose($source);
            fclose($handle);
        }

        if ($written !== $file['size'] || ! hash_equals($file['sha256'], hash_final($hash))) {
            throw new UpdateException('"'.$file['path'].'" in the package does not match its signed checksum, so the package was changed or is damaged. Nothing was installed.');
        }

        if (PHP_OS_FAMILY !== 'Windows') {
            @chmod($target, $file['mode'] === '0755' ? 0755 : 0644);
        }
    }

    /**
     * @throws UpdateException
     */
    private static function writeFile(string $path, string $bytes): void
    {
        if (@file_put_contents($path, $bytes) !== strlen($bytes)) {
            throw new UpdateException('The new version could not be unpacked. Check that the disk has room.');
        }

        if (PHP_OS_FAMILY !== 'Windows') {
            @chmod($path, 0644);
        }
    }
}
