<?php

namespace Tests\Feature\Install;

use Anvil\Platform\ConnectionTester;
use Anvil\Platform\PdoConnectionTester;
use Illuminate\Support\Facades\Crypt;
use RuntimeException;
use Tests\Concerns\StartsUninstalled;
use Tests\Support\FakeConnectionTester;
use Tests\Support\WalksTheSetupWizard;
use Tests\TestCase;

/**
 * The database step: SQLite is the default, "Test connection" reports in plain
 * language, and the database password is never shown, logged or kept in plain text.
 */
class InstallDatabaseStepTest extends TestCase
{
    use StartsUninstalled;
    use WalksTheSetupWizard;

    private function fake(FakeConnectionTester $tester): FakeConnectionTester
    {
        $this->app->instance(ConnectionTester::class, $tester);

        return $tester;
    }

    public function test_sqlite_is_the_default_with_a_file_name_ready(): void
    {
        $this->get(route('install.database'))
            ->assertOk()
            ->assertSee('value="sqlite" checked', false)
            ->assertDontSee('value="mysql" checked', false)
            ->assertDontSee('value="mariadb" checked', false)
            ->assertSee('value="anvil.sqlite"', false);
    }

    public function test_the_page_offers_all_three_engines_and_a_test_button(): void
    {
        $this->get(route('install.database'))
            ->assertSee('SQLite')
            ->assertSee('MySQL')
            ->assertSee('MariaDB')
            ->assertSee('Test connection')
            ->assertSee(route('install.database.test'), false);
    }

    public function test_the_page_no_longer_says_the_choice_is_only_saved(): void
    {
        $this->get(route('install.database'))
            ->assertOk()
            ->assertDontSee('Saved for later')
            ->assertDontSee('keeps using the database named in its environment file')
            ->assertSee('Ports below 1024 are not accepted.');
    }

    public function test_a_port_below_1024_is_refused_for_saving_and_for_testing(): void
    {
        $this->app->instance(ConnectionTester::class, FakeConnectionTester::succeeding());

        foreach ([1, 22, 25, 80, 443, 1023] as $port) {
            $this->post(route('install.database.store'), [...$this->serverAnswers(), 'port' => (string) $port])
                ->assertSessionHasErrors(['port' => 'The port must be a number from 1024 to 65535. MySQL and MariaDB usually use 3306.']);
            $this->post(route('install.database.test'), [...$this->serverAnswers(), 'port' => (string) $port])
                ->assertSessionHasErrors('port');
        }

        $this->assertNull(session('install.steps.database'));
        $this->assertNull(session('connection'));

        $this->post(route('install.database.store'), [...$this->serverAnswers(), 'port' => '1024'])->assertRedirect(route('install.owner'));
        $this->assertSame(1024, session('install.steps.database.port'));
    }

    public function test_continuing_with_sqlite_keeps_the_file_name_only(): void
    {
        $this->post(route('install.database.store'), $this->sqliteAnswers())->assertRedirect(route('install.owner'));

        $this->assertSame(['driver' => 'sqlite', 'file' => 'books.sqlite'], session('install.steps.database'));
    }

    public function test_the_connection_test_is_not_used_for_sqlite(): void
    {
        $tester = $this->fake(FakeConnectionTester::succeeding());

        $this->post(route('install.database.test'), $this->sqliteAnswers())->assertRedirect(route('install.database'));

        $this->assertSame([], $tester->targets);
        $this->get(route('install.database'))->assertSee('SQLite needs no connection test.');
    }

    public function test_a_connection_test_that_works_says_so_and_gets_the_details(): void
    {
        $tester = $this->fake(FakeConnectionTester::succeeding('Connected. The server accepted these details.'));

        $this->post(route('install.database.test'), $this->serverAnswers('mariadb'))->assertRedirect(route('install.database'));

        $this->assertCount(1, $tester->targets);
        $target = $tester->targets[0];
        $this->assertSame('mariadb', $target->driver);
        $this->assertSame('db.example.test', $target->host);
        $this->assertSame(3307, $target->port);
        $this->assertSame('books_db', $target->database);
        $this->assertSame('books_user', $target->username);
        $this->assertSame(self::DATABASE_PASSWORD, $target->password());

        $this->get(route('install.database'))
            ->assertOk()
            ->assertSee('notice success', false)
            ->assertSee('Connected')
            ->assertSee('Connected. The server accepted these details.');
    }

