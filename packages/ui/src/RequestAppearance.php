<?php

namespace Anvil\Ui;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Cookie\CookieValuePrefix;
use Illuminate\Http\Request;
use Throwable;

/**
 * Reads the look of the page out of a request's cookies, once per request, and
 * adds what the install gives: the look for everyone (see EveryoneLook), the
 * accent color the install chose (the default a person's first Custom theme
 * starts from, see InstallAccent: the platform's Settings > Branding), and the
 * Omarchy theme when the page follows it.
 */
final class RequestAppearance
{
    private const ATTRIBUTE = 'anvil.appearance';

    public static function from(Request $request): Appearance
    {
        $cached = $request->attributes->get(self::ATTRIBUTE);

        if ($cached instanceof Appearance) {
            return $cached;
        }

        $everyone = EveryoneLook::current();
        $palette = $request->cookie(Appearance::PALETTE_COOKIE);

        // The Omarchy theme is read only when the page may follow it.
        $omarchy = ($palette === Palettes::OMARCHY || (! is_string($palette) || ! Palettes::has($palette)) && $everyone->palette === Palettes::OMARCHY)
            ? Omarchy::current()
            : null;

        $appearance = Appearance::resolve(
            $request->cookie(Appearance::THEME_COOKIE),
            $palette,
            self::customCookie($request),
            $request->cookie(Appearance::FONT_HEADING_COOKIE),
            $request->cookie(Appearance::FONT_BODY_COOKIE),
            app()->bound(InstallAccent::class) ? app(InstallAccent::class)->accent() : null,
            $everyone,
            $omarchy,
        );

        $request->attributes->set(self::ATTRIBUTE, $appearance);

        return $appearance;
    }

    /**
     * The custom theme cookie as text. The cookie middleware has decrypted it on an
     * ordinary page. A page answered before that middleware runs (the maintenance
     * page, which the framework sends before the web middleware) still has it
     * encrypted, so it is decrypted here the same way, and the page keeps the
     * person's Custom theme.
     */
    private static function customCookie(Request $request): mixed
    {
        $value = $request->cookie(Appearance::CUSTOM_COOKIE);

        if (! is_string($value) || $value === '' || CustomTheme::fromJson($value) !== null) {
            return $value;
        }

        try {
            $encrypter = app('encrypter');
            $plain = $encrypter->decrypt($value, false);

            if (! is_string($plain)) {
                return null;
            }

            return CookieValuePrefix::validate(Appearance::CUSTOM_COOKIE, $plain, $encrypter->getAllKeys());
        } catch (DecryptException) {
            return null;
        } catch (Throwable) {
            return null;
        }
    }
}
