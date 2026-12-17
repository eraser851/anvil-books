<?php

namespace Anvil\Platform\Transfer;

use Anvil\Platform\Backup\SealedSecrets;
use Generator;
use Throwable;
use ZipArchive;

/**
 * An export ZIP that has been opened and checked, ready to be read by an
 * import. Opening it is the first half of every import, and it changes
 * nothing: it only reads the ZIP.
 *
 * open() refuses the file, with a plain message, when:
 *
 *  - it is not a ZIP, has no manifest, or holds an entry an export never holds
 *    (or the same entry twice, or too many);
 *  - the manifest is damaged, uses a format version this application does not
 *    know, or was made by another product (see Manifest);
 *  - the files in the ZIP are not the files the manifest lists;
 *  - any file's SHA-256 differs from the manifest, or a table file does not
 *    hold the number of rows the manifest says;
 *  - a stored file's SHA-256 differs from its name (files/<store>/<sha256>);
 *  - (inside a backup only) the secrets entry is not exactly what a backup
 *    writes (see Anvil\Platform\Backup\SealedSecrets::decode()).
 *
 * Every file is read once, as a stream, to check it, so a big export is never
 * held in memory; nothing is ever extracted to a path the ZIP names.
 */
final class ExportArchive
{
    private bool $closed = false;

    /** @var array<string, string> the secrets the archive carries, checked (only inside a backup) */
    private array $secrets = [];

    private function __construct(
        private readonly ZipArchive $zip,
        private readonly Manifest $manifest,
    ) {}

    /**
     * @param  bool  $secretsAllowed  true only for the archive a backup has just been decrypted to (see BackupService): it may then be version 3 and carry the application's secrets, which are checked here with everything else. An import never allows it, so an archive with secrets is refused as a version it does not read.
     *
     * @throws TransferException
     */
    public static function open(string $path, bool $secretsAllowed = false): self
    {
        ExportFormat::requireZipSupport();

        if (! is_file($path) || ! is_readable($path)) {
            throw new TransferException('The export file could not be found or read.');
        }

        $zip = new ZipArchive;

        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            throw new TransferException('This file is not a ZIP file, or it is damaged, so nothing was imported.');
        }

        $archive = null;