    public function test_a_connection_test_that_fails_says_why_in_plain_language(): void
    {
        $this->fake(FakeConnectionTester::failing('The server refused the user name or the password.'));

        $this->post(route('install.database.test'), $this->serverAnswers());

        $this->get(route('install.database'))
            ->assertOk()
            ->assertSee('notice danger', false)
            ->assertSee('The test did not work')
            ->assertSee('The server refused the user name or the password.')
            ->assertDontSee('Connected. The server accepted');
    }

    public function test_the_result_shows_once(): void
    {
        $this->fake(FakeConnectionTester::succeeding());
        $this->post(route('install.database.test'), $this->serverAnswers());

        $this->get(route('install.database'))->assertSee('The server accepted these details.');
        $this->get(route('install.database'))->assertDontSee('The server accepted these details.');
    }

    public function test_testing_the_connection_does_not_finish_the_step(): void
    {
        $this->fake(FakeConnectionTester::succeeding());

        $this->post(route('install.database.test'), $this->serverAnswers());

        $this->assertNull(session('install.steps.database'));
        $this->get(route('install.owner'))->assertRedirect(route('install.database'));
    }

    public function test_a_connection_test_checks_the_form_first(): void
    {
        $tester = $this->fake(FakeConnectionTester::succeeding());

        $this->post(route('install.database.test'), [...$this->serverAnswers(), 'host' => 'x;dbname=other'])
            ->assertRedirect(route('install.database'))
            ->assertSessionHasErrors('host');

        $this->assertSame([], $tester->targets);
    }

    public function test_the_database_password_never_appears_in_a_page_a_flash_or_the_log(): void
    {
        $log = $this->captureLog();
        $this->fake(FakeConnectionTester::failing('The server refused the user name or the password.'));

        $responses = [
            $this->post(route('install.database.test'), $this->serverAnswers()),
            $this->get(route('install.database')),
            $this->post(route('install.database.store'), $this->serverAnswers()),
            $this->get(route('install.database')),
        ];

        foreach ($responses as $response) {
            $this->assertStringNotContainsString(self::DATABASE_PASSWORD, (string) $response->getContent());
            $this->assertStringNotContainsString(self::DATABASE_PASSWORD, json_encode($response->headers->all()));
        }

        // Nothing in the session holds it in plain text.
        $this->assertStringNotContainsString(self::DATABASE_PASSWORD, json_encode(app('session.store')->all()));
        $this->assertIsString(session('install.steps.database.secret'));

        // And nothing was logged.
        $logged = $log();
        $this->assertStringContainsString('log capture is working', $logged);
        $this->assertStringNotContainsString(self::DATABASE_PASSWORD, $logged);
    }

    public function test_the_password_box_is_never_filled_in(): void
    {
        $this->fake(FakeConnectionTester::succeeding());
        $this->post(route('install.database.test'), $this->serverAnswers());

        $html = $this->get(route('install.database'))->getContent();

        $this->assertMatchesRegularExpression('~<input id="field-password"[^>]*type="password"[^>]*>~', $html);
        $this->assertDoesNotMatchRegularExpression('~<input id="field-password"[^>]*value=~', $html);
        $this->assertStringContainsString('A password is saved for this setup. Leave this empty to keep it.', $html);
    }

    public function test_a_failed_form_does_not_send_the_password_back(): void
    {
        $this->post(route('install.database.store'), [...$this->serverAnswers(), 'port' => '99999'])->assertSessionHasErrors('port');

        $html = $this->get(route('install.database'))->getContent();

        $this->assertStringNotContainsString(self::DATABASE_PASSWORD, $html);
        // The other answers do come back, so they need not be typed again.
        $this->assertStringContainsString('value="db.example.test"', $html);
        $this->assertStringContainsString('value="books_user"', $html);
    }

