<?php

namespace Tests\Feature\Install;

use Anvil\Platform\ConnectionTester;
use Anvil\Platform\SetupCode;
use Illuminate\Support\Facades\Route;
use RuntimeException;
use Tests\Concerns\RunsOnEngines;
use Tests\Concerns\StartsUninstalled;
use Tests\Support\AssertsStrictMarkup;
use Tests\Support\FakeConnectionTester;
use Tests\Support\WalksTheSetupWizard;
use Tests\TestCase;

/**
 * What keeps an unfinished site safe: no debug page during setup, a plain page
 * when there is no application key, rate limits, and the setup code removed
 * once setup has finished.
 */
class InstallSafetyTest extends TestCase
{
    use AssertsStrictMarkup;
    use RunsOnEngines;
    use StartsUninstalled;
    use WalksTheSetupWizard;

    public function test_an_error_during_setup_never_shows_the_debug_page(): void
    {
        config(['app.debug' => true]);

        Route::middleware('web')->post('/install/explode', static function (): never {
            throw new RuntimeException('typed-value-that-must-not-show');
        });

        $response = $this->post('/install/explode', ['password' => 'typed-value-that-must-not-show']);

        $response->assertStatus(500);
        $response->assertDontSee('typed-value-that-must-not-show');
        $response->assertDontSee('RuntimeException');
        $this->assertFalse(config('app.debug'));
    }

    public function test_without_an_application_key_setup_explains_instead_of_failing(): void
    {
        config(['app.key' => '']);

        foreach (['/install', '/install/database', '/', '/login'] as $address) {
            $response = $this->get($address);

            $response->assertStatus(503);
            $response->assertSee('Setup cannot start yet');
            $response->assertSee('APP_KEY');
            $this->assertStrictMarkup($response->getContent(), 'no-key page');
        }

        // The health check still answers.
        $this->get('/up')->assertOk();
    }

    public function test_the_connection_test_is_limited_to_six_a_minute(): void
    {
        $this->app->instance(ConnectionTester::class, FakeConnectionTester::failing());

        for ($i = 0; $i < 6; $i++) {
            $this->post(route('install.database.test'), $this->serverAnswers())->assertRedirect(route('install.database'));
        }

        $this->post(route('install.database.test'), $this->serverAnswers())->assertStatus(429);

        // The rest of the step still works.
        $this->post(route('install.database.store'), $this->sqliteAnswers())->assertRedirect(route('install.owner'));
    }

    public function test_the_setup_pages_are_limited_to_sixty_a_minute(): void
    {
        // One request was used to enter the code.
        for ($i = 0; $i < 59; $i++) {
            $this->get(route('install.database'))->assertOk();
        }

        $this->get(route('install.database'))->assertStatus(429);
        $this->get(route('install.welcome'))->assertStatus(429);
    }

    public function test_finishing_setup_deletes_the_setup_code(): void
    {
        $code = app(SetupCode::class);
        $this->assertNotNull($code->read());

        $this->completeEverySetupStep();
        $this->post(route('install.finish'))->assertRedirect(route('login'));

        $this->assertFileDoesNotExist($code->path());
    }
}
