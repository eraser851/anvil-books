<?php

namespace Tests\Feature;

use Anvil\Core\ProductDefinition;
use Anvil\Ui\Palettes;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\AssertsStrictMarkup;
use Tests\TestCase;

/**
 * Terminal and Hearth (plan R6, BM5, BM6, BM15): presets with one mode only. The
 * page is drawn dark whatever the person's own mode, which is kept for when another
 * theme is chosen; the mode control is switched off and says why. Never a product's default.
 */
class DarkOnlyPresetsTest extends TestCase
{
    use AssertsStrictMarkup;

    /** @return array<string, array{0: string, 1: string}> */
    public static function presets(): array
    {
        return ['Terminal' => ['terminal', 'Terminal'], 'Hearth' => ['hearth', 'Hearth']];
    }

    #[DataProvider('presets')]
    public function test_the_page_is_dark_whatever_the_persons_mode(string $key, string $label): void
    {
        foreach (['light', 'system', 'dark'] as $mode) {
            $html = $this->withUnencryptedCookies(['anvil_palette' => $key, 'anvil_theme' => $mode])->get('/')->assertOk()->getContent();
            $attributes = $this->htmlAttributes($html);

            $this->assertSame([$key, 'dark', $mode, 'dark'], [$attributes['data-palette'], $attributes['data-theme'], $attributes['data-theme-mode'], $attributes['data-mode-locked']], $mode);
            $this->assertStringContainsString('aria-label="Color mode: dark. '.$label.' is dark only."', $html);
            $this->assertMatchesRegularExpression('/<button type="button" data-theme-toggle[^>]*\sdisabled>/', $html);
            $this->assertStrictMarkup($html, "{$key} {$mode}");
        }
    }

    #[DataProvider('presets')]
    public function test_the_appearance_page_switches_the_mode_radios_off_and_says_why(string $key, string $label): void
    {
        $html = $this->withUnencryptedCookies(['anvil_palette' => $key, 'anvil_theme' => 'system'])->get('/settings/appearance')->assertOk()->getContent();

        $this->assertMatchesRegularExpression('/<fieldset data-mode-fieldset\s+disabled\s+aria-describedby="mode-note"\s*>/', $html);
        $this->assertStringContainsString($label.' is dark only. Your own choice, Follow the device, comes back when you choose another theme.', $html);
        $this->assertStringContainsString('<input type="hidden" name="theme" value="system" data-own-mode>', $html);
        $this->assertMatchesRegularExpression('/name="theme" value="dark" id="theme-dark"[^>]*\schecked>/', $html);
        $this->assertStringContainsString('<span class="chip-mode-note">Dark only</span>', $html);
        $this->assertStringContainsString('<h2 id="preview-title" data-preview-title>How '.$label.' looks</h2>', $html);
        $this->assertMatchesRegularExpression('/data-preview-mode="light" role="group" aria-label="Light mode preview"\s+hidden\s*>/', $html);
    }

    #[DataProvider('presets')]
    public function test_saving_a_preset_keeps_the_persons_own_mode(string $key, string $label): void
    {
        $response = $this->post('/settings/appearance', ['theme' => 'system', 'palette' => $key, 'font_heading' => 'theme', 'font_body' => 'inter']);

        $response->assertRedirect(route('appearance.edit'));
        $response->assertCookie('anvil_palette', $key, false);
        $response->assertCookie('anvil_theme', 'system', false);
    }

    public function test_both_are_offered_in_start_from_and_in_the_sidebar(): void
    {
        $html = $this->get('/settings/appearance')->getContent();

        $this->assertStringContainsString('<option value="terminal">Terminal</option>', $html);
        $this->assertStringContainsString('<option value="hearth">Hearth</option>', $html);
        $this->assertMatchesRegularExpression('/<option value="terminal"\s+data-mode-locked="dark"/', $html);
        $this->assertSame('#e9a15c', Palettes::startingPoint('hearth')->accent);
        $this->assertSame('warm', Palettes::startingPoint('hearth')->tone);
        $this->assertSame([], Palettes::startingPoint('hearth')->derive()->failures());
        $this->assertSame([], Palettes::startingPoint('terminal')->derive()->failures());
    }

    #[DataProvider('presets')]
    public function test_a_product_may_never_start_in_one(string $key, string $label): void
    {
        $data = json_decode((string) file_get_contents(base_path('product.json')), true);
        $data['palette'] = $key;
        unset($data['icons']);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage("palette cannot be {$key}");

        ProductDefinition::fromArray($data);
    }

    public function test_terminal_sets_numbers_and_labels_in_monospace(): void
    {
        $css = (string) file_get_contents(base_path('packages/ui/resources/css/components.css'));

        $this->assertMatchesRegularExpression('/html\[data-palette="terminal"\]\s*\{\s*--font-numbers:\s*var\(--font-mono\);/', $css);
        $this->assertMatchesRegularExpression('/\[data-palette="terminal"\] :is\(\.eyebrow, th, \.nav-label, \.sidebar-footer > label, \.pv-label\)\s*\{\s*font-family:\s*var\(--font-mono\);/', $css);
        // Tags stay monospace in Terminal, without the labels' extra letter-spacing (PM18).
        $this->assertMatchesRegularExpression('/\[data-palette="terminal"\] :is\(\.status, \.pill\)\s*\{\s*font-family:\s*var\(--font-mono\);\s*\}/', $css);
    }
}
