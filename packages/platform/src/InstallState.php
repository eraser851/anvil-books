<?php

namespace Anvil\Platform;

use JsonException;

/**
 * Whether this installation has finished its first-run setup.
 *
 * The answer is a marker file, `install.json`, in the data folder
 * (config('anvil.data_dir')). It holds the time setup finished and the key of
 * the product that was set up, for example:
 *
 *     { "installed_at": "2026-10-16T12:00:00Z", "product": "books" }
 *
 * A missing, unreadable or damaged file means "not installed", and so does a
 * marker written by a different product.
 */
final class InstallState
{
    public const FILE = 'install.json';

    /** The marker file is tiny. A larger one is not ours. */
    private const MAX_BYTES = 4096;

    /** Where the marker file is (or will be). */
    public function path(): string
    {
        return DataDirectory::path(self::FILE);
    }

    /** Whether setup has finished for this product. */
    public function isInstalled(): bool
    {
        $marker = $this->marker();

        return $marker !== null && $marker['product'] === (string) config('anvil.product');
    }

    /**
     * What the marker file says, or null if there is no usable marker.
     *
     * @return array{installed_at: string, product: string}|null
     */
    public function marker(): ?array
    {
        $path = $this->path();

        // The marker can change between two checks in one process (setup writes it).
        clearstatcache(true, $path);

        if (! is_file($path) || filesize($path) > self::MAX_BYTES) {
            return null;
        }

        $json = @file_get_contents($path);

        if ($json === false) {
            return null;
        }

        try {
            $data = json_decode($json, true, 4, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        if (! is_array($data)
            || ! is_string($data['installed_at'] ?? null) || $data['installed_at'] === ''
            || ! is_string($data['product'] ?? null) || $data['product'] === '') {
            return null;
        }

        return ['installed_at' => $data['installed_at'], 'product' => $data['product']];
    }

    /**
     * Record that setup has finished, now, for this product.
     *
     * The file is replaced in one step, so it is either the old marker or the
     * whole new one.
     *
     * @throws StorageException
     */
    public function markInstalled(): void
    {
        AtomicFile::write($this->path(), json_encode([
            'installed_at' => gmdate('Y-m-d\TH:i:s\Z'),
            'product' => (string) config('anvil.product'),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR).PHP_EOL);
    }
}
