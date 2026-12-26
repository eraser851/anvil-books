<?php

namespace Tests\Feature;

use Anvil\Ui\Palettes;
use Anvil\Ui\ThemeDeriver;
use Anvil\Ui\TokensCss;
use Tests\TestCase;

/**
 * Checks on the hand-written stylesheets in packages/ui: colors only through
 * tokens, fonts only through the font variables, no remote loads.
 */
class DesignSystemCssTest extends TestCase
{
    private function css(string $file): string
    {
        $css = (string) file_get_contents(base_path('packages/ui/resources/css/'.$file));

        return (string) preg_replace('~/\*.*?\*/~s', '', $css);
    }

    /**
     * @return list<string>
     */
    private function componentFiles(): array
    {
        return ['shell.css', 'components.css', 'look.css', 'figures.css'];
    }

    public function test_the_shell_and_components_never_hard_code_a_color(): void
    {
        foreach ($this->componentFiles() as $file) {
            $css = $this->css($file);

            $this->assertDoesNotMatchRegularExpression('/#[0-9a-fA-F]{3,8}\b/', $css, "{$file} has a hex color");
            $this->assertDoesNotMatchRegularExpression('/\b(rgb|rgba|hsl|hsla|hwb|lab|lch|oklab|oklch|color)\(/i', $css, "{$file} has a color function");
            $this->assertDoesNotMatchRegularExpression('/:\s*(white|black|red|green|blue|gray|grey)\b/i', $css, "{$file} names a color");
        }
    }

    public function test_sidebar_text_uses_the_sidebar_tokens_never_white(): void
    {
        $css = $this->css('shell.css');

        $this->assertMatchesRegularExpression('/\.sidebar\s*\{[^}]*color:\s*var\(--sidebar-ink\)/s', $css);
        $this->assertStringContainsString('var(--sidebar-muted)', $css);
        $this->assertStringContainsString('var(--sidebar-active)', $css);
        $this->assertDoesNotMatchRegularExpression('/#fff\b|#ffffff\b|(?<![-\w])white(?![-\w])/i', $css);
    }

    public function test_components_never_name_a_font_only_the_font_variables(): void
    {
        foreach ([...$this->componentFiles(), 'fonts.css'] as $file) {
            preg_match_all('/(?<![-\w])font-family\s*:\s*([^;}]+)/', $this->css($file), $matches);

            foreach ($matches[1] as $value) {
                $this->assertMatchesRegularExpression('/^\s*var\(--font-(heading|body|mono|numbers)\)\s*$/', $value, "{$file} names a font: {$value}");
            }
        }
    }

    public function test_headings_use_the_heading_font_and_body_text_the_body_font(): void
    {
        $shell = $this->css('shell.css');

        $this->assertMatchesRegularExpression('/body\s*\{[^}]*font-family:\s*var\(--font-body\)/s', $shell);
        $this->assertMatchesRegularExpression('/h1,\s*h2,\s*h3,\s*h4\s*\{[^}]*font-family:\s*var\(--font-heading\)/s', $shell);
        $this->assertMatchesRegularExpression('/h1,\s*h2,\s*h3,\s*h4\s*\{[^}]*color:\s*var\(--heading\)/s', $shell);
    }

    public function test_amounts_and_table_figures_use_tabular_numerals(): void
    {
        $css = $this->css('shell.css').$this->css('components.css');

        $this->assertMatchesRegularExpression('/\.numeric,\s*\.amount\s*\{[^}]*font-family:\s*var\(--font-numbers\)[^}]*font-variant-numeric:\s*tabular-nums/s', $css);
        $this->assertMatchesRegularExpression('/td\.numeric\s*\{[^}]*font-variant-numeric:\s*tabular-nums/s', $css);
        $this->assertMatchesRegularExpression('/\.stat-strip strong\s*\{[^}]*font-variant-numeric:\s*tabular-nums/s', $css);
    }

