<?php

namespace Tests\Feature;

use Anvil\Ui\DerivedTheme;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\AssertsStrictMarkup;
use Tests\TestCase;

class DesignPageTest extends TestCase
{
    use AssertsStrictMarkup;

    public function test_the_page_renders_every_component(): void
    {
        $html = $this->get('/design')->assertOk()->getContent();

        $components = [
            // buttons
            'class="button primary"', 'class="button secondary"', 'class="button danger"', 'class="button primary small"', 'disabled',
            // inputs
            '<input id="d-client"', '<select id="d-terms"', '<textarea id="d-notes"', 'type="checkbox"', 'type="radio"', 'type="color"', 'aria-invalid="true"', 'class="help"', 'class="error"',
            // table
            '<table class="table-stack">', '<caption>', '<thead>', '<tfoot>', 'class="numeric"', 'aria-selected="true"',
            // status pills
            'class="status success"', 'class="status warning"', 'class="status danger"', 'class="status neutral"', 'class="status">',
            // notices
            'class="notice info"', 'class="notice success"', 'class="notice warning"', 'class="notice danger"',
            // cards
            'class="panel"', 'class="stat-strip"', 'class="empty-state"',
            // navigation
            'class="tabs"', 'class="breadcrumb"', 'class="disclosure"', 'class="main-nav"',
        ];

        foreach ($components as $marker) {
            $this->assertStringContainsString($marker, $html, "the design page is missing {$marker}");
        }
    }

    /** Every component the ledger's screens compose (Books 0.6 mockups, NOTES.md section 5), with its states. */
    public function test_the_page_shows_every_ledger_component_with_its_states(): void
    {
        $html = $this->get('/design')->assertOk()->getContent();

        $components = [
            // chips: each state
            'class="chip ok"', 'class="chip off"', 'class="chip warn"', 'class="chip accent"', 'class="chip">',
            // the books' state in one line
            'class="lock-line"',
            // a report's controls, and the amount table: group rows, a worked-out line, the total row
            'class="report-controls"', 'class="button secondary push"', 'class="amount-table rtable"', 'class="group-row"', 'class="worked-out"', 'class="sign-rule"',
            // the statement
            'class="statement"', 'class="statement-head"', 'class="st-section"', 'class="st-group"', 'class="st-line"', 'class="st-line flat"', 'class="st-sub"', 'class="st-total"', 'class="st-total st-grand"', 'class="equation"',
            // the entry form: the summary linking to a field, the lines (one refused), the balance bar in each state
            'class="notice danger error-summary"', 'href="#d-l2-credit"', 'class="entry-head"', 'class="entry-lines"', 'class="cell-label"', 'class="c-memo"', '<tr class="bad">', 'class="cell-error error"', 'class="remove-line"', 'class="lines-actions"',
            'class="balance-bar off"', 'class="balance-bar ok"', 'class="balance-bar"',
            // a posted entry
            'class="entry-facts"', 'class="final-line"',
            // the checklist, passing and failing
            'class="checklist"', '<li class="pass">', '<li class="fail">',
            // a value that cannot change, and a field's message
            'class="readonly-value"', 'class="field-error error"',
            // first steps and choice cards
            'class="steps-list"', 'class="choice-cards"', 'class="choice-card"',
            // a stat card with a word, and figure rows with a total
            '<strong class="word">', 'class="stat-note"', 'class="figure-rows"', 'class="total-fig"',
            // phone tables, and the dense kind
            'class="rtable"', 'class="rtable dense"', 'class="hide-phone"', 'class="lead"', 'class="num main-amount" data-label="Amount"', 'class="numeric main-amount" data-label="Amount"',
            // a CSV file's lines, and its rows with a refused one
            'class="csv-sample"', 'class="csv-preview rtable"', 'class="bad-row"',
        ];

        foreach ($components as $marker) {
            $this->assertStringContainsString($marker, $html, "the design page is missing {$marker}");
        }
    }

