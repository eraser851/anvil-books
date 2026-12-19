<?php

namespace Tests\Feature\Install;

use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\StartsUninstalled;
use Tests\Support\WalksTheSetupWizard;
use Tests\TestCase;

/**
 * Each step checks its form, says what is wrong in plain language, goes back
 * to the same step, and keeps nothing from a form that failed.
 */
class InstallValidationTest extends TestCase
{
    use StartsUninstalled;
    use WalksTheSetupWizard;

    /**
     * @return array<string, array{0: array<string, mixed>, 1: list<string>}>
     */
    public static function badDatabaseAnswers(): array
    {
        $server = ['driver' => 'mysql', 'host' => 'db.example.test', 'port' => '3306', 'database' => 'books', 'username' => 'books', 'password' => 'x'];

        return [
            'nothing at all' => [[], ['driver']],
            'an unknown driver' => [['driver' => 'oracle'], ['driver']],
            'sqlite without a file name' => [['driver' => 'sqlite'], ['file']],
            'sqlite with an empty file name' => [['driver' => 'sqlite', 'file' => ''], ['file']],
            'sqlite with a folder in the name' => [['driver' => 'sqlite', 'file' => 'sub/books.sqlite'], ['file']],
            'sqlite with a path going up' => [['driver' => 'sqlite', 'file' => '../books.sqlite'], ['file']],
            'sqlite with a backslash path' => [['driver' => 'sqlite', 'file' => 'sub\\books.sqlite'], ['file']],
            'sqlite with a drive path' => [['driver' => 'sqlite', 'file' => 'C:\\books.sqlite'], ['file']],
            'sqlite with the wrong ending' => [['driver' => 'sqlite', 'file' => 'books.txt'], ['file']],
            'sqlite with a hidden file name' => [['driver' => 'sqlite', 'file' => '.sqlite'], ['file']],
            'sqlite with a very long name' => [['driver' => 'sqlite', 'file' => str_repeat('a', 70).'.sqlite'], ['file']],
            'mysql with nothing else' => [['driver' => 'mysql'], ['host', 'port', 'database', 'username']],
            'mariadb with nothing else' => [['driver' => 'mariadb'], ['host', 'port', 'database', 'username']],
            'a host with a semicolon' => [[...$server, 'host' => 'db.example.test;dbname=other'], ['host']],
            'a host with a space' => [[...$server, 'host' => 'db example'], ['host']],
            'a host with an equals sign' => [[...$server, 'host' => 'a=b'], ['host']],
            'a port of zero' => [[...$server, 'port' => '0'], ['port']],
            'a port too high' => [[...$server, 'port' => '70000'], ['port']],
            'a port that is not a number' => [[...$server, 'port' => 'abc'], ['port']],
            'a decimal port' => [[...$server, 'port' => '33.06'], ['port']],
            'a database name with a semicolon' => [[...$server, 'database' => 'books;drop'], ['database']],
            'a database name with a quote' => [[...$server, 'database' => "bo'oks"], ['database']],
            'a database name that is too long' => [[...$server, 'database' => str_repeat('d', 65)], ['database']],
            'a user name that is too long' => [[...$server, 'username' => str_repeat('u', 129)], ['username']],
            'a password that is too long' => [[...$server, 'password' => str_repeat('p', 257)], ['password']],
        ];
    }

    /**
     * @param  array<string, mixed>  $answers
     * @param  list<string>  $fields
     */
    #[DataProvider('badDatabaseAnswers')]
    public function test_the_database_step_refuses_bad_answers(array $answers, array $fields): void
    {
        $this->post(route('install.database.store'), $answers)
            ->assertRedirect(route('install.database'))
            ->assertSessionHasErrors($fields);

        $this->assertNull(session('install.steps.database'));
    }

    public function test_the_database_step_only_complains_about_the_chosen_driver(): void
    {
        // SQLite does not need server details, and a server does not need a file name.
        $this->post(route('install.database.store'), ['driver' => 'sqlite', 'file' => 'books.sqlite', 'host' => 'bad host;'])
            ->assertSessionHasNoErrors();

        $this->post(route('install.database.store'), [...$this->serverAnswers(), 'file' => '../nope'])
            ->assertSessionHasNoErrors();
    }

