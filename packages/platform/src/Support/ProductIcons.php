<?php

namespace Anvil\Platform\Support;

use Anvil\Core\Product;

/**
 * The product's icons (R2, R3): the folder product.json names (icons.folder),
 * whose files ProductDefinition has checked, served by IconsController at
 * /favicon.ico, /icons/<file> and /manifest.webmanifest, and shown on the pages:
 * the small icon in the sidebar, the mark on sign-in, setup and the error pages,
 * the tiled icon on dark pages and in the sign-in panel. A product without icons
 * has none of these, and its pages show the name on its own.
 */
final class ProductIcons
{
    /** Whether the product has icons. */
    public static function exist(): bool
    {
        return self::folder() !== null;
    }

    /** The icons folder, as a path on this computer, or null when the product has none. */
    public static function folder(): ?string
    {
        $folder = config('anvil.icons.folder');

        return is_string($folder) && $folder !== '' ? base_path($folder) : null;
    }

    /**
     * The files the folder holds, by name.
     *
     * @return list<string>
     */
    public static function files(): array
    {
        $files = config('anvil.icons.files');

        return self::exist() && is_array($files) ? array_values(array_filter($files, 'is_string')) : [];
    }

    /** The tile color, as #rrggbb. */
    public static function tile(): string
    {
        $tile = config('anvil.icons.tile');

        return is_string($tile) && preg_match('/^#[0-9a-f]{6}$/D', $tile) === 1 ? $tile : '#ffffff';
    }

    /** The path of one of the files, or null when it is not one of them or is not there. */
    public static function path(string $file): ?string
    {
        if (! in_array($file, self::files(), true)) {
            return null;
        }

        $path = self::folder().DIRECTORY_SEPARATOR.$file;

        return is_file($path) ? $path : null;
    }

    /** The address of one of the files on this site, or null. */
    public static function url(string $file): ?string
    {
        return in_array($file, self::files(), true) ? route('icons.show', ['file' => $file], absolute: false) : null;
    }

    /** The sidebar's small icon (16 to 32 px), or null. */
    public static function small(): ?string
    {
        return self::url(Product::id().'-small.svg');
    }

    /**
     * The mark beside the name on light pages, and the tiled icon on dark ones, or null.
     *
     * @return array{mark: string, tile: string}|null
     */
    public static function mark(): ?array
    {
        $mark = self::url(Product::id().'-mark.svg');
        $tile = self::url(Product::id().'.svg');

        return $mark !== null && $tile !== null ? ['mark' => $mark, 'tile' => $tile] : null;
    }

    /**
     * The <link> elements every page carries: the favicon, the SVG icon, Apple's
     * home-screen icon and the web manifest.
     *
     * @return list<array<string, string>>
     */
    public static function headLinks(): array
    {
        if (! self::exist()) {
            return [];
        }

        $id = Product::id();
        $links = [];

        if (in_array('favicon.ico', self::files(), true)) {
            $links[] = ['rel' => 'icon', 'href' => route('icons.favicon', absolute: false), 'sizes' => '32x32'];
        }

        if (self::url($id.'.svg') !== null) {
            $links[] = ['rel' => 'icon', 'href' => self::url($id.'.svg'), 'type' => 'image/svg+xml'];
        }

        if (self::url($id.'-180.png') !== null) {
            $links[] = ['rel' => 'apple-touch-icon', 'href' => self::url($id.'-180.png')];
        }

        $links[] = ['rel' => 'manifest', 'href' => route('icons.manifest', absolute: false)];

        return $links;
    }

    /**
     * The web manifest: the name, the icons and the tile color, from product.json.
     * Edge's and Chromium's app windows and the taskbar take their icon from it.
     *
     * @return array<string, mixed>
     */
    public static function manifest(): array
    {
        $id = Product::id();
        $icons = [];

        foreach ([192, 512] as $size) {
            $url = self::url("{$id}-{$size}.png");

            if ($url !== null) {
                $icons[] = ['src' => $url, 'sizes' => "{$size}x{$size}", 'type' => 'image/png'];
            }
        }

        if (self::url($id.'.svg') !== null) {
            $icons[] = ['src' => self::url($id.'.svg'), 'sizes' => 'any', 'type' => 'image/svg+xml'];
        }

        return [
            'name' => Product::name(),
            'short_name' => Product::name(),
            'description' => (string) config('anvil.summary'),
            'start_url' => '/',
            'scope' => '/',
            'display' => 'standalone',
            'background_color' => self::tile(),
            'theme_color' => self::tile(),
            'icons' => $icons,
        ];
    }
}