        try {
            $names = self::entryNames($zip);

            if (! in_array(ExportFormat::MANIFEST, $names, true)) {
                throw new TransferException('This ZIP file has no manifest.json, so it is not an Anvil export.');
            }

            $manifest = Manifest::fromJson(self::read($zip, ExportFormat::MANIFEST, ExportFormat::MAX_MANIFEST_BYTES), $secretsAllowed);

            if ($manifest->product !== (string) config('anvil.product')) {
                $product = Manifest::label($manifest->product);

                throw new TransferException(sprintf(
                    'This export was made by a different product%s, so it cannot be imported into %s. Nothing was imported.',
                    $product === null ? '' : ' ("'.$product.'")',
                    config('anvil.name')
                ));
            }

            // The ZIP must hold exactly the files the manifest lists, and the manifest.
            $listed = [...array_keys($manifest->files), ...array_keys($manifest->storedPaths())];
            $held = array_values(array_diff($names, [ExportFormat::MANIFEST]));

            sort($listed, SORT_STRING);
            sort($held, SORT_STRING);

            if ($listed !== $held) {
                throw new TransferException('The files in this ZIP are not the files its manifest lists, so the export is damaged or was changed. Nothing was imported.');
            }

            $archive = new self($zip, $manifest);
            $archive->verify();

            // Read once its checksum has passed, and checked in full, before anything uses it.
            if ($manifest->hasSecrets()) {
                $archive->secrets = SealedSecrets::decode(self::read($zip, ExportFormat::SECRETS, SealedSecrets::MAX_ENTRY_BYTES));
            }

            return $archive;
        } catch (Throwable $exception) {
            if ($archive !== null) {
                $archive->close();
            } else {
                $zip->close();
            }

            throw $exception;
        }
    }

    public function manifest(): Manifest
    {
        return $this->manifest;
    }

    /**
     * The secrets the archive carries, by name, already checked; empty when it
     * carries none. Only the archive inside a backup can carry any.
     *
     * @return array<string, string>
     */
    public function secrets(): array
    {
        return $this->secrets;
    }

    /**
     * The lines of one table's file, numbered from 1, without their line breaks.
     * Each line is one row (see RowCodec).
     *
     * @return Generator<int, string>
     *
     * @throws TransferException a line is longer than a row may be, or the file ends in the middle of a row
     */
    public function lines(string $table): Generator
    {
        $path = ExportFormat::tableFile($table);
        $stream = $this->zip->getStream($path);

        if ($stream === false) {
            throw new TransferException('The file for the table "'.$table.'" could not be read from the export.');
        }

        try {
            $number = 0;

            while (($line = fgets($stream, RowCodec::MAX_LINE_BYTES + 2)) !== false) {
                $number++;

                if (! str_ends_with($line, "\n")) {
                    throw new TransferException('Row '.$number.' of the table "'.$table.'" is too long or is cut short, so the export is damaged. Nothing was imported.');
                }

                yield $number => substr($line, 0, -1);
            }
        } finally {
            fclose($stream);
        }
    }

    /**
     * The contents of one of the data files (settings, accent or logo), or null
     * when this export does not have it.
     *
     * @throws TransferException the file is bigger than it may be
     */
    public function dataFile(string $path): ?string
    {
        if (! isset($this->manifest->files[$path])) {
            return null;
        }

        $limit = match ($path) {
            ExportFormat::SETTINGS => ExportFormat::MAX_SETTINGS_BYTES,
            ExportFormat::BRANDING => ExportFormat::MAX_BRANDING_BYTES,
            ExportFormat::LOGO => ExportFormat::MAX_LOGO_BYTES,
            default => 0,
        };

        return self::read($this->zip, $path, $limit);
    }

    /**
     * A stream of a stored file's bytes, for the caller to read and close.
     *
     * @return resource
     *
     * @throws TransferException the export does not list the file, or it cannot be read
     */
    public function storedStream(string $store, string $hash)
    {
        if (! in_array($hash, $this->manifest->storedFiles[$store] ?? [], true)) {
            throw new TransferException('The export does not hold that stored file.');
        }

        $stream = $this->zip->getStream(ExportFormat::storedFile($store, $hash));

        if ($stream === false) {
            throw new TransferException('A stored file of "'.$store.'" could not be read from the export, so it is damaged. Nothing was imported.');
        }

        return $stream;
    }

    /** Let go of the ZIP file. Safe to call more than once. */
    public function close(): void
    {
        if ($this->closed) {
            return;
        }

        $this->closed = true;
        SealedSecrets::forget($this->secrets);

        try {
            $this->zip->close();
        } catch (Throwable) {
            // Already closed, or never usable: there is nothing left to let go of.
        }
    }

    public function __destruct()
    {
        $this->close();
    }

    /**
     * Read every file once and compare its SHA-256 with the manifest's, and the
     * lines of each table file with the row count.
     *
     * @throws TransferException
     */
    private function verify(): void
    {
        foreach ([...$this->manifest->files, ...$this->manifest->storedPaths()] as $path => $expected) {
            $stream = $this->zip->getStream($path);

            if ($stream === false) {
                throw new TransferException('The file "'.$path.'" could not be read from the export, so it is damaged. Nothing was imported.');
            }

            // Stop at the size the ZIP declares. A file that unpacks to more has been
            // tampered with, and then its checksum cannot match.
            $declared = (int) ($this->zip->statName($path)['size'] ?? 0);

            if ($declared > ExportFormat::MAX_FILE_BYTES) {
                fclose($stream);

                throw new TransferException('The file "'.$path.'" in this export is larger than it should be, so nothing was imported.');
            }

            $hash = hash_init('sha256');
            $lines = 0;
            $bytes = 0;
            $last = '';

            try {
                while (! feof($stream) && $bytes <= $declared) {
                    $chunk = fread($stream, 65536);

                    if ($chunk === false || $chunk === '') {
                        break;
                    }

                    hash_update($hash, $chunk);
                    $lines += substr_count($chunk, "\n");
                    $bytes += strlen($chunk);
                    $last = $chunk[-1];
                }
            } finally {
                fclose($stream);
            }

            if (! hash_equals($expected, hash_final($hash))) {
                throw new TransferException('The file "'.$path.'" in this export does not match its checksum, so the export is damaged or was changed. Nothing was imported.');
            }

            if (str_starts_with($path, 'tables/')) {
                $table = substr($path, 7, -6);
                $rows = $this->manifest->table($table)['rows'] ?? -1;

                if ($lines !== $rows || ($bytes > 0 && $last !== "\n")) {
                    throw new TransferException('The file for the table "'.$table.'" does not hold the number of rows the manifest says, so the export is damaged. Nothing was imported.');
                }
            }
        }
    }

    /**
     * The names of the files in a ZIP. Folder entries (names ending in a
     * slash) are skipped; every other name must be one an export holds, once.
     *
     * @return list<string>
     *
     * @throws TransferException
     */
    private static function entryNames(ZipArchive $zip): array
    {
        if ($zip->numFiles > ExportFormat::MAX_ENTRIES + ExportFormat::MAX_STORED_FILES) {
            throw new TransferException('This ZIP file holds far more files than an export does, so nothing was imported.');
        }

        /** @var array<string, true> $names */
        $names = [];
        $others = 0;

        for ($index = 0; $index < $zip->numFiles; $index++) {
            $name = (string) $zip->getNameIndex($index);

            if (str_ends_with($name, '/')) {
                continue;
            }

            $stored = ExportFormat::parseStoredFile($name) !== null;

            if (! $stored && $name !== ExportFormat::MANIFEST && ! ExportFormat::isKnownFile($name)) {
                throw new TransferException('This ZIP file holds a file that an export never holds, so it is not a usable export. Nothing was imported.');
            }

            if (isset($names[$name])) {
                throw new TransferException('This ZIP file lists the same file twice, so it is not a usable export. Nothing was imported.');
            }

            if (! $stored && ++$others > ExportFormat::MAX_ENTRIES) {
                throw new TransferException('This ZIP file holds far more files than an export does, so nothing was imported.');
            }

            $names[$name] = true;
        }

        return array_keys($names);
    }

    /**
     * One file of the ZIP, in memory, refusing one that is longer than $limit
     * bytes. The limit is checked on the bytes read, not on the size the ZIP
     * claims.
     *
     * @throws TransferException
     */
    private static function read(ZipArchive $zip, string $path, int $limit): string
    {
        $stream = $zip->getStream($path);

        if ($stream === false) {
            throw new TransferException('The file "'.$path.'" could not be read from the export.');
        }

        try {
            $contents = stream_get_contents($stream, $limit + 1);
        } finally {
            fclose($stream);
        }

        if ($contents === false || strlen($contents) > $limit) {
            throw new TransferException('The file "'.$path.'" in this export is larger than it should be, so nothing was imported.');
        }

        return $contents;
    }
}