    public function test_the_database_step_keeps_only_the_fields_of_the_chosen_driver(): void
    {
        $this->post(route('install.database.store'), [...$this->sqliteAnswers(), 'host' => 'ignored.example.test', 'password' => 'ignored']);

        $this->assertSame(['driver' => 'sqlite', 'file' => 'books.sqlite'], session('install.steps.database'));
    }

    public function test_the_database_step_errors_are_plain_language(): void
    {
        $this->post(route('install.database.store'), ['driver' => 'mysql']);

        $this->get(route('install.database'))
            ->assertSee('Enter the host name of the database server, such as localhost.')
            ->assertSee('Enter the name of the database.')
            ->assertSee('Enter the database user name.')
            ->assertSee('Some answers need fixing');
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: list<string>}>
     */
    public static function badOwnerAnswers(): array
    {
        $good = ['name' => 'Pat Owner', 'email' => 'pat@example.test', 'password' => 'correct horse battery staple', 'password_confirmation' => 'correct horse battery staple'];

        return [
            'nothing at all' => [[], ['name', 'email', 'password']],
            'no name' => [[...$good, 'name' => ''], ['name']],
            'a very long name' => [[...$good, 'name' => str_repeat('n', 121)], ['name']],
            'no email' => [[...$good, 'email' => ''], ['email']],
            'an email without an at sign' => [[...$good, 'email' => 'pat.example.test'], ['email']],
            'an email without a domain' => [[...$good, 'email' => 'pat@'], ['email']],
            'a very long email' => [[...$good, 'email' => str_repeat('a', 185).'@example.test'], ['email']],
            'no password' => [[...$good, 'password' => '', 'password_confirmation' => ''], ['password']],
            'a short password' => [[...$good, 'password' => 'short pass', 'password_confirmation' => 'short pass'], ['password']],
            'a password of eleven characters' => [[...$good, 'password' => '12345678901', 'password_confirmation' => '12345678901'], ['password']],
            'no confirmation' => [[...$good, 'password_confirmation' => ''], ['password']],
            'a confirmation that differs' => [[...$good, 'password_confirmation' => 'correct horse battery stable'], ['password']],
            'a password too long to hash safely' => [[...$good, 'password' => str_repeat('p', 73), 'password_confirmation' => str_repeat('p', 73)], ['password']],
            'a password under 73 characters but over 72 bytes' => [[...$good, 'password' => str_repeat('é', 40), 'password_confirmation' => str_repeat('é', 40)], ['password']],
        ];
    }

    /**
     * @param  array<string, mixed>  $answers
     * @param  list<string>  $fields
     */
    #[DataProvider('badOwnerAnswers')]
    public function test_the_owner_step_refuses_bad_answers(array $answers, array $fields): void
    {
        $this->post(route('install.database.store'), $this->sqliteAnswers());

        $this->post(route('install.owner.store'), $answers)
            ->assertRedirect(route('install.owner'))
            ->assertSessionHasErrors($fields);

        $this->assertNull(session('install.steps.owner'));
    }

    public function test_the_owner_step_accepts_a_password_of_exactly_twelve_and_exactly_72_characters(): void
    {
        $this->post(route('install.database.store'), $this->sqliteAnswers());

        foreach ([str_repeat('a', 12), str_repeat('b', 72)] as $password) {
            $this->post(route('install.owner.store'), [...$this->ownerAnswers(), 'password' => $password, 'password_confirmation' => $password])
                ->assertSessionHasNoErrors()
                ->assertRedirect(route('install.business'));
        }
    }

