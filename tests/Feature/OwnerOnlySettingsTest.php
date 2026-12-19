<?php

namespace Tests\Feature;

use Anvil\Platform\Branding;
use Anvil\Platform\SettingsStore;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\RunsOnEngines;
use Tests\TestCase;

/**
 * Settings > Export and Settings > Branding are for the owner only, as Backups
 * and Updates are: an export holds the whole database, password hashes
 * included, and the branding is what everyone sees.
 *
 * The owner is the first account (see Anvil\Platform\Support\Owner), so these
 * tests save two accounts: id 1, the owner, and id 2.
 */
class OwnerOnlySettingsTest extends TestCase
{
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

        app(SettingsStore::class)->write(['business' => ['name' => 'Test Studio', 'address' => '1 Test Lane']]);
    }

    /** @return array<string, array{string, string}> */
    public static function ownerOnlyRoutes(): array
    {
        return [
            'the Branding page' => ['get', '/settings/branding'],
            'the business name and address' => ['post', '/settings/branding/business'],
            'a new logo' => ['post', '/settings/branding/logo'],
            'removing the logo' => ['delete', '/settings/branding/logo'],
            'the accent color' => ['post', '/settings/branding/accent'],
            'the Export page' => ['get', '/settings/export'],
            'downloading an export' => ['post', '/settings/export'],
        ];
    }

    #[DataProvider('ownerOnlyRoutes')]
    public function test_a_second_account_is_told_no_and_nothing_happens(string $method, string $address): void
    {
        $this->actingAs($this->other);

        $this->{$method}($address, ['name' => 'Changed', 'address' => 'Elsewhere', 'accent' => '#c0392b'])->assertForbidden();

        $this->assertSame(['name' => 'Test Studio', 'address' => '1 Test Lane'], app(SettingsStore::class)->business());
        $this->assertNull(app(Branding::class)->accent());
        $this->assertDirectoryDoesNotExist($this->dataDirectory().DIRECTORY_SEPARATOR.'exports');
    }

    public function test_every_export_and_branding_route_is_on_the_list(): void
    {
        $listed = array_map(static fn (array $route): string => strtoupper($route[0]).' '.ltrim($route[1], '/'), array_values(self::ownerOnlyRoutes()));
        $found = [];

        foreach (app('router')->getRoutes() as $route) {
            if (str_starts_with($route->uri(), 'settings/branding') || str_starts_with($route->uri(), 'settings/export')) {
                foreach (array_diff($route->methods(), ['HEAD']) as $method) {
                    $found[] = $method.' '.$route->uri();
                }
            }
        }

        sort($listed);
        sort($found);

        $this->assertSame($listed, $found, 'a Branding or Export route is not covered by the owner-only test');
    }

    public function test_the_owner_may_use_both_pages(): void
    {
        $this->actingAs($this->owner);

        $this->get('/settings/branding')->assertOk();
        $this->get('/settings/export')->assertOk();
        $this->post('/settings/branding/accent', ['accent' => '#c0392b'])->assertRedirect();

        $this->assertSame('#c0392b', app(Branding::class)->accent());
    }

    public function test_the_gates_are_the_owners(): void
    {
        foreach (['manage-export', 'manage-branding'] as $gate) {
            $this->assertTrue(Gate::has($gate), $gate.' is not defined');
            $this->assertTrue(Gate::forUser($this->owner)->allows($gate));
            $this->assertFalse(Gate::forUser($this->other)->allows($gate));
        }
    }

    public function test_only_the_owner_sees_the_links_in_the_settings_list(): void
    {
        $this->actingAs($this->owner);
        $html = $this->get('/settings/about')->assertOk()->getContent();

        $this->assertStringContainsString('href="'.route('branding.edit').'"', $html);
        $this->assertStringContainsString('href="'.route('export.show').'"', $html);

        $this->actingAs($this->other);
        $html = $this->get('/settings/about')->assertOk()->getContent();

        $this->assertStringNotContainsString(route('branding.edit'), $html);
        $this->assertStringNotContainsString(route('export.show'), $html);
    }

    public function test_a_signed_out_visitor_is_still_sent_to_sign_in(): void
    {
        auth()->logout();

        $this->get('/settings/branding')->assertRedirect(route('login'));
        $this->get('/settings/export')->assertRedirect(route('login'));
    }

    public function test_the_logo_itself_stays_open_because_the_sign_in_page_shows_it(): void
    {
        $this->actingAs($this->other);

        // No logo is saved here, so it is "not found", not "forbidden".
        $this->get('/branding/logo')->assertNotFound();
    }
}
