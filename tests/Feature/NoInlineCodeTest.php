<?php

namespace Tests\Feature;

use Anvil\Ui\CustomTheme;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\View;
use PHPUnit\Framework\Attributes\DataProvider;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Concerns\ActsAsTheOwner;
use Tests\Support\AssertsStrictMarkup;
use Tests\TestCase;

/**
 * The strict Content Security Policy has no inline scripts and no inline
 * styles. These tests look at every Blade view twice: as source, and as the
 * page a visitor receives.
 */
class NoInlineCodeTest extends TestCase
{
    use ActsAsTheOwner;
    use AssertsStrictMarkup;

    /**
     * Every Blade file under resources/views, and under the views of the shared
     * packages (packages/*\/resources/views).
     *
     * @return list<string>
     */
    private function bladeFiles(): array
    {
        $files = [];
        $folders = [resource_path('views'), ...(glob(base_path('packages/*/resources/views'), GLOB_ONLYDIR) ?: [])];

        foreach ($folders as $folder) {
            $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($folder, RecursiveDirectoryIterator::SKIP_DOTS));

            foreach ($iterator as $file) {
                if (str_ends_with($file->getFilename(), '.blade.php')) {
                    $files[] = $file->getPathname();
                }
            }
        }

        sort($files);

        return $files;
    }

    public function test_there_are_views_to_check(): void
    {
        $names = array_map(static fn (string $path): string => basename($path), $this->bladeFiles());

        foreach (['base.blade.php', 'app.blade.php', 'plain.blade.php', 'design.blade.php', 'appearance.blade.php', 'branding.blade.php', 'welcome.blade.php', '404.blade.php', '500.blade.php', 'minimal.blade.php'] as $expected) {
            $this->assertContains($expected, $names);
        }
    }

    public function test_no_view_source_has_an_inline_script_style_block_style_attribute_or_handler(): void
    {
        foreach ($this->bladeFiles() as $path) {
            $source = (string) file_get_contents($path);
            // Blade comments are removed before output, so they may mention these things.
            $source = (string) preg_replace('/\{\{--.*?--\}\}/s', '', $source);
            $name = str_replace('\\', '/', substr($path, strlen(base_path()) + 1));

            $this->assertDoesNotMatchRegularExpression('/<style\b/i', $source, "{$name}: <style> block");
            $this->assertDoesNotMatchRegularExpression('/\sstyle\s*=/i', $source, "{$name}: style attribute");
            $this->assertDoesNotMatchRegularExpression('/\son[a-z]+\s*=/i', $source, "{$name}: on* handler attribute");
            $this->assertDoesNotMatchRegularExpression('/<script\b(?![^>]*\ssrc=)/i', $source, "{$name}: inline <script>");
            $this->assertDoesNotMatchRegularExpression('/javascript:/i', $source, "{$name}: javascript: address");
            $this->assertDoesNotMatchRegularExpression('~(src|href)\s*=\s*["\']?(https?:)?//~i', $source, "{$name}: remote address");
        }
    }

    public function test_every_view_compiles_and_the_compiled_code_is_clean(): void
    {
        $compiler = app('blade.compiler');

        foreach ($this->bladeFiles() as $path) {
            $compiled = $compiler->compileString((string) file_get_contents($path));
            $name = basename($path);

            $this->assertDoesNotMatchRegularExpression('/<style\b/i', $compiled, "{$name}: <style> after compiling");
            $this->assertDoesNotMatchRegularExpression('/\sstyle\s*=/i', $compiled, "{$name}: style attribute after compiling");
            $this->assertDoesNotMatchRegularExpression('/<script\b(?![^>]*\ssrc=)/i', $compiled, "{$name}: inline <script> after compiling");
        }
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function pages(): array
    {
        return [
            'home' => ['/'],
            'design page' => ['/design'],
            'appearance page' => ['/settings/appearance'],
            'general page' => ['/settings/general'],
            'branding page' => ['/settings/branding'],
            'a page that does not exist' => ['/no/such/page'],
        ];
    }

    #[DataProvider('pages')]
    public function test_rendered_pages_are_clean_in_every_palette_and_mode(string $address): void
    {
        $palettes = ['harbor', 'fern', 'clay', 'glacier', 'orchid', 'volt', 'saffron', 'lagoon', 'claret', 'pewter', 'lichen', 'linen', 'contrast'];

        foreach ($palettes as $palette) {
            foreach (['light', 'dark', 'system'] as $mode) {
                $html = $this->withUnencryptedCookies(['anvil_palette' => $palette, 'anvil_theme' => $mode])->get($address)->getContent();

                // The theme asked for is the one drawn: a theme that is not offered would fall back to the default.
                $this->assertMatchesRegularExpression('/<html[^>]*\sdata-palette="'.$palette.'"/', $html, "{$address} {$palette} {$mode}");
                $this->assertStrictMarkup($html, "{$address} {$palette} {$mode}");
            }
        }
    }

    public function test_rendered_pages_are_clean_with_a_custom_theme_and_other_fonts(): void
    {
        $custom = CustomTheme::make('#fff59d', '#808080', 'warm', 'jetbrains-mono', 'square');

        foreach (['/', '/design', '/settings/appearance', '/settings/branding'] as $address) {
            $html = $this->withCookie('anvil_custom', $custom->toJson())
                ->withUnencryptedCookies(['anvil_palette' => 'custom', 'anvil_theme' => 'dark', 'anvil_font_heading' => 'montserrat', 'anvil_font_body' => 'atkinson'])
                ->get($address)
                ->assertOk()
                ->getContent();

            $this->assertStrictMarkup($html, "{$address} custom");
        }
    }

    public function test_every_error_page_is_clean(): void
    {
        foreach ([401, 402, 403, 404, 419, 429, 500, 503, 405, 408, 502] as $status) {
            Route::get("/_test/status/{$status}", fn () => abort($status));

            $response = $this->get("/_test/status/{$status}")->assertStatus($status);

            $this->assertStrictMarkup($response->getContent(), "error {$status}");
        }
    }

    public function test_every_error_view_renders_on_its_own(): void
    {
        foreach (['401', '402', '403', '404', '419', '429', '500', '503', '4xx', '5xx', 'minimal'] as $name) {
            $html = View::make('errors.'.$name, ['exception' => new HttpException(500)])->render();

            $this->assertStrictMarkup($html, "errors.{$name}");
        }
    }
}
