<?php

namespace Tests\Feature;

use Anvil\Platform\SettingsStore;
use Tests\TestCase;

/**
 * The home page, the first page after signing in.
 */
class HomePageTest extends TestCase
{
    public function test_the_home_page_shows_the_configured_product_name(): void
    {
        $this->get('/')
            ->assertOk()
            ->assertSee(config('anvil.name'))
            ->assertSee('You are signed in as Sam Signed-In.')
            ->assertSee('Clients, invoices, payments and the rest of the bookkeeping arrive in later versions.');
    }

    public function test_the_heading_is_the_business_name_from_setup(): void
    {
        app(SettingsStore::class)->write(['business' => ['name' => 'Harbor Light Studio', 'address' => null]]);

        $this->get('/')->assertOk()->assertSee('<h1>Harbor Light Studio</h1>', false);
    }

    public function test_the_sidebar_says_who_is_signed_in_and_offers_signing_out(): void
    {
        $this->get('/')
            ->assertOk()
            ->assertSee('Signed in as Sam Signed-In')
            ->assertSee('action="'.route('logout').'"', false)
            ->assertSee('Sign out');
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