    public function test_status_and_pill_share_one_tag_style_in_sentence_case(): void
    {
        $css = $this->css('components.css');

        foreach (['status', 'pill'] as $class) {
            $this->assertSame(1, preg_match('/(?<![-\w])\.'.$class.'\s*\{([^}]*)\}/', $css, $match), ".{$class} has one main block");
            $rule = $match[1];

            $this->assertMatchesRegularExpression('/padding:\s*2px 8px;/', $rule, ".{$class} padding");
            $this->assertMatchesRegularExpression('/font-size:\s*0\.8rem;/', $rule, ".{$class} size");
            $this->assertMatchesRegularExpression('/font-weight:\s*600;/', $rule, ".{$class} weight");
        }

        // The words are shown as they are written: no capitals and no letter-spacing on a tag, in any theme.
        preg_match_all('/([^{}]+)\{([^}]*)\}/', $css, $blocks, PREG_SET_ORDER);
        foreach ($blocks as [, $selector, $body]) {
            if (preg_match('/\.(status|pill)\b/', $selector) === 1) {
                $this->assertStringNotContainsString('text-transform', $body, trim($selector));
                $this->assertStringNotContainsString('letter-spacing', $body, trim($selector));
            }
        }
    }

    public function test_the_stylesheets_load_nothing_from_other_sites(): void
    {
        foreach (['tokens.css', 'fonts.css', 'shell.css', 'components.css', 'look.css', 'figures.css'] as $file) {
            $css = $this->css($file);

            $this->assertDoesNotMatchRegularExpression('~https?:|//[a-z]~i', $css, "{$file} points to another site");
            $this->assertStringNotContainsString('@import', $css, "{$file} imports");
            $this->assertDoesNotMatchRegularExpression('/url\(/i', $css, "{$file} loads a file");
        }

        $app = (string) file_get_contents(resource_path('css/app.css'));

        preg_match_all('/@import\s+[\'"]([^\'"]+)[\'"]/', $app, $imports);

        foreach ($imports[1] as $import) {
            $this->assertMatchesRegularExpression('~^(@fontsource/[a-z0-9-]+/latin-(400|600|700)\.css|\.\./\.\./packages/ui/resources/css/[a-z-]+\.css|\./[a-z-]+\.css)$~', $import, "app.css imports {$import}");

            // The Books side's own stylesheets (resources/css) are held to the same rules.
            if (str_starts_with($import, './')) {
                $own = (string) file_get_contents(resource_path('css/'.substr($import, 2)));
                $this->assertDoesNotMatchRegularExpression('~https?:|//[a-z]~i', $own, "{$import} points to another site");
                $this->assertStringNotContainsString('@import', $own, "{$import} imports");
                $this->assertDoesNotMatchRegularExpression('/url\(/i', $own, "{$import} loads a file");
            }
        }
    }

    public function test_motion_is_wrapped_in_a_reduced_motion_query(): void
    {
        foreach ($this->componentFiles() as $file) {
            $css = $this->css($file);

            // Every transition or animation sits inside the no-preference query.
            $outside = (string) preg_replace('/@media \(prefers-reduced-motion: no-preference\)\s*\{.*\z/s', '', $css);

            $this->assertDoesNotMatchRegularExpression('/\b(transition|animation)\s*:/', $outside, "{$file} has motion outside the query");
        }
    }

    public function test_no_gradients_and_no_heavy_shadows(): void
    {
        foreach ($this->componentFiles() as $file) {
            $css = $this->css($file);

            $this->assertDoesNotMatchRegularExpression('/gradient\(/i', $css, "{$file} has a gradient");
            $this->assertDoesNotMatchRegularExpression('/box-shadow:\s*\d+px\s+\d+px\s+\d+px/', $css, "{$file} has a drop shadow");
        }
    }

