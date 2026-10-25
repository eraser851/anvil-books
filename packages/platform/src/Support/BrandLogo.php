<?php

namespace Anvil\Platform\Support;

use Anvil\Platform\Branding;
use Anvil\Platform\InstallState;

/**
 * Which logo the pages show, and where it comes from. Two places can give one,
 * and the first that exists wins:
 *
 *  1. The logo uploaded in Settings > Branding, kept in the data folder and
 *     served by the /branding/logo route. A person's own choice made in the
 *     app is more specific than a setting in the environment, so it wins.
 *  2. The path in config('anvil.logo') (ANVIL_LOGO), a file inside `public/`
 *     that the web server hands out itself. Removing the uploaded logo brings
 *     it back.
 *
 * With neither, the pages show the product name on its own.
 *
 * The uploaded logo is only used once setup has finished, because the route
 * that serves it sends everyone to setup before then.
 */
final class BrandLogo
{
    /** The address to show: the uploaded logo, else the configured one, else null. */
    public static function url(): ?string
    {
        return self::uploadedUrl() ?? self::configuredUrl();
    }

    /**
     * The address of the uploaded logo, or null when there is none. It is a path
     * on this site, so it works whatever host name the site is reached by. It
     * carries a fingerprint of the logo (?v=...), so the browser keeps a copy
     * until the logo is replaced.
     */
    public static function uploadedUrl(): ?string
    {
        if (! app(InstallState::class)->isInstalled()) {
            return null;
        }

        $version = app(Branding::class)->logoVersion();

        return $version === null ? null : route('branding.logo', ['v' => $version], absolute: false);
    }

    /**
     * The address of the logo named by config('anvil.logo'), or null when there
     * is none. Only a path on this site counts: remote images are not allowed.
     */
    public static function configuredUrl(): ?string
    {
        $logo = config('anvil.logo');

        if (! is_string($logo) || $logo === '' || preg_match('~^([a-z][a-z0-9+.-]*:|//)~i', $logo) === 1) {
            return null;
        }

        return asset($logo);
    }
}
