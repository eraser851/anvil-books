<?php

namespace Tests\Unit;

use Anvil\Platform\SettingsStore;
use Anvil\Platform\StorageException;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\StartsUninstalled;
use Tests\TestCase;

/**
 * settings.json: only the fields the setup wizard collects, written atomically.
 */
class SettingsStoreTest extends TestCase
{
    use StartsUninstalled;

    private const SECRET = 'Zx9-database-pass-Qw3';

    private function store(): SettingsStore
    {
        return new SettingsStore;
    }

    /** @return array<string, mixed> */
    private function serverSettings(): array
    {
        return [
            'database' => ['driver' => 'mysql', 'host' => 'db.example.test', 'port' => 3306, 'database' => 'books', 'username' => 'books', 'password' => self::SECRET],
            'business' => ['name' => 'Test Studio', 'address' => '1 Test Lane'],
            'chart_of_accounts' => 'empty',
        ];
    }

    public function test_the_file_is_settings_json_in_the_configured_data_folder(): void
    {
        $this->assertSame($this->dataDirectory().DIRECTORY_SEPARATOR.'settings.json', $this->store()->path());
        $this->assertFalse($this->store()->exists());
        $this->assertSame([], $this->store()->read());
    }

    public function test_it_writes_the_fields_and_reads_them_back(): void
    {
        $this->store()->write($this->serverSettings());

        $this->assertTrue($this->store()->exists());
        $this->assertSame($this->serverSettings(), $this->store()->read());
    }

    public function test_the_file_is_readable_json(): void
    {
        $this->store()->write($this->serverSettings());

        $text = (string) file_get_contents($this->store()->path());

        $this->assertStringEndsWith("\n", $text);
        $this->assertSame($this->serverSettings(), json_decode($text, true, 8, JSON_THROW_ON_ERROR));
    }

    public function test_the_database_password_is_stored_in_the_file(): void
    {
        // The application needs it to connect, so it is stored. The docs say so.
        $this->store()->write($this->serverSettings());

        $this->assertStringContainsString(self::SECRET, (string) file_get_contents($this->store()->path()));
    }

    public function test_a_sqlite_database_is_a_driver_and_a_file_only(): void
    {
        $this->store()->write(['database' => ['driver' => 'sqlite', 'file' => 'books.sqlite']]);

        $this->assertSame(['database' => ['driver' => 'sqlite', 'file' => 'books.sqlite']], $this->store()->read());
    }

    public function test_sections_can_be_left_out(): void
    {
        $this->store()->write(['chart_of_accounts' => 'import-later']);

        $this->assertSame(['chart_of_accounts' => 'import-later'], $this->store()->read());
    }

    public function test_a_database_user_may_have_no_password(): void
    {
        $settings = $this->serverSettings();
        unset($settings['database']['password']);

        $this->store()->write($settings);

        $this->assertSame('', $this->store()->read()['database']['password']);
    }

    public function test_an_empty_address_is_saved_as_null(): void
    {
        $this->store()->write(['business' => ['name' => 'Test Studio', 'address' => '']]);

        $this->assertSame(['name' => 'Test Studio', 'address' => null], $this->store()->read()['business']);
    }

    public function test_text_is_kept_as_typed(): void
    {
        $this->store()->write(['business' => ['name' => 'Café Ünïcode "quoted" / slash', 'address' => "Line one\nLine two"]]);

        $this->assertSame('Café Ünïcode "quoted" / slash', $this->store()->read()['business']['name']);
        $this->assertSame("Line one\nLine two", $this->store()->read()['business']['address']);
    }

