<?php

namespace Tests\Feature;

use Anvil\Ui\TokensCss;
use Illuminate\Contracts\Console\Kernel;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\TestCase;

class ContrastCommandTest extends TestCase
{
    /** @var list<string> */
    private array $files = [];

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            @unlink($file);
        }

        parent::tearDown();
    }

    /**
     * A copy of the shipped stylesheet with one value changed.
     */
    private function tampered(string $from, string $to): string
    {
        $css = (string) file_get_contents(TokensCss::path());

        $this->assertStringContainsString($from, $css);

        $path = tempnam(sys_get_temp_dir(), 'anvil-tokens');
        file_put_contents($path, str_replace($from, $to, $css));

        return $this->files[] = $path;
    }

    public function test_it_passes_on_the_shipped_stylesheet(): void
    {
        $this->artisan('anvil:contrast')
            ->expectsOutputToContain('PASS: 15 palettes, light and dark, 1080 checks.')
            ->assertExitCode(0);
    }

    public function test_it_prints_a_row_for_every_palette_and_mode(): void
    {
        $output = $this->capture();

        foreach (['Harbor', 'Fern', 'Clay', 'Glacier', 'Orchid', 'Volt', 'Saffron', 'Lagoon', 'Claret', 'Pewter', 'Lichen', 'Linen', 'High contrast'] as $name) {
            $this->assertSame(1, preg_match_all('/\|\s*'.preg_quote($name, '/').'\s*\|\s*light\s*\|/', $output), "{$name} light");
            $this->assertSame(1, preg_match_all('/\|\s*'.preg_quote($name, '/').'\s*\|\s*dark\s*\|/', $output), "{$name} dark");
        }

        $this->assertStringContainsString('Body text', $output);
        $this->assertStringContainsString('Lowest pair', $output);
    }

    public function test_it_reproduces_the_published_table(): void
    {
        // Body text and lowest pair for each theme, from the themes specification. Clay, Saffron and
        // Lagoon have the accents of the November 2026 theme sheet (deep teal, indigo, sea blue); Volt's
        // new light accent (black) does not change its lowest pair. Claret, Pewter, Lichen and Linen are
        // the four themes added in December 2026.
        $expected = [
            'Harbor' => [['16.4:1', '5.3:1 (accent on accent-soft)'], ['14.7:1', '5.9:1 (accent on accent-soft)']],
            'Fern' => [['14.6:1', '5.2:1 (success on paper)'], ['14.5:1', '7.3:1 (sidebar-muted on sidebar)']],
            'Clay' => [['15.7:1', '4.8:1 (accent on accent-soft)'], ['14.6:1', '5.5:1 (accent on accent-soft)']],
            'Glacier' => [['15.8:1', '5.2:1 (accent on accent-soft)'], ['15.0:1', '7.0:1 (sidebar-muted on sidebar)']],
            'Orchid' => [['17.2:1', '5.3:1 (success on paper)'], ['15.4:1', '6.7:1 (sidebar-muted on sidebar)']],
            'Volt' => [['18.2:1', '5.2:1 (success on paper)'], ['15.6:1', '5.9:1 (sidebar-muted on sidebar)']],
            'Saffron' => [['15.7:1', '4.8:1 (accent on accent-soft)'], ['15.1:1', '5.4:1 (accent on accent-soft)']],
            'Lagoon' => [['15.5:1', '4.9:1 (accent on accent-soft)'], ['14.9:1', '5.5:1 (accent on accent-soft)']],
            'Claret' => [['17.3:1', '6.0:1 (muted on surface)'], ['15.5:1', '6.7:1 (accent on accent-soft)']],
            'Pewter' => [['18.4:1', '4.9:1 (muted on surface)'], ['16.9:1', '6.1:1 (sidebar-ink on sidebar-active)']],
            'Lichen' => [['14.6:1', '4.6:1 (accent on surface)'], ['13.3:1', '6.6:1 (accent on accent-soft)']],
            'Linen' => [['14.3:1', '5.5:1 (sidebar-muted on sidebar)'], ['13.0:1', '5.5:1 (sidebar-muted on sidebar)']],
        ];

        $output = $this->capture();

        foreach ($expected as $name => [$light, $dark]) {
            $this->assertMatchesRegularExpression('/\|\s*'.$name.'\s*\|\s*light\s*\|\s*'.preg_quote($light[0], '/').'\s*\|\s*'.preg_quote($light[1], '/').'\s*\|/', $output, "{$name} light");
            $this->assertMatchesRegularExpression('/\|\s*'.$name.'\s*\|\s*dark\s*\|\s*'.preg_quote($dark[0], '/').'\s*\|\s*'.preg_quote($dark[1], '/').'\s*\|/', $output, "{$name} dark");
        }
    }

    public function test_it_fails_with_a_non_zero_code_when_a_pair_is_too_low(): void
    {
        // Harbor's muted text on its page: #56677a made much too pale.
        $file = $this->tampered('--muted: #56677a;', '--muted: #b0bccb;');

        $this->artisan('anvil:contrast', ['--file' => $file])
            ->expectsOutputToContain('Harbor light: muted on paper')
            ->expectsOutputToContain('FAIL')
            ->assertExitCode(1);
    }

    public function test_it_fails_when_a_dark_mode_pair_is_too_low(): void
    {
        $file = $this->tampered('--sidebar-muted: #8ea2bb;', '--sidebar-muted: #3a4a60;');

        $this->artisan('anvil:contrast', ['--file' => $file])
            ->expectsOutputToContain('Harbor dark: sidebar-muted on sidebar')
            ->assertExitCode(1);
    }

    public function test_it_fails_when_a_palette_is_missing_from_the_stylesheet(): void
    {
        $css = (string) file_get_contents(TokensCss::path());
        $css = (string) preg_replace('/\[data-palette="lagoon"\].*?\n\}\n/s', '', $css);

        $path = tempnam(sys_get_temp_dir(), 'anvil-tokens');
        file_put_contents($path, $css);
        $this->files[] = $path;

        $this->artisan('anvil:contrast', ['--file' => $path])
            ->expectsOutputToContain('no tokens found')
            ->assertExitCode(1);
    }

    public function test_it_fails_when_a_token_is_not_a_hex_color(): void
    {
        $file = $this->tampered('--danger: #b0313d;', '--danger: crimson;');

        $this->artisan('anvil:contrast', ['--file' => $file])
            ->expectsOutputToContain('danger')
            ->assertExitCode(1);
    }

    public function test_it_fails_when_the_file_is_missing(): void
    {
        $this->artisan('anvil:contrast', ['--file' => sys_get_temp_dir().'/anvil-no-such-tokens.css'])
            ->assertExitCode(1);
    }

    public function test_details_lists_every_pair(): void
    {
        $this->artisan('anvil:contrast', ['--details' => true])
            ->expectsOutputToContain('accent-ink on accent')
            ->expectsOutputToContain('sidebar-ink on sidebar-active')
            ->assertExitCode(0);
    }

    /**
     * The command's table, as text. The artisan test helper does not expose it, so run it again.
     */
    private function capture(): string
    {
        $buffer = new BufferedOutput;

        $this->app->make(Kernel::class)->call('anvil:contrast', [], $buffer);

        return $buffer->fetch();
    }
}
