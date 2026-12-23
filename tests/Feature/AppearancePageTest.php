<?php

namespace Tests\Feature;

use Anvil\Ui\CustomTheme;
use Anvil\Ui\Palettes;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\AssertsStrictMarkup;
use Tests\TestCase;

class AppearancePageTest extends TestCase
{
    use AssertsStrictMarkup;

    /**
     * A complete, valid submission for the custom theme.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function customInput(array $overrides = []): array
    {
        return array_merge([
            'theme' => 'dark',
            'palette' => 'custom',
            'accent' => '#c0392b',
            'sidebar' => '#223344',
            'tone' => 'warm',
            'heading' => 'source-serif-4',
            'corners' => 'round',
            'font_heading' => 'theme',
            'font_body' => 'inter',
        ], $overrides);
    }

    /**
     * The plain (unencrypted) cookies a response set, as name => value.
     *
     * @return array<string, string>
     */
    private function plainCookies(TestResponse $response): array
    {
        $cookies = [];

        foreach (['anvil_theme', 'anvil_palette', 'anvil_font_heading', 'anvil_font_body'] as $name) {
            $cookie = $response->getCookie($name, false);

            if ($cookie !== null) {
                $cookies[$name] = $cookie->getValue();
            }
        }

        return $cookies;
    }

    public function test_the_page_lists_the_twelve_themes_high_contrast_and_custom(): void
    {
        $response = $this->get('/settings/appearance')->assertOk();

        foreach (['Harbor', 'Fern', 'Clay', 'Glacier', 'Orchid', 'Volt', 'Saffron', 'Lagoon', 'Claret', 'Pewter', 'Lichen', 'Linen', 'High contrast', 'Custom'] as $name) {
            $response->assertSee($name);
        }

        foreach (['harbor', 'fern', 'clay', 'glacier', 'orchid', 'volt', 'saffron', 'lagoon', 'claret', 'pewter', 'lichen', 'linen', 'contrast', 'custom'] as $key) {
            $response->assertSee('name="palette" value="'.$key.'"', false);
        }

        // "Start from" offers each of the twelve, and the line about each theme is on its card.
        foreach (['harbor', 'fern', 'clay', 'glacier', 'orchid', 'volt', 'saffron', 'lagoon', 'claret', 'pewter', 'lichen', 'linen'] as $key) {
            $response->assertSee('<option value="'.$key.'">'.Palettes::label($key).'</option>', false);
            $this->assertNotSame('', Palettes::description($key), $key);
            $response->assertSee(Palettes::description($key));
        }
    }

    public function test_the_page_has_the_custom_controls(): void
    {
        $response = $this->get('/settings/appearance')->assertOk();

        $response->assertSee('type="color"', false);
        $response->assertSee('name="accent"', false);
        $response->assertSee('name="sidebar"', false);
        $response->assertSee('name="tone"', false);
        $response->assertSee('name="heading"', false);
        $response->assertSee('name="corners"', false);
        $response->assertSee('Start from');
        $response->assertSee('data-preview-mode="light"', false);
        $response->assertSee('data-preview-mode="dark"', false);
        $response->assertSee('data-preview-url="'.url('/settings/appearance/preview').'"', false);
    }

    public function test_the_page_has_the_fonts_group_with_every_choice(): void
    {
        $response = $this->get('/settings/appearance')->assertOk();

        $response->assertSee('name="font_heading"', false);
        $response->assertSee('name="font_body"', false);

        foreach (['The theme&#039;s own font', 'Inter', 'Montserrat', 'Source Serif 4', 'JetBrains Mono', 'System font', 'Atkinson Hyperlegible'] as $name) {
            $response->assertSee($name, false);
        }
    }

    public function test_the_first_custom_theme_starts_from_the_install_accent(): void
    {
        config(['anvil.accent' => '#7a39b2']);

        $this->get('/settings/appearance')
            ->assertOk()
            ->assertSee('id="accent" name="accent" value="#7a39b2"', false);
    }

    public function test_the_page_shows_the_saved_choices(): void
    {
        $custom = CustomTheme::make('#c0392b', '#223344', 'warm', 'source-serif-4', 'round');

        $html = $this->withCookie('anvil_custom', $custom->toJson())
            ->withUnencryptedCookies(['anvil_palette' => 'custom', 'anvil_theme' => 'dark', 'anvil_font_body' => 'atkinson', 'anvil_font_heading' => 'montserrat'])
            ->get('/settings/appearance')
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('id="accent" name="accent" value="#c0392b"', $html);
        $this->assertStringContainsString('id="sidebar" name="sidebar" value="#223344"', $html);
        $this->assertMatchesRegularExpression('/name="palette" value="custom" id="palette-custom" class="visually-hidden"[^>]*\schecked>/', $html);
        $this->assertMatchesRegularExpression('/name="theme" value="dark" id="theme-dark"[^>]*\schecked>/', $html);
        $this->assertMatchesRegularExpression('/<option value="atkinson"\s+selected>/', $html);
        $this->assertMatchesRegularExpression('/<option value="montserrat"\s+selected>/', $html);
        // The preview starts from the derived colors, so it is right before any script runs.
        $this->assertStringContainsString('data-initial="', $html);
    }