    public function test_the_page_shows_a_swatch_for_every_color_token(): void
    {
        $html = $this->get('/design')->assertOk()->getContent();

        $tokens = array_filter(DerivedTheme::TOKEN_ORDER, static fn (string $token): bool => ! in_array($token, ['focus-ring', 'radius', 'radius-md', 'radius-sm', 'font-heading'], true));

        // The 16 of the contrast table, the nine steps of the accent ramp, the focus color and the sidebar's three.
        $this->assertCount(29, $tokens);

        foreach ($tokens as $token) {
            $this->assertStringContainsString("token token-{$token}", $html);
            $this->assertStringContainsString("--{$token}", $html);
        }
    }

    public function test_the_page_has_one_filled_primary_button_per_section_at_most(): void
    {
        // Design rule: one accent per screen. The page shows variants side by side on purpose, so
        // this only guards the real screens: the appearance page has exactly one filled button.
        $html = $this->get('/settings/appearance')->assertOk()->getContent();

        $this->assertSame(1, preg_match_all('/<button[^>]*class="button primary"/', $html));
    }

    #[DataProvider('everyPalette')]
    public function test_the_page_renders_in_every_palette_and_mode(string $palette, string $mode): void
    {
        $response = $this->withUnencryptedCookies(['anvil_palette' => $palette, 'anvil_theme' => $mode])->get('/design')->assertOk();

        $attributes = $this->htmlAttributes($response->getContent());

        $this->assertSame($palette, $attributes['data-palette']);
        $this->assertSame($mode, $attributes['data-theme']);
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function everyPalette(): array
    {
        $sets = [];

        foreach (['harbor', 'fern', 'clay', 'glacier', 'orchid', 'volt', 'saffron', 'lagoon', 'claret', 'pewter', 'lichen', 'linen', 'contrast'] as $palette) {
            foreach (['light', 'dark'] as $mode) {
                $sets["{$palette} {$mode}"] = [$palette, $mode];
            }
        }

        return $sets;
    }

    public function test_the_page_is_marked_as_the_current_item_in_the_sidebar(): void
    {
        $html = $this->get('/design')->getContent();

        $this->assertMatchesRegularExpression('~<a href="'.preg_quote(url('/design'), '~').'"\s+aria-current="page"\s*>Design system</a>~', $html);
    }

    public function test_the_default_is_on_outside_production_and_off_in_production(): void
    {
        $config = static function (string $environment, ?string $override): array {
            $previous = [$_SERVER['APP_ENV'] ?? null, $_SERVER['ANVIL_DESIGN_PAGE'] ?? null, $_ENV['APP_ENV'] ?? null, $_ENV['ANVIL_DESIGN_PAGE'] ?? null];

            $_SERVER['APP_ENV'] = $_ENV['APP_ENV'] = $environment;

            if ($override === null) {
                unset($_SERVER['ANVIL_DESIGN_PAGE'], $_ENV['ANVIL_DESIGN_PAGE']);
            } else {
                $_SERVER['ANVIL_DESIGN_PAGE'] = $_ENV['ANVIL_DESIGN_PAGE'] = $override;
            }

            try {
                return require base_path('config/anvil.php');
            } finally {
                foreach (['APP_ENV' => [$previous[0], $previous[2]], 'ANVIL_DESIGN_PAGE' => [$previous[1], $previous[3]]] as $name => [$server, $env]) {
                    if ($server === null) {
                        unset($_SERVER[$name]);
                    } else {
                        $_SERVER[$name] = $server;
                    }

                    if ($env === null) {
                        unset($_ENV[$name]);
                    } else {
                        $_ENV[$name] = $env;
                    }
                }
            }
        };

        $this->assertTrue($config('local', null)['design_page']);
        $this->assertTrue($config('testing', null)['design_page']);
        $this->assertTrue($config('staging', null)['design_page']);
        $this->assertFalse($config('production', null)['design_page']);
        // It can be forced either way.
        $this->assertTrue($config('production', 'true')['design_page']);
        $this->assertFalse($config('local', 'false')['design_page']);
    }
}
