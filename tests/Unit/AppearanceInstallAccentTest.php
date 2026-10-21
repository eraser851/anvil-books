<?php

namespace Tests\Unit;

use Anvil\Ui\Appearance;
use Tests\TestCase;

/**
 * The color a first custom theme starts from: the install's accent from
 * Settings > Branding when there is one, else the default from config.
 */
class AppearanceInstallAccentTest extends TestCase
{
    public function test_without_a_branding_accent_the_seed_is_the_configured_default(): void
    {
        config(['anvil.accent' => '#7a39b2']);

        $this->assertSame('#7a39b2', Appearance::seedCustom()->accent);
        $this->assertSame('#7a39b2', Appearance::resolve(null, null, null)->formCustom()->accent);
    }

    public function test_the_branding_accent_wins_over_the_configured_default(): void
    {
        config(['anvil.accent' => '#7a39b2']);

        $this->assertSame('#c0392b', Appearance::seedCustom('#c0392b')->accent);
        $this->assertSame('#c0392b', Appearance::resolve(null, null, null, null, null, '#c0392b')->formCustom()->accent);
    }

    public function test_the_branding_accent_is_normalized(): void
    {
        $this->assertSame('#aabbcc', Appearance::resolve(null, null, null, null, null, '#ABC')->installAccent);
    }

    public function test_a_branding_accent_that_is_not_a_hex_color_is_ignored(): void
    {
        config(['anvil.accent' => '#7a39b2']);

        foreach (['red', '', '#12', 5, ['#ffffff'], null] as $notAccent) {
            $appearance = Appearance::resolve(null, null, null, null, null, $notAccent);

            $this->assertNull($appearance->installAccent);
            $this->assertSame('#7a39b2', $appearance->formCustom()->accent);
        }
    }

    public function test_saved_custom_choices_still_win_over_both(): void
    {
        $custom = '{"accent":"#2b6644","sidebar":null,"tone":"warm","heading":"inter","corners":"soft"}';

        $appearance = Appearance::resolve(null, 'custom', $custom, null, null, '#c0392b');

        $this->assertSame('#2b6644', $appearance->formCustom()->accent);
    }

    public function test_with_nothing_valid_anywhere_the_seed_is_the_built_in_blue(): void
    {
        config(['anvil.accent' => 'not a color']);

        $this->assertSame('#1d5fbf', Appearance::seedCustom()->accent);
        $this->assertSame('#1d5fbf', Appearance::seedCustom('also not a color')->accent);
    }
}
