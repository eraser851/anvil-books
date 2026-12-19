<?php

namespace Tests\Feature;

use Anvil\Platform\SettingsStore;
use App\Ledger\StarterChart;
use App\Models\User;
use Tests\Concerns\RunsOnEngines;
use Tests\TestCase;

/**
 * Home, the first page after signing in, as the approved 0.6 mockups draw it for a
 * new install: where the books stand, then three first steps, each with its page's
 * button. Home with figures, once entries are posted, is in Books\HomeFiguresTest.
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

    public function test_each_step_links_to_its_page_and_the_pre_release_notice_is_gone(): void
    {
        // The ledger's pages are the owner's: the owner is the first person saved.
        $this->actingAs(User::query()->forceCreate(['id' => 1, 'name' => 'Owner', 'email' => 'owner@example.test', 'password' => 'not-a-real-hash']));

        $this->get('/')
            ->assertOk()
            ->assertSee('href="'.route('opening').'">Opening balances</a>', false)
            ->assertSee('href="'.route('contacts').'">Contacts</a>', false)
            ->assertSee('href="'.route('journal.create').'">New journal entry</a>', false)
            ->assertDontSee('Each step gets its button when its page is ready.')
            ->assertDontSee('Pre-release');
    }

    public function test_someone_who_is_not_the_owner_sees_the_steps_without_their_buttons(): void
    {
        $this->get('/')
            ->assertOk()
            ->assertSee('Enter your opening balances')
            ->assertDontSee('>Opening balances</a>', false)
            ->assertDontSee('>New journal entry</a>', false);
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
