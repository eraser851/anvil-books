<?php

namespace Tests\Feature;

use Anvil\Ui\Contrast;
use Anvil\Ui\Omarchy;
use Anvil\Ui\Palettes;
use Anvil\Ui\ThemeDeriver;
use Illuminate\Support\Facades\File;
use Tests\Support\AssertsStrictMarkup;
use Tests\TestCase;

/**
 * Follow Omarchy (plan R7, BM9, BM10), tried on stand-in Omarchy folders shaped
 * like the current release's: ~/.config/omarchy/current/theme holding the theme's
 * files. Offered only on a Linux desktop install where a theme is found.
 */
class FollowOmarchyTest extends TestCase
{
    use AssertsStrictMarkup;

    private string $folder;

    /** The colors of the mockups' invented theme "dusk". */
    private const DUSK = [
        'background' => '#1d1b26', 'foreground' => '#cfcadf', 'blue' => '#5f7fcf',
        'green' => '#7fae6c', 'yellow' => '#cfa95f', 'red' => '#d8636f',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $this->folder = sys_get_temp_dir().DIRECTORY_SEPARATOR.'anvil-omarchy-'.bin2hex(random_bytes(4));
        File::ensureDirectoryExists($this->folder.'/current/theme');

        config(['anvil.omarchy.folder' => $this->folder, 'anvil.omarchy.desktop' => true]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->folder);

        parent::tearDown();
    }

    private function writeColorsToml(array $colors): void
    {
        File::put($this->folder.'/current/theme/colors.toml', implode("\n", [
            '# A theme',
            'accent = "'.$colors['blue'].'"',
            'background = "'.$colors['background'].'"',
            'foreground = "'.$colors['foreground'].'"',
            'color0 = "#000000"',
            'color1 = "'.$colors['red'].'"',
            'color2 = "'.$colors['green'].'"',
            'color3 = "'.$colors['yellow'].'"',
            'color4 = "'.$colors['blue'].'"',
        ])."\n");
    }

    private function writeAlacritty(array $colors): void
    {
        File::put($this->folder.'/current/theme/alacritty.toml', <<<TOML
        [colors.primary]
        background = '{$colors['background']}'
        foreground = "{$colors['foreground']}"

        [colors.normal]
        black = '#000000'
        red = '{$colors['red']}'
        green = '{$colors['green']}'
        yellow = '{$colors['yellow']}'
        blue = '{$colors['blue']}'
        TOML);
    }

    public function test_the_six_colors_are_read_from_colors_toml(): void
    {
        $this->writeColorsToml(self::DUSK);

        $this->assertSame(self::DUSK, Omarchy::colorsIn($this->folder.'/current/theme'));
    }

    public function test_the_six_colors_are_read_from_alacritty_toml_when_there_is_no_colors_toml(): void
    {
        $this->writeAlacritty(['background' => '0x1d1b26'] + self::DUSK);

        $this->assertSame(self::DUSK, Omarchy::colorsIn($this->folder.'/current/theme'));
    }

    public function test_a_theme_it_cannot_read_reads_as_nothing(): void
    {
        $this->assertNull(Omarchy::current(), 'no files');

        File::put($this->folder.'/current/theme/colors.toml', "background = \"#1d1b26\"\nforeground = \"not a color\"\n");
        $this->assertNull(Omarchy::current(), 'a color that is not one');

        File::put($this->folder.'/current/theme/colors.toml', str_repeat('#', 70000));
        $this->assertNull(Omarchy::current(), 'a file far too big');
    }

    public function test_it_is_offered_only_on_a_linux_desktop_install_with_a_theme(): void
    {
        $this->assertTrue(Omarchy::offered());

        config(['anvil.omarchy.desktop' => false]);
        $this->assertFalse(Omarchy::offered());

        config(['anvil.omarchy.desktop' => null, 'anvil.update.install_dir' => '']);
        $this->assertFalse(Omarchy::offered(), 'not the desktop app');

        config(['anvil.omarchy.desktop' => true, 'anvil.omarchy.folder' => $this->folder.'/nowhere']);
        $this->assertFalse(Omarchy::offered(), 'no Omarchy theme');
    }

    public function test_dusk_becomes_the_theme_the_mockups_show(): void
    {
        $this->writeColorsToml(self::DUSK);

        $look = Omarchy::current();

        $this->assertNotNull($look);
        $this->assertSame('dark', $look->mode());
        $this->assertSame('#7c9ef1', $look->theme->dark['accent']);
        $this->assertSame('#de6874', $look->theme->dark['danger']);
        $this->assertSame([
            'The accent (blue) lightened from #5f7fcf to #7c9ef1 so it stays readable.',
            'Red lightened from #d8636f to #de6874 so it stays readable.',
        ], $look->theme->adjustments);
        $this->assertSame([], $look->theme->failures());
        $this->assertStringContainsString('.om-src-blue { background: #5f7fcf; }', $look->css());
        $this->assertStringContainsString('.om-use-blue { background: #7c9ef1; }', $look->css());
    }

