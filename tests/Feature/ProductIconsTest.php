<?php

namespace Tests\Feature;

use Anvil\Core\ProductDefinition;
use Anvil\Platform\Http\Middleware\InstallGuard;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Tests\Support\AssertsStrictMarkup;
use Tests\TestCase;

/**
 * The icon (plan R2, R3, BM11, BM12): the finished files in resources/icons, named
 * by product.json and checked by ProductDefinition, the favicon and web manifest
 * served before setup too, and the icon on the pages.
 */
class ProductIconsTest extends TestCase
{
    use AssertsStrictMarkup;

    public function test_every_icon_file_is_in_the_folder_product_json_names(): void
    {
        $product = ProductDefinition::load(base_path('product.json'));

        $this->assertSame('resources/icons', $product->iconFolder);
        $this->assertSame('#0b2a4f', $product->iconTile);
        $this->assertContains('anvil-books-192.png', $product->iconFiles());
        $this->assertContains('favicon.ico', $product->iconFiles());

        foreach ($product->iconFiles() as $file) {
            $this->assertFileExists(base_path('resources/icons/'.$file));
        }
    }

    public function test_the_definition_refuses_a_missing_icon_or_a_png_of_the_wrong_size(): void
    {
        $root = sys_get_temp_dir().DIRECTORY_SEPARATOR.'anvil-icons-'.bin2hex(random_bytes(4));
        File::copyDirectory(base_path('resources/icons'), $root.'/resources/icons');
        File::copy(base_path('product.json'), $root.'/product.json');

        try {
            $this->assertSame('#0b2a4f', ProductDefinition::load($root.'/product.json')->iconTile);

            File::copy($root.'/resources/icons/anvil-books-16.png', $root.'/resources/icons/anvil-books-192.png');

            try {
                ProductDefinition::load($root.'/product.json');
                $this->fail('A 16 px picture named 192 was accepted.');
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString('anvil-books-192.png is 16 x 16 pixels, not 192 x 192', $exception->getMessage());
            }

            File::delete($root.'/resources/icons/anvil-books-192.png');

            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('resources/icons/anvil-books-192.png is missing');
            ProductDefinition::load($root.'/product.json');
        } finally {
            File::deleteDirectory($root);
        }
    }

    public function test_a_product_without_icons_is_still_valid(): void
    {
        $data = json_decode((string) file_get_contents(base_path('product.json')), true);
        unset($data['icons']);

        $product = ProductDefinition::fromArray($data);

        $this->assertNull($product->iconFolder);
        $this->assertSame([], $product->iconFiles());
    }

    public function test_the_favicon_icons_and_manifest_are_served(): void
    {
        $this->get('/favicon.ico')->assertOk()->assertHeader('Content-Type', 'image/x-icon');
        $this->get('/icons/anvil-books.svg')->assertOk()->assertHeader('Content-Type', 'image/svg+xml');
        $this->get('/icons/anvil-books-192.png')->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->get('/icons/README.md')->assertNotFound();
        $this->get('/icons/..%2Fproduct.json')->assertNotFound();

        $manifest = $this->get('/manifest.webmanifest')->assertOk()->assertHeader('Content-Type', 'application/manifest+json');
        $data = json_decode($manifest->getContent(), true);

        $this->assertSame('Anvil Books', $data['name']);
        $this->assertSame('#0b2a4f', $data['theme_color']);
        $this->assertSame('/icons/anvil-books-192.png', $data['icons'][0]['src']);
        $this->assertSame('512x512', $data['icons'][1]['sizes']);
    }

    public function test_every_page_links_the_icons_and_the_manifest(): void
    {
        $html = $this->get('/')->getContent();

        $this->assertStringContainsString('<link rel="icon" href="/favicon.ico" sizes="32x32" >', $html);
        $this->assertStringContainsString('<link rel="icon" href="/icons/anvil-books.svg" type="image/svg+xml" >', $html);
        $this->assertStringContainsString('<link rel="apple-touch-icon" href="/icons/anvil-books-180.png" >', $html);
        $this->assertStringContainsString('<link rel="manifest" href="/manifest.webmanifest" >', $html);
    }

    public function test_the_sidebar_shows_the_small_icon_and_an_uploaded_logo_on_its_plate_instead(): void
    {
        $html = $this->get('/')->getContent();
        $this->assertStringContainsString('<img class="brand-icon" src="/icons/anvil-books-small.svg" alt="" width="28" height="28">', $html);

        config(['anvil.logo' => 'images/studio-logo.svg']);
        $html = $this->get('/')->getContent();

        $this->assertStringContainsString('<span class="brand-logo"><img src="'.asset('images/studio-logo.svg').'" alt=""></span>', $html);
        $this->assertStringNotContainsString('brand-icon', $html);
    }

    public function test_the_error_pages_show_the_mark_and_the_tiled_icon_and_a_skip_link_and_landmarks(): void
    {
        $html = $this->get('/no/such/page')->assertNotFound()->getContent();

        $this->assertStringContainsString('<img class="brand-mark on-light" src="/icons/anvil-books-mark.svg" alt="" width="49" height="34">', $html);
        $this->assertStringContainsString('<img class="brand-mark on-dark" src="/icons/anvil-books.svg" alt="" width="38" height="38">', $html);
        $this->assertStringContainsString('<a class="skip-link" href="#main">Skip to the page</a>', $html);
        $this->assertMatchesRegularExpression('~<header>\s*<a class="brand"~', $html);
        $this->assertStringContainsString('<main id="main" tabindex="-1">', $html);
        $this->assertStringContainsString('class="illustration"', $html, 'The 404 page has its engraved drawing.');
        $this->assertStrictMarkup($html, '404');
    }

    public function test_the_icon_routes_are_open_before_setup_and_during_maintenance(): void
    {
        $this->assertContains('favicon.ico', InstallGuard::OPEN_BEFORE_SETUP);
        $this->assertContains('manifest.webmanifest', InstallGuard::OPEN_BEFORE_SETUP);
        $this->assertContains('icons/*', InstallGuard::OPEN_BEFORE_SETUP);
    }
}
