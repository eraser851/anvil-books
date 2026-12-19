<?php

namespace Tests\Feature;

use Anvil\Platform\SettingsStore;
use App\Ledger\StarterChart;
use Illuminate\Support\Facades\Route;
use Tests\Concerns\RunsOnEngines;
use Tests\TestCase;

/**
 * Home, the first page after signing in, as the approved 0.6 mockups draw it for a
 * new install: where the books stand, then three first steps. A step's button shows
 * only once its page exists.
 */
class HomePageTest extends TestCase
{
    use RunsOnEngines;

    public function test_the_home_page_shows_the_configured_product_name(): void
    {
        $this->get('/')
            ->assertOk()
            ->assertSee(config('anvil.name'))
            ->assertSee('<h1>Home</h1>', false);
    }

    public function test_a_new_install_sees_where_the_books_stand_and_the_three_first_steps(): void
    {
        $html = $this->get('/')
            ->assertOk()
            ->assertSee('Setup is done. Three steps start the books.')
            ->assertSeeInOrder(['Entries', 'None yet', 'Nothing is posted until you choose Post'])
            ->assertSeeInOrder(['Chart of accounts', 'No accounts yet'])
            ->assertSeeInOrder(['Closed through', 'Nothing closed yet', 'You close the books at a month end'])
            ->assertSeeInOrder(['Start your books', 'Enter your opening balances', 'Add your customers and vendors', 'Post your first journal entry'])
            ->getContent();

        $this->assertStringContainsString('<ol class="steps-list">', $html);
        $this->assertStringContainsString('<strong class="word">None yet</strong>', $html);
    }

    public function test_the_chart_started_at_setup_is_counted(): void
    {
        app(StarterChart::class)->start('template');

        $this->get('/')->assertOk()->assertSeeInOrder(['Chart of accounts', (string) count(StarterChart::STANDARD), 'accounts, ready to use']);
    }

    public function test_no_step_links_to_a_page_that_does_not_exist_yet(): void
    {
        foreach (['opening', 'contacts', 'journal.create'] as $route) {
            $this->assertFalse(Route::has($route), "{$route} exists now: Home should link to it");
        }

        $this->get('/')
            ->assertOk()
            ->assertDontSee('>Opening balances</a>', false)
            ->assertDontSee('>Contacts</a>', false)
            ->assertDontSee('>New journal entry</a>', false)
            ->assertSee('Each step gets its button when its page is ready.');
    }

    public function test_a_step_gets_its_button_once_its_page_exists(): void
    {
        Route::get('/_test/contacts', fn () => 'contacts')->name('contacts');
        Route::getRoutes()->refreshNameLookups();

        $this->get('/')
            ->assertOk()
            ->assertSee('href="'.url('/_test/contacts').'">Contacts</a>', false)
            ->assertDontSee('>Opening balances</a>', false);
    }

    public function test_the_business_name_from_setup_is_in_the_top_line(): void
    {
        app(SettingsStore::class)->write(['business' => ['name' => 'Harbor Light Studio', 'address' => null]]);

        $this->get('/')->assertOk()->assertSee('<p class="organization">Harbor Light Studio</p>', false);
    }

    public function test_the_rail_says_who_is_signed_in_and_offers_signing_out(): void
    {
        $this->get('/')
            ->assertOk()
            ->assertSee('Signed in as </span>Sam Signed-In', false)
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
