<?php

namespace Tests\Feature\Install;

use Anvil\Core\Clock;
use Anvil\Platform\SettingsStore;
use DateTimeZone;
use DOMXPath;
use Tests\Concerns\RunsOnEngines;
use Tests\Concerns\StartsUninstalled;
use Tests\Support\AssertsStrictMarkup;
use Tests\Support\WalksTheSetupWizard;
use Tests\TestCase;

/**
 * The setup wizard asks for the install's time zone on the "Your business" step,
 * as one more field. The page script starts the list at the browser's own zone;
 * without JavaScript it starts at UTC and the hint asks for a choice. The answer
 * is saved as "timezone" in settings.json when setup finishes.
 */
class InstallTimezoneTest extends TestCase
{
    use AssertsStrictMarkup;
    use RunsOnEngines;
    use StartsUninstalled;
    use WalksTheSetupWizard;

    private function toTheBusinessStep(): void
    {
        $this->post(route('install.database.store'), $this->sqliteAnswers())->assertRedirect(route('install.owner'));
        $this->post(route('install.owner.store'), $this->ownerAnswers())->assertRedirect(route('install.business'));
    }

    public function test_without_javascript_the_list_starts_at_utc_and_the_hint_asks_for_a_choice(): void
    {
        $this->toTheBusinessStep();

        $html = $this->get(route('install.business'))->assertOk()->getContent();
        $xpath = new DOMXPath($this->loadHtml($html));
        $select = $xpath->query('//select[@id="field-timezone"][@name="timezone"]')->item(0);

        $this->assertNotNull($select, 'the business step has no time zone list');
        $this->assertSame('field-timezone-help', trim($select->getAttribute('aria-describedby')));
        $this->assertSame('Time zone', trim($xpath->query('//label[@for="field-timezone"]')->item(0)->textContent));

        $chosen = $xpath->query('//select[@id="field-timezone"]//option[@selected]');
        $this->assertSame(1, $chosen->length);
        $this->assertSame('UTC', $chosen->item(0)->getAttribute('value'));

        $this->assertSame(
            'Choose the time zone the business keeps. It decides what "today" means. You can change it later in Settings › General.',
            trim($xpath->query('//*[@id="field-timezone-help"]')->item(0)->textContent),
        );

        // The whole of PHP's list, as in Settings > General.
        $this->assertSame(count(DateTimeZone::listIdentifiers()), $xpath->query('//select[@id="field-timezone"]//option')->length);
        $this->assertStrictMarkup($html, 'the business step');
    }

    public function test_the_page_script_is_asked_to_propose_the_browsers_zone_only_until_one_is_chosen(): void
    {
        $this->toTheBusinessStep();

        $html = $this->get(route('install.business'))->assertOk()->getContent();
        $xpath = new DOMXPath($this->loadHtml($html));
        $select = $xpath->query('//select[@id="field-timezone"]')->item(0);

        $this->assertTrue($select->hasAttribute('data-timezone-propose'));
        $this->assertStringContainsString('Taken from this browser: {zone}.', $select->getAttribute('data-timezone-proposed'));
        $this->assertTrue($xpath->query('//*[@id="field-timezone-help"]')->item(0)->hasAttribute('data-timezone-help'));

        // Once the step is done, coming back shows the choice and the script leaves it alone.
        $this->post(route('install.business.store'), [...$this->businessAnswers(), 'timezone' => 'America/Denver'])->assertRedirect(route('install.currency'));

        $html = $this->get(route('install.business'))->assertOk()->getContent();
        $xpath = new DOMXPath($this->loadHtml($html));
        $select = $xpath->query('//select[@id="field-timezone"]')->item(0);

        $this->assertFalse($select->hasAttribute('data-timezone-propose'));
        $this->assertSame('America/Denver', $xpath->query('//select[@id="field-timezone"]//option[@selected]')->item(0)->getAttribute('value'));
    }

    public function test_the_chosen_time_zone_is_on_the_review_page_and_saved_when_setup_finishes(): void
    {
        $this->toTheBusinessStep();
        $this->post(route('install.business.store'), [...$this->businessAnswers(), 'timezone' => 'America/Chicago'])->assertRedirect(route('install.currency'));
        $this->completeCurrencyAndFiscalYear();
        $this->post(route('install.chart.store'), $this->chartAnswers())->assertRedirect(route('install.done'));

        $review = $this->get(route('install.done'))->assertOk()->getContent();
        $xpath = new DOMXPath($this->loadHtml($review));
        $row = $xpath->query('//tr[th[normalize-space()="Time zone"]]/td');

        $this->assertSame(1, $row->length);
        $this->assertSame('Chicago (Central Time)', trim($row->item(0)->textContent));

        $this->post(route('install.finish'))->assertRedirect(route('login'));

        $saved = app(SettingsStore::class)->read();

        $this->assertSame(['database', 'business', 'timezone', 'currency', 'fiscal_year_start_month', 'chart_of_accounts'], array_keys($saved));
        $this->assertSame('America/Chicago', $saved['timezone']);
        $this->assertSame(['name' => 'Test Studio', 'address' => "1 Test Lane\nTestville"], $saved['business'], 'the time zone is its own field, not part of the business');
        $this->assertSame('America/Chicago', Clock::zone());
    }

    public function test_a_form_that_sends_no_time_zone_is_on_utc(): void
    {
        $this->completeEverySetupStep();
        $this->post(route('install.finish'))->assertRedirect(route('login'));

        $this->assertSame('UTC', app(SettingsStore::class)->read()['timezone']);
        $this->assertSame('UTC', Clock::zone());
    }

    public function test_a_time_zone_that_is_not_on_the_list_is_refused_with_the_field_marked(): void
    {
        $this->toTheBusinessStep();

        $html = $this->followingRedirects()
            ->from(route('install.business'))
            ->post(route('install.business.store'), [...$this->businessAnswers(), 'timezone' => 'Mars/Olympus'])
            ->assertOk()
            ->getContent();

        $xpath = new DOMXPath($this->loadHtml($html));
        $select = $xpath->query('//select[@id="field-timezone"]')->item(0);

        $this->assertSame('true', $select->getAttribute('aria-invalid'));
        $this->assertStringContainsString('field-timezone-error', $select->getAttribute('aria-describedby'));
        $this->assertSame('Choose a time zone from the list.', trim($xpath->query('//*[@id="field-timezone-error"]')->item(0)->textContent));
        $this->assertSame('#field-timezone', $xpath->query('//div[@role="alert"]//a')->item(0)->getAttribute('href'));

        // The step is not done.
        $this->get(route('install.chart'))->assertRedirect(route('install.business'));
    }
}