    public function test_every_stand_in_theme_passes_every_pair(): void
    {
        $themes = [
            'a light theme' => ['background' => '#fafafa', 'foreground' => '#383a42', 'blue' => '#4078f2', 'green' => '#50a14f', 'yellow' => '#c18401', 'red' => '#e45649'],
            'low contrast' => ['background' => '#3b3b3b', 'foreground' => '#5a5a5a', 'blue' => '#4a4a8a', 'green' => '#4a6a4a', 'yellow' => '#6a6a3a', 'red' => '#6a3a3a'],
            'black and white' => ['background' => '#000000', 'foreground' => '#ffffff', 'blue' => '#0000ff', 'green' => '#00ff00', 'yellow' => '#ffff00', 'red' => '#ff0000'],
            'pale' => ['background' => '#ffffff', 'foreground' => '#eeeeee', 'blue' => '#aaccff', 'green' => '#ccffcc', 'yellow' => '#ffffcc', 'red' => '#ffcccc'],
        ];

        foreach ($themes as $name => $seeds) {
            $theme = ThemeDeriver::fromSeeds($seeds);

            $this->assertNotNull($theme, $name);
            $this->assertSame([], array_map(static fn ($r): string => $r->label(), Contrast::allFailures($theme->light)), $name);
        }

        $this->assertSame('light', ThemeDeriver::fromSeeds($themes['a light theme'])->only);
    }

    public function test_a_page_that_follows_omarchy_is_drawn_in_its_colors_and_mode(): void
    {
        $this->writeColorsToml(self::DUSK);

        $html = $this->withUnencryptedCookies(['anvil_palette' => 'omarchy', 'anvil_theme' => 'light'])->get('/')->assertOk()->getContent();
        $attributes = $this->htmlAttributes($html);

        $this->assertSame('omarchy', $attributes['data-palette']);
        $this->assertSame('dark', $attributes['data-theme']);
        $this->assertSame('dark', $attributes['data-mode-locked']);
        $this->assertSame('light', $attributes['data-theme-mode'], 'The person\'s own mode is kept.');
        $this->assertMatchesRegularExpression('~<link rel="stylesheet" href="/appearance/omarchy\.css\?v=[0-9a-f]{12}" data-omarchy-theme~', $html);
        $this->assertStrictMarkup($html, 'following Omarchy');

        $css = $this->get('/appearance/omarchy.css')->assertOk();
        $this->assertStringContainsString('[data-palette="omarchy"][data-theme="dark"]', $css->getContent());
        $this->assertStringContainsString('--accent: #7c9ef1;', $css->getContent());

        $this->getJson('/appearance/omarchy.json')->assertOk()->assertJson(['available' => true, 'mode' => 'dark']);
    }

    public function test_a_changed_theme_gets_a_new_address(): void
    {
        $this->writeColorsToml(self::DUSK);
        $first = Omarchy::current()->hash();

        $this->writeColorsToml(['blue' => '#3366cc'] + self::DUSK);
        $this->assertNotSame($first, Omarchy::current()->hash());
    }

    public function test_when_the_theme_cannot_be_read_the_look_for_everyone_is_used(): void
    {
        $html = $this->withUnencryptedCookies(['anvil_palette' => 'omarchy'])->get('/')->assertOk()->getContent();

        $this->assertSame(Palettes::default(), $this->htmlAttributes($html)['data-palette']);
        $this->getJson('/appearance/omarchy.json')->assertOk()->assertJson(['available' => false]);
        $this->get('/appearance/omarchy.css')->assertNotFound();
    }

    public function test_the_appearance_page_offers_it_first_with_the_colors_read(): void
    {
        $this->writeColorsToml(self::DUSK);

        $html = $this->withUnencryptedCookies(['anvil_palette' => 'omarchy'])->get('/settings/appearance')->assertOk()->getContent();

        $this->assertMatchesRegularExpression('~<div class="palette-grid">\s*<label class="palette-card">\s*<input type="radio" name="palette" value="omarchy"~', $html);
        $this->assertStringContainsString('Follow Omarchy', $html);
        $this->assertStringContainsString('<strong>Blue</strong> #5f7fcf → #7c9ef1', $html);
        $this->assertStringContainsString('Your Omarchy theme decides light or dark', $html);
        $this->assertStrictMarkup($html, 'appearance, Omarchy');
    }

    public function test_it_is_not_offered_elsewhere(): void
    {
        $this->writeColorsToml(self::DUSK);
        config(['anvil.omarchy.desktop' => false]);

        $html = $this->get('/settings/appearance')->assertOk()->getContent();

        $this->assertStringNotContainsString('value="omarchy"', $html);
        $this->assertSame(Palettes::default(), $this->htmlAttributes($this->withUnencryptedCookies(['anvil_palette' => 'omarchy'])->get('/')->getContent())['data-palette']);
    }
}