    public function test_saving_a_theme_sets_the_cookies(): void
    {
        $response = $this->post('/settings/appearance', [
            'theme' => 'dark',
            'palette' => 'fern',
            'font_heading' => 'montserrat',
            'font_body' => 'source-serif-4',
        ]);

        $response->assertRedirect('/settings/appearance');
        $response->assertSessionHas('status', 'Appearance saved.');
        $response->assertCookie('anvil_theme', 'dark', false);
        $response->assertCookie('anvil_palette', 'fern', false);
        $response->assertCookie('anvil_font_heading', 'montserrat', false);
        $response->assertCookie('anvil_font_body', 'source-serif-4', false);
        $response->assertCookieMissing('anvil_custom');
    }

    public function test_the_choices_apply_on_the_next_page(): void
    {
        $saved = $this->post('/settings/appearance', [
            'theme' => 'dark',
            'palette' => 'orchid',
            'font_heading' => 'jetbrains-mono',
            'font_body' => 'system',
        ]);

        // A browser sends back the cookies it was given. The test client does not, so pass them on.
        $attributes = $this->htmlAttributes(
            $this->withUnencryptedCookies($this->plainCookies($saved))->get('/')->assertOk()->getContent(),
        );

        $this->assertSame('dark', $attributes['data-theme']);
        $this->assertSame('orchid', $attributes['data-palette']);
        $this->assertSame('jetbrains-mono', $attributes['data-font-heading']);
        $this->assertSame('system', $attributes['data-font-body']);
    }

    public function test_the_settings_page_confirms_the_save(): void
    {
        $this->followingRedirects()
            ->post('/settings/appearance', ['theme' => 'light', 'palette' => 'clay', 'font_heading' => 'theme', 'font_body' => 'inter'])
            ->assertOk()
            ->assertSee('Appearance saved.');
    }

    public function test_saving_the_custom_theme_stores_the_choices_in_an_encrypted_cookie_and_sets_the_palette(): void
    {
        $response = $this->post('/settings/appearance', $this->customInput());

        $response->assertRedirect('/settings/appearance');
        $response->assertCookie('anvil_palette', 'custom', false);

        $expected = CustomTheme::make('#c0392b', '#223344', 'warm', 'source-serif-4', 'round');

        $response->assertCookie('anvil_custom', $expected->toJson());

        // Encrypted: the raw cookie value is not the JSON.
        $raw = $response->getCookie('anvil_custom', false);
        $this->assertNotNull($raw);
        $this->assertStringNotContainsString('c0392b', $raw->getValue());
        $this->assertTrue($raw->isHttpOnly());
        $this->assertSame('lax', $raw->getSameSite());
    }

    public function test_the_theme_and_palette_cookies_can_be_read_by_the_page_script(): void
    {
        $response = $this->post('/settings/appearance', $this->customInput());

        foreach (['anvil_theme', 'anvil_palette', 'anvil_font_heading', 'anvil_font_body'] as $name) {
            $cookie = $response->getCookie($name, false);

            $this->assertNotNull($cookie, $name);
            $this->assertFalse($cookie->isHttpOnly(), "{$name} must be readable by the page script");
            $this->assertSame('/', $cookie->getPath());
        }
    }

    public function test_saving_the_custom_theme_normalizes_the_colors(): void
    {
        $response = $this->post('/settings/appearance', $this->customInput(['accent' => '#ABC', 'sidebar' => '']));

        $response->assertCookie('anvil_custom', CustomTheme::make('#aabbcc', null, 'warm', 'source-serif-4', 'round')->toJson());
    }

    public function test_saving_the_custom_theme_then_loading_a_page_uses_it(): void
    {
        $saved = $this->post('/settings/appearance', $this->customInput());

        $html = $this->withUnencryptedCookies($this->plainCookies($saved))
            ->withCookie('anvil_custom', $saved->getCookie('anvil_custom')->getValue())
            ->get('/')
            ->assertOk()
            ->getContent();

        $hash = CustomTheme::make('#c0392b', '#223344', 'warm', 'source-serif-4', 'round')->hash();

        $this->assertSame('custom', $this->htmlAttributes($html)['data-palette']);
        $this->assertSame('dark', $this->htmlAttributes($html)['data-theme']);
        $this->assertStringContainsString('/appearance/custom.css?v='.$hash, $html);
    }