    /**
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function refusedSettings(): array
    {
        $server = ['driver' => 'mysql', 'host' => 'h', 'port' => 3306, 'database' => 'd', 'username' => 'u', 'password' => self::SECRET];

        return [
            'an unknown section' => [['owner' => ['name' => 'Pat', 'password' => self::SECRET]]],
            'the owner password' => [['owner_password' => self::SECRET]],
            'an unknown database field' => [['database' => [...$server, 'ssl_key' => self::SECRET]]],
            'a server field on sqlite' => [['database' => ['driver' => 'sqlite', 'file' => 'a.sqlite', 'password' => self::SECRET]]],
            'a file on a server' => [['database' => [...$server, 'file' => 'a.sqlite']]],
            'an unknown business field' => [['business' => ['name' => 'Studio', 'tax_id' => self::SECRET]]],
            'no driver' => [['database' => ['file' => 'a.sqlite']]],
            'an unknown driver' => [['database' => [...$server, 'driver' => 'oracle']]],
            'a database that is not a list' => [['database' => self::SECRET]],
            'sqlite with no file' => [['database' => ['driver' => 'sqlite']]],
            'sqlite with an empty file' => [['database' => ['driver' => 'sqlite', 'file' => '']]],
            'a server with no host' => [['database' => ['driver' => 'mysql', 'port' => 3306, 'database' => 'd', 'username' => 'u', 'password' => self::SECRET]]],
            'a port that is text' => [['database' => [...$server, 'port' => '3306']]],
            'a port of zero' => [['database' => [...$server, 'port' => 0]]],
            'a port that is too high' => [['database' => [...$server, 'port' => 65536]]],
            'a password that is not text' => [['database' => [...$server, 'password' => 1234]]],
            'a business that is not a list' => [['business' => 'Studio']],
            'no business name' => [['business' => ['address' => 'x']]],
            'an empty business name' => [['business' => ['name' => '']]],
            'an address that is not text' => [['business' => ['name' => 'Studio', 'address' => 5]]],
            'an unknown chart choice' => [['chart_of_accounts' => 'standard']],
            'a chart choice that is not text' => [['chart_of_accounts' => ['template']]],
        ];
    }

    /**
     * @param  array<string, mixed>  $settings
     */
    #[DataProvider('refusedSettings')]
    public function test_anything_other_than_the_collected_fields_is_refused_and_nothing_is_written(array $settings): void
    {
        try {
            $this->store()->write($settings);
            $this->fail('The settings should have been refused.');
        } catch (InvalidArgumentException $exception) {
            // The message names the field and never repeats a value.
            $this->assertStringNotContainsString(self::SECRET, $exception->getMessage());
        }

        $this->assertFalse($this->store()->exists());
    }

    public function test_a_second_write_replaces_the_whole_file(): void
    {
        $this->store()->write($this->serverSettings());
        $this->store()->write(['chart_of_accounts' => 'template']);

        $this->assertSame(['chart_of_accounts' => 'template'], $this->store()->read());
    }

    public function test_a_refused_write_leaves_the_earlier_file_alone(): void
    {
        $this->store()->write(['chart_of_accounts' => 'template']);

        try {
            $this->store()->write(['chart_of_accounts' => 'nonsense']);
        } catch (InvalidArgumentException) {
        }

        $this->assertSame(['chart_of_accounts' => 'template'], $this->store()->read());
    }

    public function test_no_temporary_file_is_left_beside_it(): void
    {
        $this->store()->write($this->serverSettings());
        $this->store()->write($this->serverSettings());

        // The only thing in the folder is the settings file: no ".tmp" leftovers.
        $this->assertSame(['settings.json'], array_values(array_diff(scandir($this->dataDirectory()) ?: [], ['.', '..'])));
    }

    public function test_the_data_folder_is_created_when_it_is_missing(): void
    {
        config(['anvil.data_dir' => $this->dataDirectory().DIRECTORY_SEPARATOR.'made'.DIRECTORY_SEPARATOR.'here']);

        $this->store()->write(['chart_of_accounts' => 'template']);

        $this->assertFileExists($this->dataDirectory().DIRECTORY_SEPARATOR.'made'.DIRECTORY_SEPARATOR.'here'.DIRECTORY_SEPARATOR.'settings.json');
    }

