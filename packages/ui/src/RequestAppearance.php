<?php

namespace Anvil\Ui;

use Illuminate\Http\Request;

/**
 * Reads the look of the page out of a request's cookies, once per request, and
 * adds the accent color the install chose (the default a person's first Custom
 * theme starts from), when something tells it one (see InstallAccent: the
 * platform's Settings > Branding).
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

        $appearance = Appearance::resolve(
            $request->cookie(Appearance::THEME_COOKIE),
            $request->cookie(Appearance::PALETTE_COOKIE),
            $request->cookie(Appearance::CUSTOM_COOKIE),
            $request->cookie(Appearance::FONT_HEADING_COOKIE),
            $request->cookie(Appearance::FONT_BODY_COOKIE),
            app()->bound(InstallAccent::class) ? app(InstallAccent::class)->accent() : null,
        );

        $request->attributes->set(self::ATTRIBUTE, $appearance);

        return $appearance;
    }
}