    /**
     * The four shell fixes the Anvil Keep 0.1 mockups found (the plan's "Changes from
     * the plan"; KM22 for the phone sidebar): nothing wide may widen the page.
     */
    public function test_wide_content_stays_inside_the_page(): void
    {
        $shell = $this->css('shell.css');
        $components = $this->css('components.css');

        // Grid children may shrink, so a wide table scrolls in its own box.
        $this->assertMatchesRegularExpression('/\.stack > \*,\s*\.stack-sm > \*,\s*\.stack-lg > \*,\s*\.grid-2 > \*\s*\{\s*min-width:\s*0;/', $shell);
        $this->assertMatchesRegularExpression('/\.form-grid > \*\s*\{\s*min-width:\s*0;/', $components);

        // A visually hidden caption inside a table's box is clipped by the box.
        $this->assertMatchesRegularExpression('/\.table-wrap\s*\{[^}]*position:\s*relative;[^}]*overflow-x:\s*auto;/s', $components);

        // On a phone (up to 760 px) the rail is not shown and its links are in the top line's menu,
        // one column that wraps and never scrolls sideways; the controls are 44 px.
        preg_match_all('/@media \(max-width: 760px\)\s*\{(.*?)\n\}/s', $shell, $queries);
        $phone = array_values(array_filter($queries[1], static fn (string $query): bool => str_contains($query, '.app-shell > .sidebar')));
        $this->assertNotEmpty($phone, 'shell.css has its phone query');
        $phone = [1 => $phone[0]];
        $this->assertMatchesRegularExpression('/\.app-shell > \.sidebar\s*\{\s*display:\s*none;/', $phone[1]);
        $this->assertMatchesRegularExpression('/\.phone-menu-panel \.main-nav ul\s*\{[^}]*flex-wrap:\s*wrap;/', $phone[1]);
        $this->assertMatchesRegularExpression('/\.phone-menu-panel\s*\{[^}]*grid-template-columns:\s*minmax\(0, 1fr\);/', $phone[1]);
        $this->assertMatchesRegularExpression('/\.icon-button\s*\{\s*width:\s*44px;\s*height:\s*44px;/', $phone[1]);
        $this->assertDoesNotMatchRegularExpression('/overflow-x:\s*auto/', $phone[1]);
        $this->assertMatchesRegularExpression('/@media \(max-width: 700px\)\s*\{\s*\.tabs\s*\{\s*flex-wrap:\s*wrap;/', $components);

        // The file field's button is drawn like a secondary button, and a long path in code breaks.
        $this->assertMatchesRegularExpression('/input\[type="file"\]::file-selector-button\s*\{[^}]*border:\s*1px solid var\(--line\);[^}]*background:\s*var\(--paper\);/s', $components);
        $this->assertMatchesRegularExpression('/main code\s*\{\s*overflow-wrap:\s*anywhere;/', $shell);
    }

    /** The look of the app's pages and the ledger's components are for the screen; print keeps print.css. */
    public function test_the_look_and_the_ledger_components_are_screen_only_and_scoped_to_the_app(): void
    {
        foreach (['look.css', 'figures.css'] as $file) {
            $css = $this->css($file);
            $screen = strpos($css, '@media screen {');

            $this->assertNotFalse($screen, "{$file} has its screen query");
            $this->assertSame('', trim(substr($css, 0, $screen)), "{$file} has rules outside the screen query");

            // Every rule in the screen part is for the app's pages.
            $screenPart = substr($css, $screen, (int) strpos($css, '@media print') - $screen);
            preg_match_all('/([^{};]+)\{/', $screenPart, $selectors);

            foreach ($selectors[1] as $selector) {
                $selector = trim($selector);

                if (str_starts_with($selector, '@')) {
                    continue;
                }

                foreach (preg_split('/,(?![^(]*\))/', $selector) ?: [] as $one) {
                    $this->assertMatchesRegularExpression('/^(\[data-theme="dark"\] )?\.app-shell\b/', trim($one), "{$file}: {$one}");
                }
            }
        }
    }

    /** Each of the ledger's components the mockups list has its rules (NOTES.md, section 5). */
    public function test_every_ledger_component_has_its_rules(): void
    {
        $css = $this->css('figures.css');

        foreach (['.amount-table', '.group-row', '.worked-out', '.statement', '.st-total', '.equation', '.entry-lines', '.cell-label', '.balance-bar', '.chip', '.chip.ok', '.chip.off', '.chip.warn', '.chip.accent', '.lock-line', '.checklist', '.error-summary', '.field-error', '.report-controls', '.rtable', '.hide-phone', '.rtable.dense', '.main-amount', '.steps-list', '.figure-rows', '.entry-facts', '.choice-cards', 'strong.word', '.stat-note', '.csv-sample', '.csv-preview', '.bad-row', '.readonly-value'] as $class) {
            $this->assertMatchesRegularExpression('/\.app-shell [^{]*'.preg_quote($class, '/').'(?![-\w])/', $css, "figures.css has no rule for {$class}");
        }

        // The total row's figures sit under a double rule.
        $this->assertMatchesRegularExpression('/\.amount-table tfoot td\.num\s*\{[^}]*text-decoration:\s*underline double;/', $css);
        // Only a state that needs a look starts with a dot.
        $this->assertStringContainsString('.app-shell .chip:is(.off, .warn)::before', $css);
        $this->assertDoesNotMatchRegularExpression('/\.chip::before/', $css);
        // A row's main amount stands beside its name, and a table that names none is left alone.
        $this->assertStringContainsString('.app-shell .rtable tr:has(> .main-amount) > td.main-amount', $css);
        $this->assertStringContainsString('.table-stack tr:has(> .main-amount) > td.main-amount', $this->css('components.css'));
        // On a phone an amount stays at the right of its block.
        $this->assertMatchesRegularExpression('/\.rtable \.num\s*\{\s*text-align:\s*right;/', $css);
    }

