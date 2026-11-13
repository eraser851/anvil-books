<?php

namespace Tests\Feature;

use Anvil\Platform\SettingsStore;
use Anvil\Ui\Contrast;
use Anvil\Ui\Palettes;
use Carbon\CarbonImmutable;
use DOMXPath;
use Tests\Support\AssertsStrictMarkup;
use Tests\TestCase;

/**
 * A printed page is dark ink on white paper from every theme, light or dark:
 * the print rules set the color tokens again, leave out the navigation and the
 * buttons, and keep table rows whole. One small line at the top says whose page
 * it is and when it was printed.
 *
 * What a browser really prints is checked by the browser test (tests/browser);
 * these tests hold the rules themselves in place.
 */
class PrintStylesheetTest extends TestCase
{
    use AssertsStrictMarkup;

    private function printRules(): string
    {
        $css = (string) preg_replace('~/\*.*?\*/~s', '', (string) file_get_contents(base_path('packages/ui/resources/css/print.css')));

        $this->assertSame(1, preg_match('/^\s*@media print \{(.*)\}\s*$/s', $css, $match), 'print.css is not one "@media print" block');

        return $match[1];
    }

    /** @return array<string, string> the tokens the print rules set */
    private function printTokens(): array
    {
        $this->assertSame(1, preg_match('/html\[data-palette\],\s*html\[data-palette\]\[data-theme="dark"\]\s*\{([^}]*)\}/', $this->printRules(), $block), 'the print rules do not set the tokens for every theme, light and dark');

        preg_match_all('/--([a-z0-9-]+):\s*(#[0-9a-f]{6});/', $block[1], $tokens, PREG_SET_ORDER);

        return array_column($tokens, 2, 1);
    }

    public function test_the_application_loads_the_print_rules_last(): void
    {
        $app = (string) file_get_contents(resource_path('css/app.css'));

        $this->assertStringContainsString("@import '../../packages/ui/resources/css/print.css';", $app);
        $this->assertGreaterThan(strpos($app, 'components.css'), strpos($app, 'print.css'), 'the print rules must come after the components they change');
    }

    public function test_every_color_a_printed_page_uses_is_ink_on_white(): void
    {
        $tokens = $this->printTokens();

        foreach (['surface', 'paper', 'accent-soft', 'accent-100', 'accent-200'] as $background) {
            $this->assertSame('#ffffff', $tokens[$background] ?? null, "--{$background} is not white on paper");
        }

        // Every text color, on white, at 7:1 or more: far above what a screen needs.
        foreach (['ink', 'muted', 'heading', 'accent', 'success', 'warning', 'danger'] as $text) {
            $this->assertArrayHasKey($text, $tokens, "the print rules do not set --{$text}");
            $this->assertGreaterThanOrEqual(7.0, Contrast::ratio($tokens[$text], '#ffffff'), "--{$text} is too pale on paper");
        }

        // A status keeps its word and its outline, without its color.
        $this->assertSame($tokens['ink'], $tokens['danger']);
        $this->assertSame($tokens['ink'], $tokens['success']);
        $this->assertMatchesRegularExpression('/\.status\s*\{[^}]*border-color:\s*#111111;[^}]*background:\s*none;[^}]*color:\s*#111111;/s', $this->printRules());
        $this->assertStringContainsString('color-scheme: light;', $this->printRules());
    }