    public function test_the_owner_step_errors_are_plain_language_and_never_show_the_password(): void
    {
        $this->post(route('install.database.store'), $this->sqliteAnswers());

        $this->post(route('install.owner.store'), [...$this->ownerAnswers(), 'password_confirmation' => 'something else entirely']);

        $page = $this->get(route('install.owner'))
            ->assertSee('The two passwords are not the same. Type the same password in both boxes.')
            // The name and email come back so they need not be typed again.
            ->assertSee('value="Pat Owner"', false)
            ->assertSee('value="pat@example.test"', false)
            ->getContent();

        $this->assertStringNotContainsString(self::OWNER_PASSWORD, $page);
        $this->assertStringNotContainsString('something else entirely', $page);
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: list<string>}>
     */
    public static function badBusinessAnswers(): array
    {
        return [
            'nothing at all' => [[], ['name']],
            'no name' => [['name' => ''], ['name']],
            'a very long name' => [['name' => str_repeat('b', 151)], ['name']],
            'a very long address' => [['name' => 'Test Studio', 'address' => str_repeat('a', 501)], ['address']],
        ];
    }

    /**
     * @param  array<string, mixed>  $answers
     * @param  list<string>  $fields
     */
    #[DataProvider('badBusinessAnswers')]
    public function test_the_business_step_refuses_bad_answers(array $answers, array $fields): void
    {
        $this->post(route('install.database.store'), $this->sqliteAnswers());
        $this->post(route('install.owner.store'), $this->ownerAnswers());

        $this->post(route('install.business.store'), $answers)
            ->assertRedirect(route('install.business'))
            ->assertSessionHasErrors($fields);

        $this->assertNull(session('install.steps.business'));
    }

    public function test_the_business_address_is_optional(): void
    {
        $this->post(route('install.database.store'), $this->sqliteAnswers());
        $this->post(route('install.owner.store'), $this->ownerAnswers());

        foreach ([['name' => 'Test Studio'], ['name' => 'Test Studio', 'address' => '']] as $answers) {
            $this->post(route('install.business.store'), $answers)
                ->assertSessionHasNoErrors()
                ->assertRedirect(route('install.currency'));

            $this->assertNull(session('install.steps.business.address'));
        }
    }

    /**
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function badChartAnswers(): array
    {
        return [
            'nothing at all' => [[]],
            'an empty choice' => [['chart' => '']],
            'a choice that is not offered' => [['chart' => 'standard']],
            'wrong case' => [['chart' => 'Template']],
            'a list' => [['chart' => ['template']]],
        ];
    }

    /**
     * @param  array<string, mixed>  $answers
     */
    #[DataProvider('badChartAnswers')]
    public function test_the_chart_step_refuses_bad_answers(array $answers): void
    {
        $this->post(route('install.database.store'), $this->sqliteAnswers());
        $this->post(route('install.owner.store'), $this->ownerAnswers());
        $this->post(route('install.business.store'), $this->businessAnswers());
        $this->completeCurrencyAndFiscalYear();

        $this->post(route('install.chart.store'), $answers)
            ->assertRedirect(route('install.chart'))
            ->assertSessionHasErrors('chart');

        $this->assertNull(session('install.steps.chart'));
    }

    public function test_each_of_the_three_chart_choices_is_accepted(): void
    {
        $this->post(route('install.database.store'), $this->sqliteAnswers());
        $this->post(route('install.owner.store'), $this->ownerAnswers());
        $this->post(route('install.business.store'), $this->businessAnswers());
        $this->completeCurrencyAndFiscalYear();

        foreach (['template', 'empty', 'import-later'] as $choice) {
            $this->post(route('install.chart.store'), ['chart' => $choice])
                ->assertSessionHasNoErrors()
                ->assertRedirect(route('install.done'));

            $this->assertSame(['choice' => $choice], session('install.steps.chart'));
        }
    }

    public function test_the_chart_page_offers_the_three_charts_in_the_mockups_words(): void
    {
        $this->post(route('install.database.store'), $this->sqliteAnswers());
        $this->post(route('install.owner.store'), $this->ownerAnswers());
        $this->post(route('install.business.store'), $this->businessAnswers());
        $this->completeCurrencyAndFiscalYear();

        $this->get(route('install.chart'))
            ->assertOk()
            ->assertDontSee('created in a later version')
            ->assertSee('Start from a standard chart')
            ->assertSee('Start empty')
            ->assertSee('Only the two accounts the books need: retained earnings and opening balance equity. You add the rest.')
            ->assertSee('Import my own chart')
            ->assertSee('Bring in a chart from a CSV file right after setup.');
    }
}
