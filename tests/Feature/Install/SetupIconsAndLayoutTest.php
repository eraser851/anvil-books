<?php

namespace Tests\Feature\Install;

use Tests\Concerns\StartsUninstalled;
use Tests\Support\AssertsStrictMarkup;
use Tests\TestCase;

/**
 * Before setup has finished: the icons and the manifest are open (every other
 * address goes to setup), and the setup pages use the split layout (BM13): the
 * identity panel with the tiled icon, the product's line with its accent word and
 * the status line, beside the form.
 */
class SetupIconsAndLayoutTest extends TestCase
{
    use AssertsStrictMarkup;
    use StartsUninstalled;

    public function test_the_icons_and_the_manifest_are_open_before_setup(): void
    {
        $this->get('/favicon.ico')->assertOk();
        $this->get('/icons/anvil-books-mark.svg')->assertOk();
        $this->get('/manifest.webmanifest')->assertOk();
        $this->get('/settings/appearance')->assertRedirect(route('install.welcome'));
    }

    public function test_the_welcome_page_has_the_split_layout(): void
    {
        $html = $this->get('/install')->assertOk()->getContent();

        $this->assertStringContainsString('<a class="skip-link" href="#main">Skip to the page</a>', $html);
        $this->assertMatchesRegularExpression('~<header class="split-panel">\s*<a class="brand" href="[^"]*">\s*<img class="brand-tile" src="/icons/anvil-books.svg" alt="" width="44" height="44">~', $html);
        $this->assertStringContainsString('<p class="split-line">Free, open-source bookkeeping that runs on your <em>own</em> computer.</p>', $html);
        $this->assertStringContainsString('<p class="split-status">Setup</p>', $html);
        $this->assertStringContainsString('<main id="main" class="split-main" tabindex="-1">', $html);
        $this->assertStrictMarkup($html, 'welcome');
    }
}
