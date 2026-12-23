<?php

namespace Tests\Feature;

use Anvil\Ui\CustomTheme;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\AssertsStrictMarkup;
use Tests\TestCase;

class ThemeAttributesTest extends TestCase
{
    use AssertsStrictMarkup;

    /**
     * The attributes the server puts on <html> for the given cookies.
     *
     * @param  array<string, string>  $cookies  plain cookies the page script writes
     * @return array<string, string>
     */
    private function attributes(array $cookies = [], ?CustomTheme $custom = null): array
    {
        $test = $this->withUnencryptedCookies($cookies);

        if ($custom !== null) {
            $test = $test->withCookie('anvil_custom', $custom->toJson());
        }

        $response = $test->get('/')->assertOk();

        return $this->htmlAttributes($response->getContent());
    }

    public function test_with_no_cookies_the_defaults_are_used(): void
    {
        $attributes = $this->attributes();

        $this->assertSame('light', $attributes['data-theme']);
        $this->assertSame('system', $attributes['data-theme-mode']);
        $this->assertSame('harbor', $attributes['data-palette']);
        $this->assertSame('theme', $attributes['data-font-heading']);
        $this->assertSame('inter', $attributes['data-font-body']);
    }

    public function test_the_theme_cookie_chooses_light_or_dark(): void
    {
        $dark = $this->attributes(['anvil_theme' => 'dark']);
        $light = $this->attributes(['anvil_theme' => 'light']);

        $this->assertSame(['dark', 'dark'], [$dark['data-theme'], $dark['data-theme-mode']]);
        $this->assertSame(['light', 'light'], [$light['data-theme'], $light['data-theme-mode']]);
    }

    public function test_system_is_rendered_light_and_marked_so_the_page_script_can_follow_the_device(): void
    {
        $attributes = $this->attributes(['anvil_theme' => 'system']);

        $this->assertSame('light', $attributes['data-theme']);
        $this->assertSame('system', $attributes['data-theme-mode']);
    }