    public function test_choosing_another_theme_keeps_the_saved_custom_choices(): void
    {
        $custom = CustomTheme::make('#c0392b');

        $response = $this->withCookie('anvil_custom', $custom->toJson())->post('/settings/appearance', [
            'theme' => 'light',
            'palette' => 'harbor',
            'font_heading' => 'theme',
            'font_body' => 'inter',
            // Fields from the hidden custom section are sent too. They are ignored.
            'accent' => 'not a color',
        ]);

        $response->assertSessionHasNoErrors();
        $response->assertCookie('anvil_palette', 'harbor', false);
        $response->assertCookieMissing('anvil_custom');
    }

    #[DataProvider('invalidCustomInput')]
    public function test_the_custom_theme_is_validated(array $overrides, string $field): void
    {
        $response = $this->post('/settings/appearance', $this->customInput($overrides));

        $response->assertSessionHasErrors($field);
        $response->assertCookieMissing('anvil_palette');
        $response->assertCookieMissing('anvil_custom');
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: string}>
     */
    public static function invalidCustomInput(): array
    {
        return [
            'accent missing' => [['accent' => ''], 'accent'],
            'accent is a name' => [['accent' => 'red'], 'accent'],
            'accent has too few digits' => [['accent' => '#12'], 'accent'],
            'accent has too many digits' => [['accent' => '#1234567'], 'accent'],
            'accent is not hex' => [['accent' => '#gggggg'], 'accent'],
            'accent is an array' => [['accent' => ['#ffffff']], 'accent'],
            'accent is a css function' => [['accent' => 'rgb(0,0,0)'], 'accent'],
            'accent tries to break out of the stylesheet' => [['accent' => '#fff;}body{display:none'], 'accent'],
            'sidebar is a name' => [['sidebar' => 'navy'], 'sidebar'],
            'sidebar is not hex' => [['sidebar' => '#zzzzzz'], 'sidebar'],
            'tone is unknown' => [['tone' => 'hot'], 'tone'],
            'tone is missing' => [['tone' => ''], 'tone'],
            'heading font is unknown' => [['heading' => 'comic-sans'], 'heading'],
            'heading font is the theme marker, which a custom theme cannot use' => [['heading' => 'theme'], 'heading'],
            'corners are unknown' => [['corners' => 'pointy'], 'corners'],
        ];
    }

    #[DataProvider('invalidChoices')]
    public function test_the_mode_theme_and_fonts_are_validated(array $overrides, string $field): void
    {
        $input = array_merge(['theme' => 'dark', 'palette' => 'fern', 'font_heading' => 'theme', 'font_body' => 'inter'], $overrides);

        $response = $this->post('/settings/appearance', $input);

        $response->assertSessionHasErrors($field);
        $response->assertCookieMissing('anvil_theme');
        $response->assertCookieMissing('anvil_palette');
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: string}>
     */
    public static function invalidChoices(): array
    {
        return [
            'mode is unknown' => [['theme' => 'purple'], 'theme'],
            'mode is missing' => [['theme' => ''], 'theme'],
            'palette is unknown' => [['palette' => 'neon'], 'palette'],
            'palette is missing' => [['palette' => ''], 'palette'],
            'heading font is unknown' => [['font_heading' => 'comic-sans'], 'font_heading'],
            'a heading-only font is not a body font' => [['font_body' => 'jetbrains-mono'], 'font_body'],
            'body font is unknown' => [['font_body' => 'papyrus'], 'font_body'],
            'body font is missing' => [['font_body' => ''], 'font_body'],
        ];
    }