    public function test_an_error_inside_the_tester_is_not_shown_or_logged(): void
    {
        $log = $this->captureLog();
        $this->fake(FakeConnectionTester::throwing(new RuntimeException(
            "SQLSTATE[HY000] [1045] Access denied for user 'books_user'@'10.0.0.5' (using password: YES) ".self::DATABASE_PASSWORD
        )));

        $this->post(route('install.database.test'), $this->serverAnswers())->assertRedirect(route('install.database'));

        $page = $this->get(route('install.database'))->assertOk()->assertSee('The test could not be run. Check the details and try again.')->getContent();

        $this->assertStringNotContainsString(self::DATABASE_PASSWORD, $page);
        $this->assertStringNotContainsString('Access denied', $page);
        $this->assertStringNotContainsString('10.0.0.5', $page);
        $this->assertStringNotContainsString(self::DATABASE_PASSWORD, $log());
        $this->assertStringNotContainsString('Access denied', $log());
    }

    public function test_an_empty_password_box_keeps_the_password_after_a_test(): void
    {
        $tester = $this->fake(FakeConnectionTester::succeeding());

        $this->post(route('install.database.test'), $this->serverAnswers());
        // Test again without typing the password.
        $this->post(route('install.database.test'), [...$this->serverAnswers(), 'password' => '']);

        $this->assertCount(2, $tester->targets);
        $this->assertSame(self::DATABASE_PASSWORD, $tester->targets[1]->password());

        // Continue without typing it: the step keeps the same password, encrypted.
        $this->post(route('install.database.store'), [...$this->serverAnswers(), 'password' => ''])->assertRedirect(route('install.owner'));

        $secret = session('install.steps.database.secret');
        $this->assertIsString($secret);
        $this->assertSame(self::DATABASE_PASSWORD, Crypt::decryptString($secret));
    }

    public function test_an_empty_password_box_does_not_borrow_a_password_for_a_different_server(): void
    {
        $tester = $this->fake(FakeConnectionTester::succeeding());

        $this->post(route('install.database.test'), $this->serverAnswers());
        $this->post(route('install.database.test'), [...$this->serverAnswers(), 'host' => 'other.example.test', 'password' => '']);
        $this->post(route('install.database.test'), [...$this->serverAnswers(), 'username' => 'someone_else', 'password' => '']);

        $this->assertSame('other.example.test', $tester->targets[1]->host);
        $this->assertSame('', $tester->targets[1]->password());
        $this->assertSame('', $tester->targets[2]->password());
    }

    public function test_coming_back_to_the_step_keeps_the_saved_password(): void
    {
        $this->post(route('install.database.store'), $this->serverAnswers());

        $this->get(route('install.database'))->assertSee('A password is saved for this setup. Leave this empty to keep it.');

        $this->post(route('install.database.store'), [...$this->serverAnswers(), 'password' => '', 'database' => 'books_db'])->assertRedirect(route('install.owner'));

        $this->assertSame(self::DATABASE_PASSWORD, Crypt::decryptString(session('install.steps.database.secret')));
    }

    public function test_a_server_with_no_password_is_allowed(): void
    {
        $this->post(route('install.database.store'), [...$this->serverAnswers(), 'password' => ''])->assertRedirect(route('install.owner'));

        $this->assertArrayNotHasKey('secret', session('install.steps.database'));
    }

    public function test_switching_back_to_sqlite_drops_the_server_details_and_password(): void
    {
        $this->post(route('install.database.store'), $this->serverAnswers());
        $this->post(route('install.database.store'), $this->sqliteAnswers());

        $this->assertSame(['driver' => 'sqlite', 'file' => 'books.sqlite'], session('install.steps.database'));
    }

    public function test_the_real_tester_is_what_the_application_uses_by_default(): void
    {
        $this->assertInstanceOf(PdoConnectionTester::class, app(ConnectionTester::class));
    }
}