    public function test_the_file_is_private_to_its_owner_where_the_platform_supports_it(): void
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            $this->markTestSkipped('Windows does not have Unix file permissions, so mode 0600 cannot be checked here.');
        }

        $this->store()->write($this->serverSettings());

        $this->assertSame('0600', substr(sprintf('%o', fileperms($this->store()->path())), -4));
    }

    public function test_the_new_data_folder_is_private_to_its_owner_where_the_platform_supports_it(): void
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            $this->markTestSkipped('Windows does not have Unix file permissions, so mode 0700 cannot be checked here.');
        }

        $folder = $this->dataDirectory().DIRECTORY_SEPARATOR.'made';
        config(['anvil.data_dir' => $folder]);

        $this->store()->write(['chart_of_accounts' => 'template']);

        $this->assertSame('0700', substr(sprintf('%o', fileperms($folder)), -4));
    }

    public function test_a_file_that_cannot_be_written_throws_a_plain_error_without_the_values(): void
    {
        $blocker = $this->dataDirectory().DIRECTORY_SEPARATOR.'a-file';
        file_put_contents($blocker, 'x');
        config(['anvil.data_dir' => $blocker.DIRECTORY_SEPARATOR.'data']);

        try {
            $this->store()->write($this->serverSettings());
            $this->fail('The write should have failed.');
        } catch (StorageException $exception) {
            $this->assertStringNotContainsString(self::SECRET, $exception->getMessage());
            $this->assertStringNotContainsString($blocker, $exception->getMessage());
        }
    }

    public function test_updating_the_business_changes_only_the_business_and_keeps_the_rest_byte_for_byte(): void
    {
        // A password with characters that JSON writes in a special way, to prove the round trip is exact.
        $password = 'p@ss/w\\rd "quoted" café ü 日本語 {}[]';
        $settings = $this->serverSettings();
        $settings['database']['password'] = $password;
        $this->store()->write($settings);

        $before = (string) file_get_contents($this->store()->path());

        $this->store()->updateBusiness('Harbor Light Studio', '9 Dock Road');

        $after = (string) file_get_contents($this->store()->path());

        $this->assertSame($settings['database'], $this->store()->read()['database']);
        $this->assertSame($password, $this->store()->read()['database']['password']);
        $this->assertSame('empty', $this->store()->read()['chart_of_accounts']);
        $this->assertSame(['name' => 'Harbor Light Studio', 'address' => '9 Dock Road'], $this->store()->business());

        // Everything but the two business values is the same text as before.
        $this->assertSame(
            str_replace(['Test Studio', '1 Test Lane'], ['Harbor Light Studio', '9 Dock Road'], $before),
            $after,
        );
    }

    public function test_updating_the_business_can_clear_the_address(): void
    {
        $this->store()->write($this->serverSettings());

        $this->store()->updateBusiness('Test Studio', null);
        $this->assertSame(['name' => 'Test Studio', 'address' => null], $this->store()->business());

        $this->store()->updateBusiness('Test Studio', '5 Other Street');
        $this->store()->updateBusiness('Test Studio', '');
        $this->assertSame(['name' => 'Test Studio', 'address' => null], $this->store()->business());
    }

    public function test_updating_the_business_keeps_a_sqlite_database_section_and_a_missing_section_stays_missing(): void
    {
        $this->store()->write(['database' => ['driver' => 'sqlite', 'file' => 'books.sqlite'], 'business' => ['name' => 'Old', 'address' => null]]);

        $this->store()->updateBusiness('New', null);

        $this->assertSame(
            ['database' => ['driver' => 'sqlite', 'file' => 'books.sqlite'], 'business' => ['name' => 'New', 'address' => null]],
            $this->store()->read(),
        );
        $this->assertArrayNotHasKey('chart_of_accounts', $this->store()->read());
    }

    public function test_updating_the_business_works_when_there_is_no_settings_file_yet(): void
    {
        $this->store()->updateBusiness('First Name', null);

        $this->assertSame(['business' => ['name' => 'First Name', 'address' => null]], $this->store()->read());
    }

    public function test_a_phone_and_an_email_are_kept_only_when_there_is_one(): void
    {
        $business = ['name' => 'Name', 'address' => null];
        $this->store()->write(['business' => $business + ['phone' => ' 555-0142 ', 'email' => '']]);
        $this->assertSame($business + ['phone' => '555-0142'], $this->store()->business());

        // One that is not named stays; one that is null or empty goes.
        $this->store()->updateBusiness('New Name', null);
        $this->assertSame('555-0142', $this->store()->business()['phone']);
        $this->store()->updateBusiness('Name', null, ['phone' => null, 'email' => 'office@example.com']);
        $this->assertSame($business + ['email' => 'office@example.com'], $this->store()->business());
        $this->store()->updateBusiness('Name', null, ['email' => '']);
        $this->assertSame(['business' => $business], $this->store()->read());
    }

    public function test_a_phone_or_an_email_the_page_would_refuse_is_refused_in_the_file_too(): void
    {
        foreach ([['phone' => "555\n0142"], ['phone' => str_repeat('5', 41)], ['phone' => 5550142], ['email' => 'office'], ['email' => ['a@example.com']]] as $contact) {
            try {
                $this->store()->write(['business' => ['name' => 'Name', 'address' => null] + $contact]);
                $this->fail(json_encode($contact).' should have been refused.');
            } catch (InvalidArgumentException $exception) {
                $this->assertStringContainsString('"business.'.array_key_first($contact).'"', $exception->getMessage());
            }
        }

        $this->assertFileDoesNotExist($this->store()->path());
    }

    public function test_a_product_that_prints_no_documents_takes_neither(): void
    {
        config(['anvil.documents.printed_on' => null]);

        $this->expectException(InvalidArgumentException::class);
        $this->store()->write(['business' => ['name' => 'Name', 'address' => null, 'phone' => '555-0142']]);
    }

    public function test_updating_the_business_is_checked_like_any_write(): void
    {
        $this->store()->write($this->serverSettings());
        $before = (string) file_get_contents($this->store()->path());

        try {
            $this->store()->updateBusiness('', 'x');
            $this->fail('An empty name should have been refused.');
        } catch (InvalidArgumentException) {
            // Expected.
        }

        $this->assertSame($before, file_get_contents($this->store()->path()));
    }

    public function test_updating_the_business_never_replaces_a_file_it_cannot_read(): void
    {
        // This file may hold the only copy of the database password, so it must not be written over.
        foreach (['{ "database": { "password": "'.self::SECRET.'"', '"just text"', '', '[1,2'] as $damaged) {
            file_put_contents($this->store()->path(), $damaged);

            try {
                $this->store()->updateBusiness('New Name', null);
                $this->fail('A damaged file should not have been replaced.');
            } catch (StorageException $exception) {
                $this->assertStringNotContainsString(self::SECRET, $exception->getMessage());
            }

            $this->assertSame($damaged, file_get_contents($this->store()->path()));
        }
    }

    public function test_updating_the_business_never_replaces_a_file_that_holds_something_it_would_refuse(): void
    {
        $text = json_encode(['business' => ['name' => 'Old', 'address' => null], 'something_else' => self::SECRET]);
        file_put_contents($this->store()->path(), $text);

        try {
            $this->store()->updateBusiness('New Name', null);
            $this->fail('A file with an unknown field should not have been replaced.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringNotContainsString(self::SECRET, $exception->getMessage());
        }

        $this->assertSame($text, file_get_contents($this->store()->path()));
    }

    public function test_updating_the_business_leaves_no_temporary_file_and_a_private_file(): void
    {
        $this->store()->write($this->serverSettings());
        $this->store()->updateBusiness('Another Name', null);

        $this->assertSame(['settings.json'], array_values(array_diff(scandir($this->dataDirectory()) ?: [], ['.', '..'])));

        if (DIRECTORY_SEPARATOR !== '\\') {
            $this->assertSame('0600', substr(sprintf('%o', fileperms($this->store()->path())), -4));
        }
    }

    public function test_reading_a_damaged_file_gives_nothing(): void
    {
        file_put_contents($this->store()->path(), '{ not json');
        $this->assertSame([], $this->store()->read());

        file_put_contents($this->store()->path(), '"just text"');
        $this->assertSame([], $this->store()->read());
    }
}
