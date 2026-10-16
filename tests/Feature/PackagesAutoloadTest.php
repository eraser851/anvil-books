<?php

namespace Tests\Feature;

use Anvil\Core\Product;
use Anvil\Platform\DataDirectory;
use Anvil\Ui\Palettes;
use Tests\TestCase;

class PackagesAutoloadTest extends TestCase
{
    public function test_the_three_package_classes_autoload(): void
    {
        $this->assertTrue(class_exists(Product::class));
        $this->assertTrue(class_exists(Palettes::class));
        $this->assertTrue(class_exists(DataDirectory::class));
    }

    public function test_product_reports_the_configured_name_and_key(): void
    {
        $this->assertSame(config('anvil.name'), Product::name());
        $this->assertSame('books', Product::key());
    }

    public function test_palettes_lists_the_configured_keys(): void
    {
        $this->assertSame(config('anvil.palettes'), Palettes::keys());
        $this->assertSame(config('anvil.palette'), Palettes::default());
        $this->assertTrue(Palettes::has('harbor'));
        $this->assertFalse(Palettes::has('not-a-palette'));
    }

    public function test_data_directory_resolves_inside_the_configured_folder(): void
    {
        config(['anvil.data_dir' => '/srv/anvil-data/']);

        $this->assertSame('/srv/anvil-data', DataDirectory::path());
        $this->assertSame('/srv/anvil-data'.DIRECTORY_SEPARATOR.'backups', DataDirectory::path('/backups/'));
    }
}
