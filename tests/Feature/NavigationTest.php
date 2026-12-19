<?php

namespace Tests\Feature;

use App\Support\Navigation;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * The rail (F25 mockups): Home, Journal, Accounts, Contacts, Reports, Close the
 * books, then Settings at its foot. A destination is listed only once its page
 * exists, so the rail never links to a page that is not built.
 */
class NavigationTest extends TestCase
{
    public function test_today_the_rail_lists_home_and_settings_only(): void
    {
        $this->assertSame(['Home'], array_column((new Navigation)->destinations(), 'label'));
        $this->assertSame('Settings', (new Navigation)->settings()['label']);

        $html = $this->get('/')->assertOk()->getContent();

        foreach (['>Journal<', '>Accounts<', '>Contacts<', '>Reports<', '>Close the books<'] as $missing) {
            $this->assertStringNotContainsString($missing, $html);
        }

        $this->assertMatchesRegularExpression('~<a href="'.preg_quote(url('/'), '~').'"\s+aria-current="page"~', $html);
    }

    public function test_a_destination_appears_once_its_page_exists_in_the_mockups_order(): void
    {
        Route::get('/_test/reports', fn () => 'reports')->name('reports');
        Route::get('/_test/journal', fn () => 'journal')->name('journal');
        Route::getRoutes()->refreshNameLookups();

        $this->assertSame(['Home', 'Journal', 'Reports'], array_column((new Navigation)->destinations(), 'label'));
        $this->get('/')->assertOk()->assertSeeInOrder(['>Home<', '>Journal<', '>Reports<', '>Settings<'], false);
    }

    public function test_settings_is_current_on_every_settings_page_and_lists_its_pages(): void
    {
        $html = $this->get('/settings/appearance')
            ->assertOk()
            ->assertSee('<nav class="on-this-page settings-nav" aria-label="Settings">', false)
            ->assertSeeInOrder(['Appearance', 'Design system', 'About'])
            ->assertDontSee('>Backups<', false)
            ->getContent();

        // The rail's Settings link is the current item, and so is Appearance in the list.
        $this->assertMatchesRegularExpression('~<a href="'.preg_quote(route('about.show'), '~').'"\s+aria-current="page"~', $html);
        $this->assertMatchesRegularExpression('~<a href="'.preg_quote(route('appearance.edit'), '~').'"\s+aria-current="page"~', $html);
        $this->assertTrue((new Navigation)->onSettingsPage());
    }

    public function test_home_has_no_settings_list(): void
    {
        $this->get('/')->assertOk()->assertDontSee('settings-nav', false);
    }
}
