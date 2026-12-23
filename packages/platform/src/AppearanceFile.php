<?php

namespace Anvil\Platform;

use Anvil\Ui\Appearance;
use Anvil\Ui\CustomTheme;
use Anvil\Ui\Fonts;
use Anvil\Ui\InstallAppearance;
use Anvil\Ui\Palettes;
use InvalidArgumentException;
use JsonException;

/**
 * The look for everyone (R4), kept in the data folder as appearance.json, beside
 * branding.json, never in the repository. The owner sets it in Settings ›
 * Appearance › For everyone; it wins over ANVIL_PALETTE and ANVIL_THEME, which win
 * over product.json (see Anvil\Ui\EveryoneLook).
 *
 *     palette       a shipped palette (the twelve, contrast, terminal, hearth), "custom"
 *                   or "omarchy"
 *     theme         light, dark or system
 *     font_heading  a key of Fonts::HEADINGS
 *     font_body     a key of Fonts::BODIES
 *     custom        the Custom choices (accent, sidebar, tone, heading, corners) when
 *                   the palette is "custom": a copy of the owner's own at the time
 *
 * Reading never fails: a missing, damaged or oversized file, or a field that is
 * not valid, reads as "not set". A field the class does not know is ignored and
 * dropped the next time the file is written. Writes are atomic, and the file is
 * private to its owner (mode 0600, where the platform supports it).
 */
final class AppearanceFile implements InstallAppearance
{
    public const FILE = 'appearance.json';

    /** The settings file is a few short fields. A larger one is not ours. */
    private const MAX_BYTES = 4096;

    /** Where the file is (or will be). */
    public function path(): string
    {
        return DataDirectory::path(self::FILE);
    }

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

        return is_array($data) ? self::clean($data) : [];
    }

    /**
     * @throws InvalidArgumentException a field is not valid
     * @throws StorageException the file could not be written
     */
    public function save(array $look): void
    {
        $clean = self::clean($look);

        foreach (['palette', 'theme', 'font_heading', 'font_body'] as $field) {
            if (! isset($clean[$field])) {
                throw new InvalidArgumentException("The look for everyone needs a valid {$field}.");
            }
        }

        if ($clean['palette'] === Palettes::CUSTOM && ! isset($clean['custom'])) {
            throw new InvalidArgumentException('A Custom look for everyone needs its colors.');
        }

        AtomicFile::write($this->path(), json_encode($clean, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR).PHP_EOL);
    }

    /**
     * The valid fields of $data.
     *
     * @param  array<mixed>  $data
     * @return array{palette?: string, theme?: string, font_heading?: string, font_body?: string, custom?: array<string, string|null>}
     */
    private static function clean(array $data): array
    {
        $clean = [];

        $custom = is_array($data['custom'] ?? null) ? CustomTheme::fromArray($data['custom']) : null;
        $palette = $data['palette'] ?? null;

        if (is_string($palette) && (Palettes::has($palette) || $palette === Palettes::OMARCHY || ($palette === Palettes::CUSTOM && $custom !== null))) {
            $clean['palette'] = $palette;
        }

        $theme = $data['theme'] ?? null;

        if (is_string($theme) && in_array($theme, Appearance::MODES, true)) {
            $clean['theme'] = $theme;
        }

        $heading = $data['font_heading'] ?? null;

        if (is_string($heading) && isset(Fonts::HEADINGS[$heading])) {
            $clean['font_heading'] = $heading;
        }

        $body = $data['font_body'] ?? null;

        if (is_string($body) && isset(Fonts::BODIES[$body])) {
            $clean['font_body'] = $body;
        }

        if ($custom !== null && ($clean['palette'] ?? null) === Palettes::CUSTOM) {
            $clean['custom'] = $custom->toArray();
        }

        return $clean;
    }
}
