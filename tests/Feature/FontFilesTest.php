<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * Every font is self-hosted: it comes from an @fontsource package, is built
 * into public/build and is loaded from this site. These tests read the built
 * files, so they need "npm run build" to have been run (the build is part of
 * the checks, and runs first).
 */
class FontFilesTest extends TestCase
{
    private const FAMILIES = [
        'inter' => 'Inter',
        'montserrat' => 'Montserrat',
        'source-serif-4' => 'Source Serif 4',
        'jetbrains-mono' => 'JetBrains Mono',
        'atkinson-hyperlegible-next' => 'Atkinson Hyperlegible Next',
    ];

    /** @var array<string, array{file?: string, src?: string, css?: list<string>, isEntry?: bool}> */
    private array $manifest = [];

    protected function setUp(): void
    {
        parent::setUp();

        $path = public_path('build/manifest.json');

        if (! is_file($path)) {
            $this->markTestSkipped('public/build/manifest.json is missing. Run "npm run build" first.');
        }

        $this->manifest = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * The built stylesheets.
     *
     * @return array<string, string> path => contents
     */
    private function builtCss(): array
    {
        $files = [];

        foreach (glob(public_path('build/assets/*.css')) ?: [] as $path) {
            $files[$path] = (string) file_get_contents($path);
        }

        $this->assertNotEmpty($files, 'no built stylesheet');

        return $files;
    }

    public function test_the_build_contains_font_files_for_every_family(): void
    {
        foreach (self::FAMILIES as $package => $name) {
            foreach (['400', '600', '700'] as $weight) {
                $matches = glob(public_path("build/assets/{$package}-latin-{$weight}-normal-*.woff2")) ?: [];

                $this->assertCount(1, $matches, "{$name} {$weight} (woff2) is not in the build");
            }
        }
    }

    public function test_only_the_latin_subset_is_built(): void
    {
        foreach (glob(public_path('build/assets/*.{woff,woff2}'), GLOB_BRACE) ?: [] as $path) {
            $this->assertMatchesRegularExpression('/-latin-(400|600|700)-normal-/', basename($path), basename($path).' is not a latin 400, 600 or 700 file');
        }
    }

    public function test_every_font_url_in_the_built_css_is_a_file_on_this_site(): void
    {
        $count = 0;

        foreach ($this->builtCss() as $path => $css) {
            preg_match_all('/url\(\s*["\']?([^"\')]+)["\']?\s*\)/', $css, $matches);

            foreach ($matches[1] as $url) {
                $count++;

                $this->assertDoesNotMatchRegularExpression('~^(?:[a-z][a-z0-9+.-]*:|//)~i', $url, "{$url} is not on this site");
                $this->assertStringStartsWith('/build/assets/', $url, "{$url} is not served from /build/assets");
                $this->assertFileExists(public_path(ltrim($url, '/')), "{$url} is not in the build");
            }
        }

        // 5 families x 3 weights x (woff2 + woff).
        $this->assertSame(30, $count);
    }

    public function test_the_built_css_declares_every_family_and_calls_nothing_remote(): void
    {
        $css = implode("\n", $this->builtCss());

        foreach (self::FAMILIES as $name) {
            $this->assertMatchesRegularExpression('/font-family:\s*["\']?'.preg_quote($name, '/').'["\']?/i', $css, "{$name} has no @font-face");
        }

        $this->assertDoesNotMatchRegularExpression('~@import\s+(url\()?["\']?(https?:)?//~i', $css);
        $this->assertDoesNotMatchRegularExpression('~https?://~i', $css);
        $this->assertDoesNotMatchRegularExpression('/fonts\.(googleapis|gstatic|bunny)/i', $css);
    }

    public function test_the_policy_lets_fonts_load_from_this_site_only(): void
    {
        $this->get('/')->assertHeader('Content-Security-Policy', "default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self' data:; font-src 'self'; connect-src 'self'; frame-ancestors 'none'; base-uri 'self'; form-action 'self'");
    }

    public function test_the_built_scripts_call_no_other_site(): void
    {
        foreach (glob(public_path('build/assets/*.js')) ?: [] as $path) {
            $js = (string) file_get_contents($path);

            $this->assertDoesNotMatchRegularExpression('~https?://[a-z]~i', $js, basename($path).' mentions another site');
            $this->assertStringNotContainsString('eval(', $js, basename($path));
        }
    }

    public function test_the_page_script_and_the_mode_script_are_separate_files_in_the_manifest(): void
    {
        $this->assertArrayHasKey('resources/js/app.js', $this->manifest);
        $this->assertArrayHasKey('packages/ui/resources/js/theme-init.js', $this->manifest);
        $this->assertArrayHasKey('resources/css/app.css', $this->manifest);

        // theme-init.js runs as a plain script, so it must not import another chunk.
        $this->assertArrayNotHasKey('imports', $this->manifest['packages/ui/resources/js/theme-init.js']);

        $built = (string) file_get_contents(public_path('build/'.$this->manifest['packages/ui/resources/js/theme-init.js']['file']));

        $this->assertDoesNotMatchRegularExpression('/^\s*(import|export)\b/m', $built);
    }

    public function test_the_fonts_in_the_package_file_are_the_ones_the_stylesheet_imports(): void
    {
        $package = json_decode((string) file_get_contents(base_path('package.json')), true, flags: JSON_THROW_ON_ERROR);
        $css = (string) file_get_contents(resource_path('css/app.css'));

        foreach (array_keys(self::FAMILIES) as $family) {
            $this->assertArrayHasKey("@fontsource/{$family}", $package['dependencies']);
            $this->assertStringContainsString("@fontsource/{$family}/latin-400.css", $css);
            $this->assertStringContainsString("@fontsource/{$family}/latin-600.css", $css);
            $this->assertStringContainsString("@fontsource/{$family}/latin-700.css", $css);
        }

        // Only these five font packages, and no other UI or font dependency.
        $fontPackages = array_filter(array_keys($package['dependencies']), static fn (string $name): bool => str_starts_with($name, '@fontsource'));

        $this->assertCount(5, $fontPackages);
        $this->assertSame([], array_diff(array_keys($package['dependencies']), array_map(static fn (string $family): string => "@fontsource/{$family}", array_keys(self::FAMILIES))));
    }
}