    public function test_the_font_rules_swap_only_the_font_variables(): void
    {
        $css = $this->css('fonts.css');

        preg_match_all('/--[a-z-]+(?=\s*:)/', $css, $properties);

        $this->assertSame(['--font-body', '--font-heading', '--font-numbers'], $this->sorted($properties[0]));
    }

    public function test_the_font_rules_cover_every_choice_the_server_can_render(): void
    {
        $css = $this->css('fonts.css');

        foreach (['inter', 'montserrat', 'source-serif-4', 'jetbrains-mono'] as $key) {
            $this->assertStringContainsString('[data-font-heading="'.$key.'"]', $css);
        }

        foreach (['source-serif-4', 'system', 'atkinson'] as $key) {
            $this->assertStringContainsString('[data-font-body="'.$key.'"]', $css);
        }

        // "theme" for headings and "inter" for body text are the defaults: no rule, no override.
        $this->assertStringNotContainsString('[data-font-heading="theme"]', $css);
        $this->assertStringNotContainsString('[data-font-body="inter"]', $css);
    }

    public function test_the_font_override_wins_over_the_palette_rules(): void
    {
        // Heading rules start with html[data-palette] so they out-rank [data-palette="x"][data-theme="dark"].
        $css = $this->css('fonts.css');

        preg_match_all('/^(html\[[^{]+)\{/m', $css, $selectors);

        foreach ($selectors[1] as $selector) {
            if (str_contains($selector, 'data-font-heading')) {
                $this->assertStringStartsWith('html[data-palette][', trim($selector));
            }
        }
    }

    public function test_the_heading_font_stacks_match_the_ones_the_deriver_writes(): void
    {
        $css = $this->css('fonts.css');

        foreach (ThemeDeriver::HEADING_FONTS as $key => $stack) {
            $this->assertMatchesRegularExpression(
                '/\[data-font-heading="'.preg_quote($key, '/').'"\]\s*\{\s*--font-heading:\s*'.preg_quote($stack, '/').';/',
                $css,
                "fonts.css and ThemeDeriver disagree about {$key}",
            );
        }
    }

    public function test_the_starting_points_match_the_shipped_palettes(): void
    {
        $palettes = TokensCss::palettes();

        foreach (Palettes::keys() as $key) {
            $start = Palettes::startingPoint($key);
            $light = $palettes[$key]['light'];

            $this->assertNotNull($start, $key);
            $this->assertSame($light['accent'], $start->accent, "{$key} accent");
            $this->assertSame($light['sidebar'], $start->sidebar, "{$key} sidebar");

            $radius = (int) $light['radius'];
            $corners = $radius <= 4 ? 'square' : ($radius >= 16 ? 'round' : 'soft');
            $this->assertSame($corners, $start->corners, "{$key} corners");

            $family = match ($start->heading) {
                'inter' => 'Inter',
                'montserrat' => 'Montserrat',
                'source-serif-4' => '"Source Serif 4"',
                'jetbrains-mono' => '"JetBrains Mono"',
            };

            $this->assertStringStartsWith($family, $light['font-heading'], "{$key} heading font");
        }

        $this->assertNull(Palettes::startingPoint('contrast'));
        $this->assertNull(Palettes::startingPoint('nonsense'));
    }

    public function test_the_browser_test_opens_every_theme(): void
    {
        $script = (string) file_get_contents(base_path('tests/browser/accessibility.cjs'));

        $this->assertSame(1, preg_match('/^const ALL_THEMES = \[([^\]]+)\];$/m', $script, $list));
        preg_match_all("/'([a-z0-9-]+)'/", $list[1], $themes);

        $this->assertSame([...Palettes::shipped(), Palettes::CUSTOM], $themes[1]);
    }

    /**
     * @param  list<string>  $values
     * @return list<string>
     */
    private function sorted(array $values): array
    {
        $values = array_values(array_unique($values));
        sort($values);

        return $values;
    }
}
