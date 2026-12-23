<?php

namespace Tests\Feature;

use Tests\TestCase;

class AnvilConfigTest extends TestCase
{
    public function test_the_default_palette_is_one_of_the_palettes(): void
    {
        $this->assertContains(config('anvil.palette'), config('anvil.palettes'));
    }

    public function test_there_are_twelve_palettes(): void
    {
        $this->assertSame(
            ['harbor', 'fern', 'clay', 'glacier', 'orchid', 'volt', 'saffron', 'lagoon', 'claret', 'pewter', 'lichen', 'linen'],
            config('anvil.palettes')
        );
    }

    public function test_the_product_key_is_books(): void
    {
        $this->assertSame('books', config('anvil.product'));
    }

    public function test_the_accent_is_a_hex_color(): void
    {
        $this->assertMatchesRegularExpression('/^#[0-9a-f]{6}$/i', config('anvil.accent'));
    }

    public function test_the_data_directory_is_set(): void
    {
        $this->assertNotSame('', (string) config('anvil.data_dir'));
    }
}
