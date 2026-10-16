<?php

namespace Tests\Feature;

use Tests\TestCase;

class WelcomePageTest extends TestCase
{
    public function test_the_home_page_shows_the_configured_product_name(): void
    {
        $this->get('/')
            ->assertOk()
            ->assertSee(config('anvil.name'))
            ->assertSee('Pre-release scaffold. Nothing here is installable yet.');
    }

    public function test_the_home_page_follows_a_changed_product_name(): void
    {
        config(['anvil.name' => 'Studio Ledger']);

        $this->get('/')
            ->assertOk()
            ->assertSee('Studio Ledger');
    }

    public function test_the_home_page_has_no_inline_styles(): void
    {
        $this->get('/')
            ->assertOk()
            ->assertDontSee('<style', false)
            ->assertDontSee(' style=', false);
    }
}
