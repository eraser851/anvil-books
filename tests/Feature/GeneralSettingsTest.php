<?php

namespace Tests\Feature;

use Anvil\Core\Clock;
use Anvil\Platform\SettingsStore;
use App\Models\User;
use Carbon\CarbonImmutable;
use DateTimeZone;
use DOMXPath;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\AssertsStrictMarkup;
use Tests\TestCase;

/**
 * Settings > General: the install's time zone, for the owner only (it changes
 * what "today" is for everyone). The list is every zone PHP knows, as cities
 * grouped by region, with the time it is there now under it.
 *
 * The owner is the first account (see Anvil\Platform\Support\Owner), so these
 * tests save two accounts: id 1, the owner, and id 2.
 */
class GeneralSettingsTest extends TestCase
{
    use AssertsStrictMarkup;
    use RunsOnEngines;

    private User $owner;

    private User $other;

    protected function setUp(): void
    {
        parent::setUp();

        foreach ([[1, 'Olive Owner', 'olive@example.test'], [2, 'Sam Second', 'sam2@example.test']] as [$id, $name, $email]) {
            DB::table('users')->insert(['id' => $id, 'name' => $name, 'email' => $email, 'password' => Hash::make('A long enough password')]);
        }

        $this->owner = User::query()->findOrFail(1);
        $this->other = User::query()->findOrFail(2);

        app(SettingsStore::class)->write([
            'database' => ['driver' => 'sqlite', 'file' => 'books.sqlite'],
            'business' => ['name' => 'Test Studio', 'address' => '1 Test Lane'],
            'chart_of_accounts' => 'template',
        ]);

        $this->actingAs($this->owner);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_the_page_lists_every_time_zone_php_knows_grouped_by_region(): void
    {
        $html = $this->get('/settings/general')->assertOk()->getContent();
        $xpath = new DOMXPath($this->loadHtml($html));

        $values = [];

        foreach ($xpath->query('//select[@id="field-timezone"][@name="timezone"]//option') as $option) {
            $values[] = $option->getAttribute('value');
        }

        $known = DateTimeZone::listIdentifiers();
        sort($known);
        $listed = $values;
        sort($listed);

        $this->assertSame($known, $listed, 'the list is PHP\'s own, with nothing left out and nothing twice');
        $this->assertGreaterThan(300, count($values));

        // Cities, with the everyday name where there is one, under a region's heading.
        $chicago = $xpath->query('//select[@id="field-timezone"]/optgroup[@label="North and South America"]/option[@value="America/Chicago"]');
        $this->assertSame(1, $chicago->length);
        $this->assertSame('Chicago (Central Time)', trim($chicago->item(0)->textContent));
        $this->assertSame('London', trim($xpath->query('//optgroup[@label="Europe"]/option[@value="Europe/London"]')->item(0)->textContent));
        $this->assertSame('Knox, Indiana', trim($xpath->query('//option[@value="America/Indiana/Knox"]')->item(0)->textContent));
        $this->assertSame('Universal Time (UTC)', trim($xpath->query('//optgroup[@label="Other"]/option[@value="UTC"]')->item(0)->textContent));
        $this->assertSame(0, $xpath->query('//select[@id="field-timezone"]/option')->length, 'every zone sits under a heading');
    }

    public function test_an_install_with_no_time_zone_yet_shows_utc_chosen(): void
    {
        $html = $this->get('/settings/general')->assertOk()->getContent();
        $xpath = new DOMXPath($this->loadHtml($html));

        $chosen = $xpath->query('//select[@id="field-timezone"]//option[@selected]');
        $this->assertSame(1, $chosen->length);
        $this->assertSame('UTC', $chosen->item(0)->getAttribute('value'));
    }

    public function test_saving_a_time_zone_keeps_it_in_settings_json_and_changes_nothing_else(): void
    {
        $before = app(SettingsStore::class)->read();

        $this->post('/settings/general', ['timezone' => 'America/Chicago'])
            ->assertRedirect(route('general.edit'))
            ->assertSessionHas('status', 'Time zone saved: Chicago (Central Time).');

        $after = app(SettingsStore::class)->read();

        $this->assertSame('America/Chicago', $after['timezone']);
        unset($after['timezone']);
        $this->assertSame($before, $after, 'the database section and every other field come back as they were');
        $this->assertSame('America/Chicago', Clock::zone());
        $this->assertSame('UTC', config('app.timezone'), 'stored timestamps stay in UTC');
    }

    public function test_the_page_shows_the_time_there_now_at_11_pm_in_chicago(): void
    {
        app(SettingsStore::class)->updateTimezone('America/Chicago');
        Carbon::setTestNow(CarbonImmutable::parse('2026-11-11 05:00:00', 'UTC'));

        $html = $this->get('/settings/general')->assertOk()->getContent();
        $xpath = new DOMXPath($this->loadHtml($html));

        $this->assertSame('America/Chicago', $xpath->query('//select[@id="field-timezone"]//option[@selected]')->item(0)->getAttribute('value'));
        $this->assertSame('There it is now 11:00 PM on Tuesday, November 10, 2026.', trim(preg_replace('/\s+/', ' ', $xpath->query('//p[@class="now-line"]')->item(0)->textContent)));
        $this->assertStringContainsString('Entries already saved keep their dates.', $html);
        $this->assertStringNotContainsString('Owner only', $html, 'the whole page is the owner\'s, so no badge says it');
        $this->assertStrictMarkup($html, 'Settings > General');
    }

    /** @return array<string, array{mixed}> */
    public static function refusedZones(): array
    {
        return [
            'nothing' => [''],
            'a zone PHP does not know' => ['Mars/Olympus'],
            'the wrong case' => ['america/chicago'],
            'an offset' => ['+05:00'],
            'a list' => [['America/Chicago']],
        ];
    }

    #[DataProvider('refusedZones')]
    public function test_a_time_zone_that_is_not_on_the_list_is_refused_and_the_field_says_so(mixed $zone): void
    {
        app(SettingsStore::class)->updateTimezone('Europe/Paris');

        $this->from('/settings/general')
            ->post('/settings/general', ['timezone' => $zone])
            ->assertRedirect('/settings/general')
            ->assertSessionHasErrors(['timezone' => 'Choose a time zone from the list.']);

        $this->assertSame('Europe/Paris', app(SettingsStore::class)->timezone());

        $html = $this->followingRedirects()->from('/settings/general')->post('/settings/general', ['timezone' => $zone])->assertOk()->getContent();
        $xpath = new DOMXPath($this->loadHtml($html));
        $select = $xpath->query('//select[@id="field-timezone"]')->item(0);

        $this->assertSame('Europe/Paris', $xpath->query('//select[@id="field-timezone"]//option[@selected]')->item(0)->getAttribute('value'));
        $this->assertSame('true', $select->getAttribute('aria-invalid'));
        $this->assertStringContainsString('field-timezone-error', $select->getAttribute('aria-describedby'));
        $this->assertSame('Choose a time zone from the list.', trim($xpath->query('//*[@id="field-timezone-error"]')->item(0)->textContent));
        $this->assertSame('#field-timezone', $xpath->query('//div[@role="alert"]//a')->item(0)->getAttribute('href'));
    }

    public function test_a_settings_file_that_cannot_be_read_is_left_as_it_is(): void
    {
        file_put_contents(app(SettingsStore::class)->path(), '{ this is not json');

        $this->from('/settings/general')
            ->post('/settings/general', ['timezone' => 'America/Chicago'])
            ->assertRedirect('/settings/general')
            ->assertSessionHasErrors('timezone');

        $this->assertSame('{ this is not json', file_get_contents(app(SettingsStore::class)->path()));
    }

    public function test_a_second_account_is_told_no_and_nothing_changes(): void
    {
        $this->actingAs($this->other);

        $this->get('/settings/general')->assertForbidden();
        $this->post('/settings/general', ['timezone' => 'America/Chicago'])->assertForbidden();

        $this->assertNull(app(SettingsStore::class)->timezone());
        $this->assertTrue(Gate::has('manage-general'));
        $this->assertTrue(Gate::forUser($this->owner)->allows('manage-general'));
        $this->assertFalse(Gate::forUser($this->other)->allows('manage-general'));
    }

    public function test_a_signed_out_visitor_is_sent_to_sign_in(): void
    {
        auth()->logout();

        $this->get('/settings/general')->assertRedirect(route('login'));
        $this->post('/settings/general', ['timezone' => 'America/Chicago'])->assertRedirect(route('login'));
    }

    public function test_general_comes_first_in_the_settings_list_for_the_owner_only(): void
    {
        $html = $this->get('/settings/about')->assertOk()->getContent();
        $xpath = new DOMXPath($this->loadHtml($html));
        $links = [];

        foreach ($xpath->query('//nav[@aria-label="Settings"]//a') as $link) {
            $links[] = trim($link->textContent);
        }

        $this->assertSame('General', $links[0]);
        $this->assertSame('About', end($links));

        $this->actingAs($this->other);
        $html = $this->get('/settings/about')->assertOk()->getContent();

        $this->assertStringNotContainsString(route('general.edit'), $html);
    }
}