    #[DataProvider('unknownThemes')]
    public function test_an_unknown_theme_value_falls_back_to_the_default(string $value): void
    {
        $attributes = $this->attributes(['anvil_theme' => $value]);

        $this->assertSame('light', $attributes['data-theme']);
        $this->assertSame('system', $attributes['data-theme-mode']);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function unknownThemes(): array
    {
        return [
            'a color' => ['purple'],
            'wrong case' => ['DARK'],
            'empty' => [''],
            'script' => ['"><script>alert(1)</script>'],
            'two values' => ['dark light'],
        ];
    }

    public function test_the_default_mode_can_be_set_in_configuration(): void
    {
        config(['anvil.theme' => 'dark']);

        $attributes = $this->attributes();

        $this->assertSame('dark', $attributes['data-theme']);
        $this->assertSame('dark', $attributes['data-theme-mode']);

        config(['anvil.theme' => 'nonsense']);

        $this->assertSame('system', $this->attributes()['data-theme-mode']);
    }

    #[DataProvider('shippedPalettes')]
    public function test_the_palette_cookie_chooses_each_of_the_twelve_themes_and_high_contrast(string $palette): void
    {
        $this->assertSame($palette, $this->attributes(['anvil_palette' => $palette])['data-palette']);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function shippedPalettes(): array
    {
        return array_combine(
            ['harbor', 'fern', 'clay', 'glacier', 'orchid', 'volt', 'saffron', 'lagoon', 'claret', 'pewter', 'lichen', 'linen', 'contrast'],
            array_map(static fn (string $key): array => [$key], ['harbor', 'fern', 'clay', 'glacier', 'orchid', 'volt', 'saffron', 'lagoon', 'claret', 'pewter', 'lichen', 'linen', 'contrast']),
        );
    }

    #[DataProvider('unknownPalettes')]
    public function test_an_unknown_palette_value_falls_back_to_the_default(string $value): void
    {
        $this->assertSame('harbor', $this->attributes(['anvil_palette' => $value])['data-palette']);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function unknownPalettes(): array
    {
        return [
            'not a palette' => ['neon'],
            'wrong case' => ['Harbor'],
            'empty' => [''],
            'injection' => ['harbor"><script>alert(1)</script>'],
            'path' => ['../../etc/passwd'],
        ];
    }

    public function test_the_fallback_palette_is_the_configured_default(): void
    {
        config(['anvil.palette' => 'lagoon']);

        $this->assertSame('lagoon', $this->attributes()['data-palette']);
        $this->assertSame('lagoon', $this->attributes(['anvil_palette' => 'neon'])['data-palette']);
        $this->assertSame('fern', $this->attributes(['anvil_palette' => 'fern'])['data-palette']);
    }

    public function test_the_custom_palette_needs_saved_choices_or_it_falls_back(): void
    {
        $html = $this->withUnencryptedCookies(['anvil_palette' => 'custom'])->get('/')->assertOk()->getContent();

        $this->assertSame('harbor', $this->htmlAttributes($html)['data-palette']);
        $this->assertStringNotContainsString('/appearance/custom.css', $html);
    }

    public function test_a_broken_custom_cookie_counts_as_no_custom_theme(): void
    {
        $html = $this->withUnencryptedCookies(['anvil_palette' => 'custom'])
            ->withCookie('anvil_custom', '{"accent":"red"}')
            ->get('/')
            ->assertOk()
            ->getContent();

        $this->assertSame('harbor', $this->htmlAttributes($html)['data-palette']);
    }

    public function test_the_custom_palette_links_its_stylesheet_with_the_hash_of_the_choices(): void
    {
        $custom = CustomTheme::make('#c0392b', null, 'warm', 'inter', 'soft');

        $html = $this->withUnencryptedCookies(['anvil_palette' => 'custom'])
            ->withCookie('anvil_custom', $custom->toJson())
            ->get('/')
            ->assertOk()
            ->getContent();

        $this->assertSame('custom', $this->htmlAttributes($html)['data-palette']);
        $this->assertStringContainsString('href="'.url('/appearance/custom.css').'?v='.$custom->hash().'"', $html);
        $this->assertStringContainsString('<option value="custom"', $html);
    }

    public function test_another_palette_does_not_link_the_custom_stylesheet_but_can_still_switch_to_it(): void
    {
        $custom = CustomTheme::make('#c0392b');

        $html = $this->withUnencryptedCookies(['anvil_palette' => 'fern'])
            ->withCookie('anvil_custom', $custom->toJson())
            ->get('/')
            ->assertOk()
            ->getContent();

        $this->assertSame('fern', $this->htmlAttributes($html)['data-palette']);
        $this->assertStringNotContainsString('rel="stylesheet" href="'.url('/appearance/custom.css'), $html);
        // The palette menu offers Custom, and carries the address the page script loads on demand.
        $this->assertStringContainsString('data-href="'.url('/appearance/custom.css').'?v='.$custom->hash().'"', $html);
    }

    public function test_the_palette_menu_does_not_offer_custom_until_choices_are_saved(): void
    {
        $html = $this->get('/')->assertOk()->getContent();

        $this->assertStringNotContainsString('<option value="custom"', $html);
    }

    public function test_the_font_cookies_choose_the_fonts(): void
    {
        $attributes = $this->attributes(['anvil_font_heading' => 'jetbrains-mono', 'anvil_font_body' => 'atkinson']);

        $this->assertSame('jetbrains-mono', $attributes['data-font-heading']);
        $this->assertSame('atkinson', $attributes['data-font-body']);
    }

    #[DataProvider('everyFont')]
    public function test_every_listed_font_can_be_chosen(string $heading, string $body): void
    {
        $attributes = $this->attributes(['anvil_font_heading' => $heading, 'anvil_font_body' => $body]);

        $this->assertSame($heading, $attributes['data-font-heading']);
        $this->assertSame($body, $attributes['data-font-body']);
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function everyFont(): array
    {
        return [
            'theme + inter' => ['theme', 'inter'],
            'inter + source serif' => ['inter', 'source-serif-4'],
            'montserrat + system' => ['montserrat', 'system'],
            'source serif + atkinson' => ['source-serif-4', 'atkinson'],
            'jetbrains mono + inter' => ['jetbrains-mono', 'inter'],
        ];
    }

    #[DataProvider('unknownFonts')]
    public function test_unknown_font_values_fall_back_to_the_defaults(string $value): void
    {
        $attributes = $this->attributes(['anvil_font_heading' => $value, 'anvil_font_body' => $value]);

        $this->assertSame('theme', $attributes['data-font-heading']);
        $this->assertSame('inter', $attributes['data-font-body']);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function unknownFonts(): array
    {
        return [
            'a name' => ['comic-sans'],
            'a font that is not offered for this setting' => ['theme-body'],
            'wrong case' => ['Inter'],
            'empty' => [''],
            'injection' => ['inter" onload="alert(1)'],
        ];
    }

    public function test_jetbrains_mono_is_offered_for_headings_only(): void
    {
        // It is not a body font: asking for it as one gives the default.
        $this->assertSame('inter', $this->attributes(['anvil_font_body' => 'jetbrains-mono'])['data-font-body']);
        // And montserrat is not a body font either.
        $this->assertSame('inter', $this->attributes(['anvil_font_body' => 'montserrat'])['data-font-body']);
    }

    public function test_the_theme_palette_and_font_attributes_are_independent(): void
    {
        $attributes = $this->attributes([
            'anvil_theme' => 'dark',
            'anvil_palette' => 'volt',
            'anvil_font_heading' => 'montserrat',
            'anvil_font_body' => 'system',
        ]);

        $this->assertSame('dark', $attributes['data-theme']);
        $this->assertSame('volt', $attributes['data-palette']);
        $this->assertSame('montserrat', $attributes['data-font-heading']);
        $this->assertSame('system', $attributes['data-font-body']);
    }

    public function test_the_page_head_loads_the_mode_script_before_the_stylesheet_and_has_no_inline_code(): void
    {
        $html = $this->get('/')->assertOk()->getContent();

        $this->assertStrictMarkup($html, 'home');
        $this->assertStringContainsString('<script src=', $html);
        // theme-init.js is a plain script in the head, so the mode is right before first paint.
        $this->assertDoesNotMatchRegularExpression('/<script[^>]*type="module"[^>]*theme-init/', $html);
    }
}
