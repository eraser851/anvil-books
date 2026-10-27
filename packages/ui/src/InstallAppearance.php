<?php

namespace Anvil\Ui;

/**
 * Where the look for everyone is kept (R4, BM7): the theme, mode and fonts the
 * owner chose in Settings › Appearance › For everyone, used on the sign-in and
 * setup pages and by anyone who has not chosen their own look in their browser.
 * The platform binds its appearance.json in the data folder here
 * (Anvil\Platform\AppearanceFile). Without a binding the install's look is the
 * environment's and the product's (config('anvil.palette'), config('anvil.theme')),
 * and the section is not offered.
 */
interface InstallAppearance
{
    /**
     * What is saved, checked field by field: palette, theme (the mode), font_heading,
     * font_body and custom (the Custom choices, when the palette is "custom"). A
     * field that is missing or not valid is left out.
     *
     * @return array{palette?: string, theme?: string, font_heading?: string, font_body?: string, custom?: array<string, string|null>}
     */
    public function read(): array;

    /**
     * Save the look for everyone, replacing what was saved.
     *
     * @param  array{palette: string, theme: string, font_heading: string, font_body: string, custom?: array<string, string|null>|null}  $look
     */
    public function save(array $look): void;
}