    /**
     * What the page script needs to keep the form in step with the page (its own
     * behaviour is in tests/browser/behaviours.cjs).
     */
    public function test_the_custom_card_names_the_theme_the_page_goes_to_after_a_one_mode_theme(): void
    {
        // With no Custom theme saved: a theme with both modes (here the product's default).
        $html = $this->withUnencryptedCookies(['anvil_palette' => 'terminal'])->get('/settings/appearance')->assertOk()->getContent();

        $this->assertMatchesRegularExpression('/id="palette-custom"[^>]*\sdata-page-palette="harbor"/', $html);
        $this->assertDoesNotMatchRegularExpression('/id="palette-custom"[^>]*data-page-href=/', $html);
        $this->assertSame(1, substr_count($html, 'data-page-palette='), 'only the Custom card names one');
        $this->assertStringNotContainsString('data-keep-choices', $html);

        // With one saved: the person's own Custom colors, and their stylesheet.
        $saved = $this->post('/settings/appearance', $this->customInput());
        $hash = CustomTheme::make('#c0392b', '#223344', 'warm', 'source-serif-4', 'round')->hash();

        $html = $this->withUnencryptedCookies(['anvil_palette' => 'hearth'])
            ->withCookie('anvil_custom', $saved->getCookie('anvil_custom')->getValue())
            ->get('/settings/appearance')
            ->assertOk()
            ->getContent();

        $this->assertMatchesRegularExpression('~id="palette-custom"[^>]*\sdata-page-palette="custom"\s+data-page-href="[^"]*/appearance/custom\.css\?v='.$hash.'"~', $html);
    }

    public function test_a_form_that_comes_back_with_errors_is_marked_to_keep_what_was_chosen(): void
    {
        $html = $this->followingRedirects()
            ->from('/settings/appearance')
            ->post('/settings/appearance', $this->customInput(['accent' => 'red']))
            ->assertOk()
            ->getContent();

        $this->assertMatchesRegularExpression('/<form[^>]*data-appearance-form[^>]*\sdata-keep-choices/', $html);
    }

    public function test_a_failed_save_shows_the_errors_and_keeps_what_was_typed(): void
    {
        $response = $this->followingRedirects()
            ->from('/settings/appearance')
            ->post('/settings/appearance', $this->customInput(['accent' => 'red', 'sidebar' => '#112233', 'corners' => 'square']));

        $response->assertOk();
        $response->assertSee('Some choices need fixing');
        $response->assertSee('The accent color must be a hex value like #1d5fbf.');

        $html = $response->getContent();

        $this->assertStringContainsString('id="accent" name="accent" value="red"', $html);
        $this->assertStringContainsString('id="sidebar" name="sidebar" value="#112233"', $html);
        $this->assertMatchesRegularExpression('/name="corners" value="square" id="corners-square"\s+checked/', $html);
        $this->assertStrictMarkup($html, 'appearance page with errors');
    }

    public function test_the_preview_returns_the_derived_colors_for_both_modes(): void
    {
        $response = $this->getJson('/settings/appearance/preview?'.http_build_query([
            'accent' => '#fff59d', 'sidebar' => '#808080', 'tone' => 'cool', 'heading' => 'montserrat', 'corners' => 'soft',
        ]));

        $response->assertOk()->assertJsonStructure(['light' => ['surface', 'accent', 'sidebar'], 'dark' => ['surface', 'accent', 'sidebar'], 'adjustments']);

        $expected = CustomTheme::make('#fff59d', '#808080', 'cool', 'montserrat', 'soft')->derive()->toArray();

        $this->assertSame($expected, $response->json());
        $this->assertNotSame('#fff59d', $response->json('light.accent'));
        $this->assertNotEmpty($response->json('adjustments'));
    }

    public function test_the_preview_without_a_sidebar_works(): void
    {
        $this->getJson('/settings/appearance/preview?accent=%231d5fbf&tone=neutral&heading=inter&corners=square')
            ->assertOk()
            ->assertJsonPath('light.accent', '#1d5fbf')
            ->assertJsonPath('light.radius', '2px');
    }

    public function test_the_preview_refuses_bad_values(): void
    {
        $this->getJson('/settings/appearance/preview?accent=red&tone=cool&heading=inter&corners=soft')
            ->assertStatus(422)
            ->assertJsonValidationErrors('accent');

        $this->getJson('/settings/appearance/preview?accent=%231d5fbf&tone=hot&heading=inter&corners=soft')
            ->assertStatus(422)
            ->assertJsonValidationErrors('tone');

        $this->getJson('/settings/appearance/preview')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['accent', 'tone', 'heading', 'corners']);
    }

    public function test_the_page_has_no_inline_code_in_any_state(): void
    {
        $custom = CustomTheme::make('#fff59d', '#808080', 'warm', 'jetbrains-mono', 'square');

        $this->assertStrictMarkup($this->get('/settings/appearance')->assertOk()->getContent(), 'appearance page');

        $this->assertStrictMarkup(
            $this->withCookie('anvil_custom', $custom->toJson())
                ->withUnencryptedCookies(['anvil_palette' => 'custom', 'anvil_theme' => 'dark'])
                ->get('/settings/appearance')
                ->assertOk()
                ->getContent(),
            'appearance page with a custom theme',
        );
    }
}
