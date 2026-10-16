<?php

namespace Tests\Feature;

use Anvil\Ui\Contrast;
use Anvil\Ui\CustomTheme;
use Anvil\Ui\ThemeDeriver;
use Tests\TestCase;

class CustomStylesheetTest extends TestCase
{
    private function custom(): CustomTheme
    {
        return CustomTheme::make('#c0392b', '#223344', 'warm', 'source-serif-4', 'round');
    }

    public function test_the_stylesheet_is_css_with_the_derived_tokens_for_both_modes(): void
    {
        $custom = $this->custom();

        $response = $this->withCookie('anvil_custom', $custom->toJson())
            ->get('/appearance/custom.css?v='.$custom->hash());

        $response->assertOk();
        $this->assertStringStartsWith('text/css', $response->headers->get('Content-Type'));
        $this->assertSame($custom->derive()->css(), $response->getContent());

        $response->assertSee('[data-palette="custom"] {', false);
        $response->assertSee('[data-palette="custom"][data-theme="dark"] {', false);
        $response->assertSee('--radius: 18px;', false);
        $response->assertSee('"Source Serif 4"', false);
    }

    public function test_the_derived_colors_in_the_stylesheet_pass_every_check(): void
    {
        $custom = CustomTheme::make('#fff59d', '#808080', 'cool');

        $css = $this->withCookie('anvil_custom', $custom->toJson())->get('/appearance/custom.css')->getContent();

        // Read the two rules back out of the stylesheet itself.
        $this->assertSame(1, preg_match('/\[data-palette="custom"\] \{(.*?)\}/s', $css, $light));
        $this->assertSame(1, preg_match('/\[data-palette="custom"\]\[data-theme="dark"\] \{(.*?)\}/s', $css, $dark));

        foreach ([$light[1], $dark[1]] as $rule) {
            preg_match_all('/--([a-z-]+): ([^;]+);/', $rule, $pairs, PREG_SET_ORDER);

            $tokens = [];

            foreach ($pairs as $pair) {
                $tokens[$pair[1]] = $pair[2];
            }

            $this->assertSame([], array_map(static fn ($result): string => $result->label(), Contrast::failures($tokens)));
        }
    }

    public function test_the_stylesheet_changes_with_the_choices_and_so_does_the_hash(): void
    {
        $one = CustomTheme::make('#c0392b', null, 'warm');
        $two = CustomTheme::make('#2980b9', null, 'cool');

        $cssOne = $this->withCookie('anvil_custom', $one->toJson())->get('/appearance/custom.css?v='.$one->hash());
        $cssTwo = $this->withCookie('anvil_custom', $two->toJson())->get('/appearance/custom.css?v='.$two->hash());

        $this->assertNotSame($one->hash(), $two->hash());
        $this->assertNotSame($cssOne->getContent(), $cssTwo->getContent());
        $this->assertSame('"'.$one->hash().'"', $cssOne->headers->get('ETag'));
        $this->assertSame('"'.$two->hash().'"', $cssTwo->headers->get('ETag'));
    }

    public function test_the_hash_changes_whenever_any_single_choice_changes(): void
    {
        $base = ['#c0392b', '#223344', 'warm', 'inter', 'soft'];
        $variants = [
            ['#c0392c', '#223344', 'warm', 'inter', 'soft'],
            ['#c0392b', '#223345', 'warm', 'inter', 'soft'],
            ['#c0392b', null, 'warm', 'inter', 'soft'],
            ['#c0392b', '#223344', 'cool', 'inter', 'soft'],
            ['#c0392b', '#223344', 'warm', 'montserrat', 'soft'],
            ['#c0392b', '#223344', 'warm', 'inter', 'square'],
        ];

        $seen = [CustomTheme::make(...$base)->hash() => true];

        foreach ($variants as $variant) {
            $theme = CustomTheme::make(...$variant);
            $this->assertArrayNotHasKey($theme->hash(), $seen);
            $seen[$theme->hash()] = true;

            // And the stylesheet itself differs from the base one.
            $this->assertNotSame(CustomTheme::make(...$base)->derive()->css(), $theme->derive()->css());
        }
    }

    public function test_a_stylesheet_whose_address_names_these_choices_can_be_kept_for_a_year(): void
    {
        $custom = $this->custom();

        $cache = $this->withCookie('anvil_custom', $custom->toJson())
            ->get('/appearance/custom.css?v='.$custom->hash())
            ->headers->get('Cache-Control');

        $this->assertStringContainsString('max-age=31536000', $cache);
        $this->assertStringContainsString('immutable', $cache);
        $this->assertStringContainsString('private', $cache);
    }

    public function test_an_out_of_date_address_gets_the_current_colors_but_is_not_kept(): void
    {
        $custom = $this->custom();

        foreach (['/appearance/custom.css?v=0123456789ab', '/appearance/custom.css', '/appearance/custom.css?v='] as $address) {
            $response = $this->withCookie('anvil_custom', $custom->toJson())->get($address);

            $response->assertOk();
            $this->assertSame($custom->derive()->css(), $response->getContent());
            $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'), $address);
            $this->assertStringNotContainsString('immutable', (string) $response->headers->get('Cache-Control'), $address);
            $this->assertStringNotContainsString('max-age', (string) $response->headers->get('Cache-Control'), $address);
        }
    }

    public function test_the_stylesheet_depends_on_the_cookie(): void
    {
        $response = $this->withCookie('anvil_custom', $this->custom()->toJson())->get('/appearance/custom.css');

        $this->assertStringContainsString('Cookie', (string) $response->headers->get('Vary'));
    }

    public function test_without_saved_choices_there_is_no_stylesheet(): void
    {
        $this->get('/appearance/custom.css')->assertNotFound();
        $this->get('/appearance/custom.css?v=abc')->assertNotFound();
    }

    public function test_broken_choices_give_no_stylesheet(): void
    {
        foreach (['not json', '{"accent":"red"}', '{"accent":"#fff;}body{display:none","tone":"cool","heading":"inter","corners":"soft"}'] as $value) {
            $this->withCookie('anvil_custom', $value)->get('/appearance/custom.css')->assertNotFound();
        }
    }

    public function test_a_cookie_that_was_not_encrypted_by_this_site_is_not_trusted(): void
    {
        // Sent as plain text, the way an outsider could forge it. The server cannot decrypt it.
        $this->withUnencryptedCookie('anvil_custom', $this->custom()->toJson())
            ->get('/appearance/custom.css')
            ->assertNotFound();
    }

    public function test_fetching_the_stylesheet_starts_no_session_and_sets_no_cookie(): void
    {
        $custom = $this->custom();

        $response = $this->withCookie('anvil_custom', $custom->toJson())->get('/appearance/custom.css?v='.$custom->hash());

        $response->assertOk();
        $response->assertHeaderMissing('Set-Cookie');
        $this->assertSame([], $response->headers->getCookies());
    }

    public function test_the_stylesheet_carries_the_security_headers_like_every_other_response(): void
    {
        $custom = $this->custom();

        $this->withCookie('anvil_custom', $custom->toJson())
            ->get('/appearance/custom.css')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('Content-Security-Policy');
    }

    public function test_every_derived_stylesheet_names_only_the_tokens_the_stylesheet_defines(): void
    {
        $css = $this->custom()->derive()->css();

        foreach (ThemeDeriver::HEADING_FONTS as $stack) {
            $this->assertNotSame('', $stack);
        }

        $this->assertSame(0, preg_match('/\{[^}]*\{/', $css), 'no nested rules');
        $this->assertSame(2, substr_count($css, '{'));
        $this->assertSame(2, substr_count($css, '}'));
    }
}
