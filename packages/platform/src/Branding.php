<?php

namespace Anvil\Platform;

use Anvil\Ui\InstallAccent;
use InvalidArgumentException;
use JsonException;

/**
 * How this installation looks to the people using it, kept in the data folder
 * (config('anvil.data_dir')), never in the repository.
 *
 *  - `branding.json` holds the settings, and only these fields:
 *
 *        accent   the install's accent color, as "#rrggbb" (optional). It is the
 *                 color a person's first Custom theme starts from. When it is
 *                 not set, the default from config('anvil.accent') applies.
 *
 *  - `branding/logo.png` is the logo: a PNG that LogoImage made from the
 *    picture that was uploaded. It is served by a route and is never in `public/`.
 *
 * The business name and address are not here. They are the answers from setup
 * and stay in `settings.json` (see SettingsStore).
 *
 * Reading never fails: a missing, damaged or oversized file, or a field that is
 * not valid, reads as "not set". A field the class does not know is ignored and
 * is dropped the next time the file is written, so nothing else can get into it.
 * Writes are atomic, and both files are private to their owner (mode 0600,
 * where the platform supports it).
 */
final class Branding implements InstallAccent
{
    public const FILE = 'branding.json';

    /** The logo's place in the data folder, below the folder `branding`. */
    public const LOGO_FOLDER = 'branding';

    public const LOGO_FILE = 'logo.png';

    /** The settings file is a few short fields. A larger one is not ours. */
    private const MAX_BYTES = 4096;

    /** A stored logo is a PNG of at most 1024 pixels a side. A larger file is not ours. */
    private const MAX_LOGO_BYTES = 8388608;

    private const PNG_SIGNATURE = "\x89PNG\r\n\x1a\n";

    /** Where the settings file is (or will be). */
    public function path(): string
    {
        return DataDirectory::path(self::FILE);
    }

    /** Where the logo file is (or will be). */
    public function logoPath(): string
    {
        return DataDirectory::path(self::LOGO_FOLDER.DIRECTORY_SEPARATOR.self::LOGO_FILE);
    }

    /**
     * What is saved, checked field by field. Fields that are missing or not
     * valid are left out.
     *
     * @return array{accent?: string}
     */
    public function read(): array
    {
        $path = $this->path();

        clearstatcache(true, $path);

        if (! is_file($path) || filesize($path) > self::MAX_BYTES) {
            return [];
        }

        $json = @file_get_contents($path);

        if ($json === false) {
            return [];
        }

        try {
            $data = json_decode($json, true, 4, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return [];
        }

        if (! is_array($data)) {
            return [];
        }

        $saved = [];

        if (is_string($data['accent'] ?? null) && self::isAccent($data['accent'])) {
            $saved['accent'] = strtolower($data['accent']);
        }

        return $saved;
    }

    /** The saved accent color as "#rrggbb", or null when none is set. */
    public function accent(): ?string
    {
        return $this->read()['accent'] ?? null;
    }

    /**
     * Save the accent color, or pass null to go back to the default.
     *
     * Only the shape is checked here ("#rrggbb"). Whether the color is readable
     * enough is the caller's business (see Anvil\Ui\AccentCheck).
     *
     * @throws InvalidArgumentException the color is not "#rrggbb"
     * @throws StorageException the file could not be written
     */
    public function saveAccent(?string $accent): void
    {
        $settings = $this->read();

        if ($accent === null) {
            unset($settings['accent']);
        } elseif (self::isAccent($accent)) {
            $settings['accent'] = strtolower($accent);
        } else {
            throw new InvalidArgumentException('The accent color must be a hex color like #1d5fbf.');
        }

        $this->write($settings);
    }

    /** Whether there is a logo that can be shown. */
    public function hasLogo(): bool
    {
        return $this->logoContents() !== null;
    }

    /**
     * The logo PNG, or null when there is none or the file is not a PNG of a
     * sensible size.
     */
    public function logoContents(): ?string
    {
        $path = $this->logoPath();

        clearstatcache(true, $path);

        if (! is_file($path)) {
            return null;
        }

        $size = filesize($path);

        if ($size === false || $size <= strlen(self::PNG_SIGNATURE) || $size > self::MAX_LOGO_BYTES) {
            return null;
        }

        $contents = @file_get_contents($path);

        return $contents !== false && str_starts_with($contents, self::PNG_SIGNATURE) ? $contents : null;
    }

    /**
     * A short fingerprint of the logo, or null when there is none. It changes
     * whenever the logo does, so an address that carries it can be kept by the
     * browser until the logo is replaced.
     */
    public function logoVersion(): ?string
    {
        $contents = $this->logoContents();

        return $contents === null ? null : self::versionOf($contents);
    }

    /** The fingerprint of these logo bytes (see logoVersion). */
    public static function versionOf(string $logo): string
    {
        return substr(hash('sha256', $logo), 0, 12);
    }

    /** When the logo file was last written (a Unix time), or null when there is none. */
    public function logoModified(): ?int
    {
        $path = $this->logoPath();

        clearstatcache(true, $path);

        $time = is_file($path) ? @filemtime($path) : false;

        return $time === false ? null : $time;
    }

    /**
     * Keep this PNG as the logo, replacing the one that is there. The bytes
     * are expected to come from LogoImage::reencode().
     *
     * @throws InvalidArgumentException the bytes are not a PNG
     * @throws StorageException the file could not be written
     */
    public function saveLogo(string $png): void
    {
        if (! str_starts_with($png, self::PNG_SIGNATURE)) {
            throw new InvalidArgumentException('The logo must be a PNG picture.');
        }

        AtomicFile::write($this->logoPath(), $png);
    }

    /**
     * Delete the logo. Nothing happens when there is none.
     *
     * @throws StorageException the file could not be deleted
     */
    public function removeLogo(): void
    {
        $path = $this->logoPath();

        clearstatcache(true, $path);

        if (! file_exists($path)) {
            return;
        }

        if (! @unlink($path)) {
            throw new StorageException('The logo file could not be deleted. Check that this site may write to the data folder.');
        }
    }

    /**
     * Replace the settings file. With nothing left to keep, the file is deleted
     * instead of leaving an empty one behind.
     *
     * @param  array{accent?: string}  $settings
     *
     * @throws StorageException
     */
    private function write(array $settings): void
    {
        if ($settings === []) {
            clearstatcache(true, $this->path());

            if (file_exists($this->path()) && ! @unlink($this->path())) {
                throw new StorageException('The branding file could not be deleted. Check that this site may write to the data folder.');
            }

            return;
        }

        AtomicFile::write($this->path(), json_encode(
            $settings,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
        ).PHP_EOL);
    }

    private static function isAccent(string $value): bool
    {
        return preg_match('/^#[0-9a-f]{6}$/iD', $value) === 1;
    }
}
