<?php

namespace Anvil\Platform\Http\Controllers;

use Anvil\Platform\Support\ProductIcons;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * The product's icons and its web manifest (see ProductIcons). No session, no
 * sign-in: the sign-in and setup pages and the browser itself ask for them, before
 * setup too (InstallGuard lets them through) and during maintenance.
 */
class IconsController
{
    /** One of the icon files, by name. Anything else is a 404. */
    public function show(string $file): BinaryFileResponse
    {
        $path = ProductIcons::path($file);

        if ($path === null) {
            abort(404);
        }

        return $this->file($path, match (pathinfo($file, PATHINFO_EXTENSION)) {
            'svg' => 'image/svg+xml',
            'png' => 'image/png',
            default => 'image/x-icon',
        });
    }

    /** /favicon.ico: the lighter icon (16, 32 and 48 px). */
    public function favicon(): BinaryFileResponse
    {
        return $this->show('favicon.ico');
    }

    /** /manifest.webmanifest, from product.json. */
    public function manifest(): JsonResponse
    {
        if (! ProductIcons::exist()) {
            abort(404);
        }

        return response()->json(ProductIcons::manifest(), 200, [
            'Content-Type' => 'application/manifest+json',
            'Cache-Control' => 'public, max-age=86400',
        ], JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    }

    private function file(string $path, string $type): BinaryFileResponse
    {
        $response = response()->file($path, [
            'Content-Type' => $type,
            'Cache-Control' => 'public, max-age=86400',
        ]);

        $response->setEtag(substr(sha1_file($path) ?: '', 0, 16));

        return $response;
    }
}
