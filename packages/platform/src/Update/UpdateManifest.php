<?php

namespace Anvil\Platform\Update;

use Carbon\CarbonImmutable;
use JsonException;

/**
 * The manifest of an update package (anvil-update.json): what the package is,
 * and every file in it with its size, SHA-256 and mode.
 *
 *   {
 *     "format": "anvil-update",
 *     "format_version": 1,
 *     "product": "books",
 *     "version": "0.3.1",
 *     "platform": "windows",
 *     "arch": "x86_64",
 *     "created_at": "2026-10-23T12:00:00Z",
 *     "root": "anvil-books",
 *     "files": [
 *       {"path": "app/artisan", "size": 425, "sha256": "...", "mode": "0644"},
 *       ...
 *     ]
 *   }
 *
 * The paths are inside the program folder (the package's top folder), sorted in
 * byte order, each unique even when letter case is ignored. The manifest itself
 * and the signature are not listed. "mode" is "0755" for a program and "0644" for
 * everything else; Windows ignores it.
 *
 * fromJson() is strict: anything missing, of the wrong kind, unknown in value or
 * out of the limits refuses the whole package with a plain sentence. It is only
 * ever given a manifest whose signature has already been checked, but it trusts
 * nothing in it all the same.
 */
final class UpdateManifest
{
    /**
     * @param  list<array{path: string, size: int, sha256: string, mode: string}>  $files
     */
    public function __construct(
        public readonly string $product,
        public readonly string $version,
        public readonly string $platform,
        public readonly string $arch,
        public readonly string $createdAt,
        public readonly array $files,
    ) {}

    /**
     * @throws UpdateException
     */
    public static function fromJson(string $json): self
    {
        try {
            $data = json_decode($json, true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw self::damaged('it is not JSON');
        }

        if (! is_array($data) || array_is_list($data)) {
            throw self::damaged('it is not an object');
        }

        if (($data['format'] ?? null) !== UpdateFormat::NAME) {
            throw new UpdateException('This file is not an update package for this app, so nothing was installed.');
        }

        if (($data['format_version'] ?? null) !== UpdateFormat::VERSION) {
            throw new UpdateException('This update package is in a format this version cannot read, so nothing was installed. It needs a newer version to install it; update in steps, or install it by hand.');
        }

        foreach (['product', 'version', 'platform', 'arch', 'created_at', 'root'] as $field) {
            if (! is_string($data[$field] ?? null) || $data[$field] === '') {
                throw self::damaged('"'.$field.'" is missing');
            }
        }

        if ($data['root'] !== UpdateFormat::root()) {
            throw self::damaged('its top folder is not "'.UpdateFormat::root().'"');
        }

        if (! ReleaseVersion::isValid($data['version'])) {
            throw self::damaged('its version is not a version number');
        }

        if (! in_array($data['platform'], UpdateTarget::PLATFORMS, true) || ! in_array($data['arch'], UpdateTarget::ARCHES, true)) {
            throw self::damaged('it names a platform or processor this version does not know');
        }

        $created = CarbonImmutable::createFromFormat('Y-m-d\TH:i:s\Z', $data['created_at'], 'UTC');

        if ($created === false || $created->format('Y-m-d\TH:i:s\Z') !== $data['created_at']) {
            throw self::damaged('its date is not a date');
        }

        $files = $data['files'] ?? null;

        if (! is_array($files) || ! array_is_list($files) || $files === [] || count($files) > UpdateFormat::MAX_FILES) {
            throw self::damaged('its list of files is missing, empty or too long');
        }

        $clean = [];
        $seen = [];
        $total = 0;
        $previous = null;

        foreach ($files as $file) {
            $entry = self::cleanFile($file);
            $folded = UpdateFormat::foldCase($entry['path']);

            if (isset($seen[$folded])) {
                throw self::damaged('it lists "'.$entry['path'].'" twice (letter case is ignored, as Windows does)');
            }

            if ($previous !== null && strcmp($previous, $entry['path']) >= 0) {
                throw self::damaged('its files are not in order');
            }

            if (in_array($entry['path'], [UpdateFormat::MANIFEST, UpdateFormat::SIGNATURE], true)) {
                throw self::damaged('it lists itself');
            }

            $seen[$folded] = true;
            $previous = $entry['path'];
            $total += $entry['size'];
            $clean[] = $entry;
        }

        if ($total > UpdateFormat::MAX_TOTAL_BYTES) {
            throw self::damaged('its files add up to more than this version accepts');
        }

        // A file and a folder may not have the same name ("a" and "a/b"), which no file system can hold.
        foreach ($clean as $entry) {
            $parts = explode('/', UpdateFormat::foldCase($entry['path']));
            array_pop($parts);
            $folder = '';

            foreach ($parts as $part) {
                $folder = $folder === '' ? $part : $folder.'/'.$part;

                if (isset($seen[$folder])) {
                    throw self::damaged('it lists "'.$folder.'" as a file and as a folder');
                }
            }
        }

        return new self($data['product'], $data['version'], $data['platform'], $data['arch'], $data['created_at'], $clean);
    }

    /**
     * The manifest as the package holds it: pretty-printed JSON with the files in
     * order, ending in a line break.
     */
    public function toJson(): string
    {
        $files = $this->files;
        usort($files, static fn (array $a, array $b): int => strcmp($a['path'], $b['path']));

        return json_encode([
            'format' => UpdateFormat::NAME,
            'format_version' => UpdateFormat::VERSION,
            'product' => $this->product,
            'version' => $this->version,
            'platform' => $this->platform,
            'arch' => $this->arch,
            'created_at' => $this->createdAt,
            'root' => UpdateFormat::root(),
            'files' => $files,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n";
    }

    /** The listed file at this path, or null. */
    public function file(string $path): ?array
    {
        foreach ($this->files as $file) {
            if ($file['path'] === $path) {
                return $file;
            }
        }

        return null;
    }

    /** The sum of the listed files' sizes. */
    public function totalBytes(): int
    {
        return array_sum(array_column($this->files, 'size'));
    }

    /**
     * @return array{path: string, size: int, sha256: string, mode: string}
     *
     * @throws UpdateException
     */
    private static function cleanFile(mixed $file): array
    {
        if (! is_array($file) || array_is_list($file) || array_diff(array_keys($file), ['path', 'size', 'sha256', 'mode']) !== []) {
            throw self::damaged('a file entry is not in the expected form');
        }

        $path = $file['path'] ?? null;
        $size = $file['size'] ?? null;
        $hash = $file['sha256'] ?? null;
        $mode = $file['mode'] ?? null;

        if (! is_string($path)) {
            throw self::damaged('a file entry has no path');
        }

        $problem = UpdateFormat::pathProblem($path);

        if ($problem !== null) {
            throw self::damaged('a file name is not acceptable ('.$problem.')');
        }

        if (! is_int($size) || $size < 0 || $size > UpdateFormat::MAX_FILE_BYTES) {
            throw self::damaged('the size of "'.$path.'" is not acceptable');
        }

        if (! is_string($hash) || preg_match('/^[0-9a-f]{64}$/D', $hash) !== 1) {
            throw self::damaged('the checksum of "'.$path.'" is not a SHA-256');
        }

        if ($mode !== '0644' && $mode !== '0755') {
            throw self::damaged('the mode of "'.$path.'" is not 0644 or 0755');
        }

        return ['path' => $path, 'size' => $size, 'sha256' => $hash, 'mode' => $mode];
    }

    private static function damaged(string $why): UpdateException
    {
        return new UpdateException('The package\'s list of files cannot be used ('.$why.'), so nothing was installed.');
    }
}
