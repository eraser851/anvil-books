<?php

namespace Anvil\Platform\Http\Controllers;

use Anvil\Core\Product;
use Anvil\Platform\DataDirectory;
use Anvil\Platform\Support\Owner;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

/**
 * Settings > About, for everyone who is signed in: the version, the license,
 * where the source code is (the license gives everyone who uses the application
 * the right to it), and the third-party notices. Only the owner is shown the two
 * folders on the computer: a path on the owner's computer is not something every
 * account needs.
 *
 * The page sends nothing anywhere. The source link is an ordinary link, opened by
 * the person, and its address comes from the product definition (product.json,
 * "source"), so no page and no class names the project's address.
 */
class AboutController
{
    /** The main parts the application is built with, and their licenses. The full list is the notices file. */
    private const MAIN_PARTS = [
        ['Laravel framework', 'MIT'],
        ['FrankenPHP', 'MIT'],
        ['Caddy', 'Apache 2.0'],
        ['PHP', 'PHP License 3.01'],
        ['Inter, Montserrat, Source Serif 4, JetBrains Mono, Atkinson Hyperlegible Next (fonts)', 'SIL Open Font License 1.1'],
    ];

    public function show(Request $request): View
    {
        $version = Product::version();
        $owner = Owner::is($request->user());
        $installDir = config('anvil.update.install_dir');

        return view('anvil-platform::settings.about', [
            'version' => $version,
            // Every version before 1.0, and every preview of a later one, is a pre-release.
            'prerelease' => $version !== null && (str_starts_with($version, '0.') || str_contains($version, '-')),
            'canUpdate' => Gate::allows('manage-updates'),
            'source' => self::sourceAddress($version),
            'sourceIsForThisVersion' => $version !== null && self::versionAddress($version) !== null,
            'owner' => $owner,
            'dataFolder' => $owner ? DataDirectory::path() : null,
            'programFolder' => $owner ? (is_string($installDir) && $installDir !== '' ? $installDir : base_path()) : null,
            'parts' => self::MAIN_PARTS,
            'hasNotices' => self::noticesFile() !== null,
            'noticesName' => Product::id().'-'.($version ?? '<version>').'-THIRD-PARTY-NOTICES.txt',
        ]);
    }

    /** The license text that comes with the application, as plain text. */
    public function license(): Response
    {
        return self::text(base_path('LICENSE'));
    }

    /** The third-party notices, as plain text, when this copy has the file. */
    public function notices(): Response
    {
        return self::text(self::noticesFile());
    }

    /** The address of this version's source, or the project's, or null when the product names none. */
    private static function sourceAddress(?string $version): ?string
    {
        $address = $version === null ? null : self::versionAddress($version);
        $address ??= config('anvil.source.url');

        return is_string($address) && $address !== '' ? $address : null;
    }

    private static function versionAddress(string $version): ?string
    {
        $pattern = config('anvil.source.version_url');

        return is_string($pattern) && str_contains($pattern, '{version}') ? str_replace('{version}', rawurlencode($version), $pattern) : null;
    }

    /** The notices file of this copy, or null when it has none. */
    private static function noticesFile(): ?string
    {
        $file = config('anvil.notices_file');
        $file = is_string($file) && $file !== '' ? $file : base_path('THIRD-PARTY-NOTICES.txt');

        return is_file($file) && is_readable($file) ? $file : null;
    }

    private static function text(?string $file): Response
    {
        $text = $file !== null && is_file($file) ? @file_get_contents($file) : false;

        if ($text === false) {
            abort(404);
        }

        return response($text, 200, [
            'Content-Type' => 'text/plain; charset=UTF-8',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
