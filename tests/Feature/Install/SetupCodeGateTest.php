<?php

namespace Tests\Feature\Install;

use Anvil\Platform\SetupCode;
use Illuminate\Support\Facades\Log;
use Tests\Concerns\StartsUninstalled;
use Tests\Support\AssertsStrictMarkup;
use Tests\TestCase;

/**
 * The setup code: no step of setup opens until it has been entered, so whoever
 * reaches an unfinished site first cannot set it up for themselves.
 */
class SetupCodeGateTest extends TestCase
{
    use AssertsStrictMarkup;
    use StartsUninstalled;

    private function code(): string
    {
        return app(SetupCode::class)->current();
    }

    public function test_the_welcome_page_asks_for_the_code_and_makes_one(): void
    {
        $code = app(SetupCode::class);
        $this->assertNull($code->read());

        $response = $this->get(route('install.welcome'))
            ->assertOk()
            ->assertSee('Enter the setup code')
            ->assertSee('setup-code.txt')
            ->assertSee('php artisan anvil:setup-code')
            ->assertSee('name="code"', false)
            ->assertDontSee('Start setup');

        $this->assertStrictMarkup($response->getContent(), 'welcome with the code form');

        // Visiting the page made the code, and the page does not show it.
        $this->assertNotNull($code->read());
        $response->assertDontSee($code->read());
    }

    public function test_the_page_names_only_the_file_when_the_data_folder_is_elsewhere(): void
    {
        // The test data folder is outside the application folder, as ANVIL_DATA_DIR allows.
        $this->get(route('install.welcome'))
            ->assertSee('<code>setup-code.txt</code> in this site', false)
            ->assertSee('ANVIL_DATA_DIR')
            ->assertDontSee($this->dataDirectory());
    }

    public function test_the_page_gives_the_path_from_the_application_folder_when_the_data_folder_is_inside_it(): void
    {
        // A throwaway data folder inside the application, under the folder kept for tests.
        $relative = 'storage/framework/testing/anvil-code-'.bin2hex(random_bytes(4));
        $folder = base_path(str_replace('/', DIRECTORY_SEPARATOR, $relative));
        config(['anvil.data_dir' => $folder]);

        try {
            $this->get(route('install.welcome'))
                ->assertSee('<code>'.$relative.'/setup-code.txt</code>, inside the folder that holds this site', false)
                ->assertDontSee(base_path());
        } finally {
            @unlink($folder.DIRECTORY_SEPARATOR.'setup-code.txt');
            @rmdir($folder);
        }
    }

    public function test_every_step_is_closed_without_the_code(): void
    {
        foreach (['install.database', 'install.owner', 'install.business', 'install.chart', 'install.done'] as $route) {
            $this->get(route($route))->assertRedirect(route('install.welcome'));
        }

        foreach (['install.database.store', 'install.database.test', 'install.owner.store', 'install.business.store', 'install.chart.store', 'install.finish'] as $route) {
            $this->post(route($route), ['driver' => 'sqlite', 'file' => 'x.sqlite'])->assertRedirect(route('install.welcome'));
        }

        $this->assertNull(session('install.steps'));
    }

    public function test_a_wrong_code_is_refused_and_an_empty_one_is_asked_for(): void
    {
        $this->code();

        $this->post(route('install.unlock'), ['code' => 'AAAA-BBBB-CCCC-DDDD'])->assertRedirect(route('install.welcome'));
        $this->get(route('install.welcome'))->assertSee('That is not the setup code. Check it and try again.');
        $this->get(route('install.database'))->assertRedirect(route('install.welcome'));

        $this->post(route('install.unlock'), ['code' => ''])->assertRedirect(route('install.welcome'));
        $this->get(route('install.welcome'))->assertSee('Enter the setup code.');

        $this->post(route('install.unlock'), ['code' => str_repeat('A', 100)])->assertRedirect(route('install.welcome'));
        $this->post(route('install.unlock'), ['code' => ['an', 'array']])->assertRedirect(route('install.welcome'));
        $this->get(route('install.database'))->assertRedirect(route('install.welcome'));
    }

    public function test_the_right_code_opens_setup_for_this_session(): void
    {
        $code = $this->code();

        $this->post(route('install.unlock'), ['code' => strtolower(str_replace('-', ' ', $code))])
            ->assertRedirect(route('install.database'));

        $this->get(route('install.database'))->assertOk();
        $this->get(route('install.welcome'))->assertOk()->assertSee('Start setup')->assertDontSee('name="code"', false);

        // The session remembers a fingerprint, never the code.
        $this->assertStringNotContainsString(str_replace('-', '', $code), json_encode(app('session.store')->all()));
        $this->assertStringNotContainsString($code, json_encode(app('session.store')->all()));
    }

    public function test_the_desktop_link_opens_setup_and_drops_the_code_from_the_address(): void
    {
        $code = $this->code();

        $this->get(route('install.unlock.link', ['code' => $code]))->assertRedirect(route('install.database'));
        $this->get(route('install.database'))->assertOk();
    }

    public function test_a_wrong_desktop_link_goes_to_the_welcome_page(): void
    {
        $this->code();

        $this->get(route('install.unlock.link', ['code' => 'nope']))->assertRedirect(route('install.welcome'));
        $this->get(route('install.unlock.link'))->assertRedirect(route('install.welcome'));
        $this->get(route('install.database'))->assertRedirect(route('install.welcome'));
    }

    public function test_entering_the_code_starts_a_new_session(): void
    {
        $code = $this->code();
        $before = app('session.store')->getId();

        $this->post(route('install.unlock'), ['code' => $code]);

        $this->assertNotSame($before, app('session.store')->getId());
    }

    public function test_a_new_code_closes_setup_again(): void
    {
        $code = app(SetupCode::class);
        $this->post(route('install.unlock'), ['code' => $code->current()]);
        $this->get(route('install.database'))->assertOk();

        // Someone with the files made a new code: the old one no longer counts.
        $code->forget();
        $code->current();

        $this->get(route('install.database'))->assertRedirect(route('install.welcome'));
    }

    public function test_only_five_tries_a_minute_are_allowed(): void
    {
        $this->code();

        for ($i = 0; $i < 5; $i++) {
            $this->post(route('install.unlock'), ['code' => 'AAAA-BBBB-CCCC-DDD'.$i])->assertRedirect(route('install.welcome'));
        }

        $this->post(route('install.unlock'), ['code' => $this->code()])->assertStatus(429);
        $this->get(route('install.unlock.link', ['code' => $this->code()]))->assertStatus(429);

        // The welcome page itself still opens.
        $this->get(route('install.welcome'))->assertOk();
    }

    public function test_the_code_is_never_logged(): void
    {
        $path = $this->dataDirectory().DIRECTORY_SEPARATOR.'captured.log';
        config([
            'logging.default' => 'captured',
            'logging.channels.captured' => ['driver' => 'single', 'path' => $path, 'level' => 'debug'],
        ]);
        $this->beforeApplicationDestroyed(static fn () => Log::forgetChannel('captured'));

        $code = $this->code();
        $this->post(route('install.unlock'), ['code' => 'WRONG-CODE']);
        $this->post(route('install.unlock'), ['code' => $code]);
        $this->get(route('install.unlock.link', ['code' => $code]));

        $logged = is_file($path) ? (string) file_get_contents($path) : '';
        $this->assertStringNotContainsString($code, $logged);
        $this->assertStringNotContainsString(str_replace('-', '', $code), $logged);
    }
}
