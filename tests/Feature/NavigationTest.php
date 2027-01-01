<?php

namespace Tests\Feature;

use App\Support\Navigation;
use Illuminate\Support\Facades\Gate;
use Tests\TestCase;

/**
 * The rail (F25 mockups, with Sales second from the 0.7 mockups, Expenses third from the 0.8 ones and Bank fourth from the 0.9 ones): Home, Sales, Expenses, Bank,
 * Journal, Accounts, Contacts, Reports, Close the books, then Settings at its foot. The ledger's destinations are listed only to
 * someone its gate lets in (the owner).
 */
class NavigationTest extends TestCase
{
    /**
     * The person a test starts with has id 1 and is in no database. Whether that
     * counts as the owner depends on what the users table holds, and on a test
     * database shared with other tests an account 1 may be there. These two tests
     * are about someone who is not the owner, so they say so: every gate refuses.
     */
    private function nobodyIsTheOwner(): void
    {
        Gate::before(static fn (): bool => false);
    }

    public function test_someone_who_may_not_see_the_books_gets_home_and_settings_only(): void
    {
        $this->nobodyIsTheOwner();

        $this->assertSame(['Home'], array_column((new Navigation)->destinations(), 'label'));
        $this->assertSame('Settings', (new Navigation)->settings()['label']);

        $html = $this->get('/')->assertOk()->getContent();

        foreach (['>Sales<', '>Expenses<', '>Bank<', '>Journal<', '>Recurring<', '>Accounts<', '>Contacts<', '>Reports<', '>Close the books<'] as $missing) {
            $this->assertStringNotContainsString($missing, $html);
        }

        $this->assertMatchesRegularExpression('~<a href="'.preg_quote(url('/'), '~').'"\s+aria-current="page"~', $html);
    }

    public function test_the_owner_sees_every_destination_in_the_mockups_order(): void
    {
        // The ledger's gates are the owner's; here every gate allows.
        Gate::before(static fn (): bool => true);

        $this->assertSame(['Home', 'Sales', 'Expenses', 'Bank', 'Journal', 'Recurring', 'Accounts', 'Contacts', 'Reports', 'Close the books'], array_column((new Navigation)->destinations(), 'label'));
        $this->get('/')->assertOk()->assertSeeInOrder(['>Home<', '>Sales<', '>Expenses<', '>Bank<', '>Journal<', '>Recurring<', '>Accounts<', '>Contacts<', '>Reports<', '>Close the books<', '>Settings<'], false);
    }

    public function test_settings_is_current_on_every_settings_page_and_lists_its_pages(): void
    {
        $this->nobodyIsTheOwner();

        $html = $this->get('/settings/appearance')
            ->assertOk()
            ->assertSee('<nav class="on-this-page settings-nav" aria-label="Settings">', false)
            ->assertSeeInOrder(['Appearance', 'Design system', 'About'])
            ->assertDontSee('>Backups<', false)
            ->assertDontSee('>Invoicing<', false)
            ->getContent();

        // The rail's Settings link is the current item, and so is Appearance in the list.
        $this->assertMatchesRegularExpression('~<a href="'.preg_quote(route('about.show'), '~').'"\s+aria-current="page"~', $html);
        $this->assertMatchesRegularExpression('~<a href="'.preg_quote(route('appearance.edit'), '~').'"\s+aria-current="page"~', $html);
        $this->assertTrue((new Navigation)->onSettingsPage());
    }

    public function test_the_history_is_not_listed_or_opened_for_someone_who_may_not_see_the_books(): void
    {
        $this->nobodyIsTheOwner();

        $this->get('/settings/appearance')->assertOk()->assertDontSee('>History<', false);
        $this->get('/settings/history')->assertForbidden();
    }

    public function test_home_has_no_settings_list(): void
    {
        $this->get('/')->assertOk()->assertDontSee('settings-nav', false);
    }
}
