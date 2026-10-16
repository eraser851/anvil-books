<?php

namespace App\Support;

use Anvil\Ui\Appearance;
use Illuminate\Http\Request;

/**
 * Reads the look of the page out of a request's cookies, once per request.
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
        );

        $request->attributes->set(self::ATTRIBUTE, $appearance);

        return $appearance;
    }
}