    public function test_the_print_rules_win_over_every_theme_light_and_dark(): void
    {
        $tokens = (string) preg_replace('~/\*.*?\*/~s', '', (string) file_get_contents(base_path('packages/ui/resources/css/tokens.css')));

        // A theme sets its colors with [data-palette="x"] or [data-palette="x"][data-theme="dark"]:
        // two attributes at most, and no element name. The print rules name the element as well.
        preg_match_all('/^([^\s{}][^{}]*)\{/m', $tokens, $selectors);

        foreach ($selectors[1] as $selector) {
            $selector = trim($selector);

            if (! str_contains($selector, 'data-palette')) {
                continue;
            }

            $this->assertMatchesRegularExpression('/^\[data-palette="[a-z]+"\](\[data-theme="dark"\])?$/', $selector, 'a theme rule the print rules would not win over');
        }

        foreach (Palettes::shipped() as $key) {
            $this->assertStringContainsString('[data-palette="'.$key.'"]', $tokens);
        }

        // The Custom and Omarchy stylesheets, which load after the application's, use the same form.
        $this->assertStringContainsString("'[data-palette=\"'.\$palette.'\"]'", (string) file_get_contents(base_path('packages/ui/src/DerivedTheme.php')));
    }

    public function test_the_navigation_the_buttons_and_the_skip_link_are_left_out(): void
    {
        $rules = $this->printRules();

        $this->assertSame(1, preg_match('/([^{}]*)\{\s*display:\s*none;\s*\}/', $rules, $hidden));
        $left = array_map('trim', explode(',', $hidden[1]));

        foreach (['.sidebar', '.split-panel', '.skip-link', '.topbar .cluster', '.page-content button', '.page-content .button'] as $selector) {
            $this->assertContains($selector, $left, "{$selector} is printed");
        }
    }

    public function test_a_table_is_never_cut_through_a_row_and_its_head_repeats(): void
    {
        $rules = $this->printRules();

        $this->assertMatchesRegularExpression('/(^|\})\s*tr,[^{]*\{\s*break-inside:\s*avoid;\s*\}/s', $rules);
        $this->assertMatchesRegularExpression('/thead\s*\{\s*display:\s*table-header-group;\s*\}/', $rules);
        $this->assertMatchesRegularExpression('/\.table-wrap\s*\{\s*overflow:\s*visible;\s*\}/', $rules, 'a table wider than its box would be cut at the box');
        $this->assertMatchesRegularExpression('/h1,\s*h2,\s*h3,\s*caption\s*\{\s*break-after:\s*avoid;\s*\}/', $rules);
    }

    public function test_the_line_at_the_top_is_for_paper_only(): void
    {
        $shell = (string) file_get_contents(base_path('packages/ui/resources/css/shell.css'));

        $this->assertMatchesRegularExpression('/^\.print-only\s*\{\s*display:\s*none;\s*\}/m', $shell);
        $this->assertMatchesRegularExpression('/\.print-only\s*\{\s*display:\s*block;\s*\}/', $this->printRules());
        $this->assertDoesNotMatchRegularExpression('/@media print/', $shell, 'the print rules are in print.css, in one place');
    }

    public function test_at_11_pm_in_chicago_the_line_says_whose_page_it_is_and_todays_date(): void
    {
        app(SettingsStore::class)->write(['business' => ['name' => 'Juniper Lane Studio'], 'timezone' => 'America/Chicago']);

        // 11 p.m. on November 10 in Chicago: it is already November 11 in UTC.
        $this->travelTo(CarbonImmutable::parse('2026-11-11 05:00:00', 'UTC'));

        $html = $this->get('/')->assertOk()->getContent();
        $xpath = new DOMXPath($this->loadHtml($html));

        $line = $xpath->query('//main[@id="main"]/*[1][self::p][@class="print-only print-line"]');

        $this->assertSame(1, $line->length, 'the line is not the first thing in the page');
        $this->assertSame('Juniper Lane Studio · Anvil Books · Printed November 10, 2026', trim($line->item(0)->textContent));
        $this->assertStrictMarkup($html, 'a page with the print line');
    }

    public function test_an_install_with_no_business_name_still_says_the_product_and_the_date(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-11 15:00:00', 'UTC'));

        $this->get('/settings/appearance')->assertOk()->assertSee('<p class="print-only print-line">Anvil Books · Printed November 11, 2026</p>', false);
    }
}
