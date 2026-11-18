<?php

namespace Tests\Feature\Transfer;

use Anvil\Platform\InstallState;
use Anvil\Platform\Transfer\ExportFormat;
use Anvil\Platform\Transfer\Importer;
use Anvil\Platform\Transfer\TransferException;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\MovesAnInstall;
use Tests\TestCase;

/**
 * Every way an import is refused, and the proof that a refusal changes
 * nothing: not one row, not one file, not the install marker.
 *
 * Each test builds a good export from a filled install, wipes the install, then
 * spoils either the export or the new install in one way.
 */
class ImportRefusalsTest extends TestCase
{
    use MovesAnInstall;
    use RunsOnEngines;

    /** A good export, made from a filled install that is then wiped. */
    private function freshInstallAndExport(): string
    {
        $this->makeTransferTables();
        $this->fillInstall();

        $zip = $this->exportInstall();

        $this->wipeInstall();

        return $zip;
    }

    /**
     * Import and expect a refusal that says $phrase, and prove that nothing
     * changed. Returns the message.
     *
     * @param  array<string, string|int>|null  $own
     */
    private function assertRefused(string $zip, string $phrase, ?array $own = null): string
    {
        $before = $this->stateOfInstall();

        try {
            app(Importer::class)->importFile($zip, $own ?? $this->ownDatabaseSection());
        } catch (TransferException $exception) {
            $this->assertStringContainsString($phrase, $exception->getMessage());
            $this->assertSame($before, $this->stateOfInstall(), 'a refused import changed something');
            $this->assertFalse(app(InstallState::class)->isInstalled(), 'a refused import marked the install as installed');

            return $exception->getMessage();
        }

        $this->fail('The import was not refused.');
    }

    // The file ----------------------------------------------------------------

    public function test_a_file_that_is_not_a_zip_is_refused(): void
    {
        $this->freshInstallAndExport();

        $path = $this->scratch().DIRECTORY_SEPARATOR.'notes.zip';
        file_put_contents($path, 'This is not a ZIP file.');

        $this->assertRefused($path, 'not a ZIP file');
    }

    public function test_a_missing_file_is_refused(): void
    {
        $this->freshInstallAndExport();

        $this->assertRefused($this->scratch().DIRECTORY_SEPARATOR.'missing.zip', 'could not be found');
    }

    public function test_a_zip_without_a_manifest_is_refused(): void
    {
        $zip = $this->rewriteZip($this->freshInstallAndExport(), function (array &$entries): void {
            unset($entries['manifest.json']);
        });

        $this->assertRefused($zip, 'no manifest.json');
    }

    public function test_a_manifest_that_is_not_json_is_refused(): void
    {
        $zip = $this->rewriteZip($this->freshInstallAndExport(), function (array &$entries): void {
            $entries['manifest.json'] = '{ not json';
        });

        $this->assertRefused($zip, 'not valid JSON');
    }

    public function test_a_json_file_that_is_not_an_anvil_export_is_refused(): void
    {
        $zip = $this->rewriteZip($this->freshInstallAndExport(), function (array &$entries): void {
            $manifest = $this->manifestOf($entries);
            $manifest['format'] = 'something-else';
            $this->putManifest($entries, $manifest);
        });

        $this->assertRefused($zip, 'not an Anvil export');
    }

    public function test_a_format_version_this_application_does_not_know_is_refused(): void
    {
        $zip = $this->rewriteZip($this->freshInstallAndExport(), function (array &$entries): void {
            $manifest = $this->manifestOf($entries);
            $manifest['format_version'] = 3;
            $this->putManifest($entries, $manifest);
        });

        $message = $this->assertRefused($zip, 'format version 3');
        $this->assertStringContainsString('reads only versions 1 and 2', $message);
        $this->assertStringContainsString('Export and import between the same version', $message);
    }

    public function test_a_format_version_that_is_not_a_number_is_refused_as_damaged(): void
    {
        $zip = $this->rewriteZip($this->freshInstallAndExport(), function (array &$entries): void {
            $manifest = $this->manifestOf($entries);
            $manifest['format_version'] = '1';
            $this->putManifest($entries, $manifest);
        });

        $this->assertRefused($zip, 'The manifest in this file is damaged');
    }

    public function test_an_export_from_another_product_is_refused(): void
    {
        $zip = $this->rewriteZip($this->freshInstallAndExport(), function (array &$entries): void {
            $manifest = $this->manifestOf($entries);
            $manifest['product'] = 'keep';
            $this->putManifest($entries, $manifest);
        });

        $this->assertRefused($zip, 'different product ("keep")');
    }

    public function test_the_product_in_a_manifest_is_not_repeated_unless_it_is_a_plain_word(): void
    {
        $zip = $this->rewriteZip($this->freshInstallAndExport(), function (array &$entries): void {
            $manifest = $this->manifestOf($entries);
            $manifest['product'] = "evil\e[31m <b>red</b>";
            $this->putManifest($entries, $manifest);
        });

        $message = $this->assertRefused($zip, 'different product');
        $this->assertStringNotContainsString('evil', $message);
    }

    // Checksums and the files in the ZIP --------------------------------------

    public function test_a_file_that_was_changed_after_the_export_was_made_is_refused(): void
    {
        $zip = $this->rewriteZip($this->freshInstallAndExport(), function (array &$entries): void {
            // One letter changed, the manifest left as it was.
            $entries['tables/users.jsonl'] = str_replace('Harbor', 'Hxrbor', $entries['tables/users.jsonl']);
            $entries['tables/users.jsonl'] = str_replace('zoe@example.test', 'zoe@example.tesx', $entries['tables/users.jsonl']);
        });

        $this->assertRefused($zip, 'The file "tables/users.jsonl" in this export does not match its checksum');
    }

    public function test_a_data_file_that_was_changed_after_the_export_was_made_is_refused(): void
    {
        $zip = $this->rewriteZip($this->freshInstallAndExport(), function (array &$entries): void {
            $entries['data/settings.json'] = str_replace('Harbor Studio', 'Another Studio', $entries['data/settings.json']);
        });

        $this->assertRefused($zip, 'The file "data/settings.json" in this export does not match its checksum');
    }

    public function test_a_wrong_checksum_in_the_manifest_is_refused(): void
    {
        $zip = $this->rewriteZip($this->freshInstallAndExport(), function (array &$entries): void {
            $manifest = $this->manifestOf($entries);
            $manifest['files']['data/branding/logo.png'] = str_repeat('0', 64);
            $this->putManifest($entries, $manifest);
        });

        $this->assertRefused($zip, 'does not match its checksum');
    }

    public function test_a_file_the_manifest_lists_but_the_zip_lacks_is_refused(): void
    {
        $zip = $this->rewriteZip($this->freshInstallAndExport(), function (array &$entries): void {
            unset($entries['data/branding/logo.png']);
        });

        $this->assertRefused($zip, 'not the files its manifest lists');
    }

    public function test_a_file_the_zip_holds_but_the_manifest_does_not_list_is_refused(): void
    {
        $zip = $this->rewriteZip($this->freshInstallAndExport(), function (array &$entries): void {
            $entries['tables/extra.jsonl'] = "{\"id\":\"1\"}\n";
        });

        $this->assertRefused($zip, 'not the files its manifest lists');
    }

    #[DataProvider('namesAnExportNeverHolds')]
    public function test_an_entry_an_export_never_holds_is_refused(string $name): void
    {
        $zip = $this->rewriteZip($this->freshInstallAndExport(), function (array &$entries) use ($name): void {
            $entries[$name] = 'anything';
        });

        $this->assertRefused($zip, 'never holds');
    }

    /** @return array<string, array{0: string}> */
    public static function namesAnExportNeverHolds(): array
    {
        return [
            'a path that climbs out of the folder' => ['../evil.txt'],
            'a path with a drive letter' => ['C:/evil.txt'],
            'a script' => ['public/shell.php'],
            'a table file in another folder' => ['tables/sub/users.jsonl'],
            'a table name with a dot' => ['tables/users.v2.jsonl'],
            'a data file nobody asked for' => ['data/app.key'],
        ];
    }

    public function test_a_zip_with_far_more_files_than_an_export_has_is_refused(): void
    {
        $zip = $this->rewriteZip($this->freshInstallAndExport(), function (array &$entries): void {
            for ($number = 0; $number < 2000; $number++) {
                $entries['tables/extra_'.$number.'.jsonl'] = '';
            }
        });

        $this->assertRefused($zip, 'far more files than an export does');
    }

    public function test_a_manifest_that_is_far_bigger_than_a_manifest_can_be_is_refused(): void
    {
        $zip = $this->rewriteZip($this->freshInstallAndExport(), function (array &$entries): void {
            $entries['manifest.json'] .= str_repeat(' ', ExportFormat::MAX_MANIFEST_BYTES);
        });

        $this->assertRefused($zip, 'The file "manifest.json" in this export is larger than it should be');
    }

    public function test_a_table_file_with_the_wrong_number_of_rows_is_refused(): void
    {
        $zip = $this->rewriteZip($this->freshInstallAndExport(), function (array &$entries): void {
            $manifest = $this->manifestOf($entries);

            foreach ($manifest['tables'] as &$table) {
                if ($table['name'] === 'users') {
                    $table['rows'] = 99;
                }
            }

            unset($table);
            $this->putManifest($entries, $manifest);
        });

        $this->assertRefused($zip, 'does not hold the number of rows the manifest says');
    }

    public function test_a_table_file_that_ends_in_the_middle_of_a_row_is_refused(): void
    {
        $zip = $this->rewriteZip($this->freshInstallAndExport(), function (array &$entries): void {
            $this->replaceFile($entries, 'tables/users.jsonl', rtrim($entries['tables/users.jsonl'], "\n"));
        });

        $this->assertRefused($zip, 'does not hold the number of rows');
    }

    // The manifest ------------------------------------------------------------

    /** @return array<string, array{0: callable(array<string, mixed>&): void}> */
    public static function damagedManifests(): array
    {
        return [
            'no product' => [static function (array &$manifest): void {
                unset($manifest['product']);
            }],
            'a fingerprint that is too short' => [static function (array &$manifest): void {
                $manifest['schema_fingerprint'] = 'abc123';
            }],
            'a database driver that is not supported' => [static function (array &$manifest): void {
                $manifest['database_driver'] = 'oracle';
            }],
            'no created time' => [static function (array &$manifest): void {
                unset($manifest['created_at']);
            }],
            'migrations that are not a list' => [static function (array &$manifest): void {
                $manifest['migrations'] = 'all of them';
            }],
            'no tables' => [static function (array &$manifest): void {
                unset($manifest['tables']);
            }],
            'a table name with a slash' => [static function (array &$manifest): void {
                $manifest['tables'][0]['name'] = '../users';
            }],
            'a table listed twice' => [static function (array &$manifest): void {
                $manifest['tables'][] = $manifest['tables'][0];
            }],
            'a negative row count' => [static function (array &$manifest): void {
                $manifest['tables'][0]['rows'] = -1;
            }],
            'a table with no columns' => [static function (array &$manifest): void {
                $manifest['tables'][0]['columns'] = [];
            }],
            'a column listed twice' => [static function (array &$manifest): void {
                $manifest['tables'][0]['columns'][] = $manifest['tables'][0]['columns'][0];
            }],
            'a binary column that is not a column' => [static function (array &$manifest): void {
                $manifest['tables'][0]['binary_columns'] = ['nothing'];
            }],
            'a table file in the wrong place' => [static function (array &$manifest): void {
                $manifest['tables'][0]['file'] = 'tables/elsewhere.jsonl';
            }],
            'a checksum that is not hexadecimal' => [static function (array &$manifest): void {
                $manifest['files']['tables/users.jsonl'] = str_repeat('z', 64);
            }],
            'a checksum for a file no export holds' => [static function (array &$manifest): void {
                $manifest['files']['notes.txt'] = str_repeat('a', 64);
            }],
            'no checksum for a table file' => [static function (array &$manifest): void {
                unset($manifest['files']['tables/users.jsonl']);
            }],
        ];
    }

    /** @param callable(array<string, mixed>&): void $spoil */
    #[DataProvider('damagedManifests')]
    public function test_a_damaged_manifest_is_refused(callable $spoil): void
    {
        $zip = $this->rewriteZip($this->freshInstallAndExport(), function (array &$entries) use ($spoil): void {
            $manifest = $this->manifestOf($entries);
            $spoil($manifest);
            $this->putManifest($entries, $manifest);
        });

        $this->assertRefused($zip, 'The manifest in this file is damaged');
    }

    // The version of the install that imports ---------------------------------

    public function test_an_export_with_another_schema_fingerprint_is_refused_with_the_same_version_advice(): void
    {
        $zip = $this->rewriteZip($this->freshInstallAndExport(), function (array &$entries): void {
            $manifest = $this->manifestOf($entries);
            $manifest['schema_fingerprint'] = str_repeat('a', 64);
            $this->putManifest($entries, $manifest);
        });

        $message = $this->assertRefused($zip, 'Export and import between the same version.');
        $this->assertStringContainsString('different version', $message);
    }

    public function test_a_database_whose_layout_differs_is_refused(): void
    {
        $zip = $this->freshInstallAndExport();

        Schema::table('zz_test_accounts', function (Blueprint $table): void {
            $table->string('extra_column')->nullable();
        });

        $this->assertRefused($zip, 'Export and import between the same version.');
    }

    public function test_a_database_that_lacks_a_table_of_the_export_is_refused(): void
    {
        $zip = $this->freshInstallAndExport();

        Schema::drop('aa_test_entries');

        $this->assertRefused($zip, 'Export and import between the same version.');
    }

    public function test_a_database_with_a_table_the_export_lacks_is_refused(): void
    {
        $zip = $this->freshInstallAndExport();

        Schema::create('yy_test_extra', function (Blueprint $table): void {
            $table->id();
        });

        $this->assertRefused($zip, 'Export and import between the same version.');
    }

    public function test_a_database_that_ran_other_migrations_is_refused_even_when_the_layout_matches(): void
    {
        $zip = $this->freshInstallAndExport();

        DB::table('migrations')->insert(['migration' => '2099_01_01_000000_something_else', 'batch' => 9]);

        $this->assertRefused($zip, 'Export and import between the same version.');
    }

    public function test_the_version_in_a_manifest_is_shown_only_when_it_is_a_plain_label(): void
    {
        $zip = $this->rewriteZip($this->freshInstallAndExport(), function (array &$entries): void {
            $manifest = $this->manifestOf($entries);
            $manifest['app_version'] = '0.0.9';
            $manifest['schema_fingerprint'] = str_repeat('b', 64);
            $this->putManifest($entries, $manifest);
        });

        $this->assertRefused($zip, '(version 0.0.9)');

        $odd = $this->rewriteZip($zip, function (array &$entries): void {
            $manifest = $this->manifestOf($entries);
            $manifest['app_version'] = '<script>1</script>';
            $this->putManifest($entries, $manifest);
        });

        $message = $this->assertRefused($odd, 'different version');
        $this->assertStringNotContainsString('script', $message);
    }

    public function test_a_database_with_no_tables_is_refused(): void
    {
        $zip = $this->freshInstallAndExport();

        Schema::dropAllTables();

        $before = $this->dataFolderFiles();

        try {
            app(Importer::class)->importFile($zip, $this->ownDatabaseSection());
            $this->fail('The import was not refused.');
        } catch (TransferException $exception) {
            $this->assertStringContainsString('no tables yet', $exception->getMessage());
        }

        $this->assertSame($before, $this->dataFolderFiles());
        $this->assertFalse(app(InstallState::class)->isInstalled());
    }

    // The database that imports -----------------------------------------------

    public function test_a_database_that_already_holds_rows_is_refused(): void
    {
        $zip = $this->freshInstallAndExport();

        User::query()->create(['name' => 'Already Here', 'email' => 'here@example.test', 'password' => 'a long and private passphrase']);

        $this->assertRefused($zip, 'already holds data (in the table "users")');
    }

    public function test_rows_in_a_table_of_the_export_other_than_users_also_refuse(): void
    {
        $zip = $this->freshInstallAndExport();

        DB::table('zz_test_accounts')->insert(['id' => 50, 'code' => 'x', 'title' => 'Here already']);

        $this->assertRefused($zip, 'already holds data (in the table "zz_test_accounts")');
    }

    public function test_rows_in_the_state_tables_do_not_count_as_data(): void
    {
        $zip = $this->freshInstallAndExport();

        DB::table('sessions')->insert(['id' => 'abc', 'payload' => 'p', 'last_activity' => 1]);
        DB::table('cache')->insert(['key' => 'k', 'value' => 'v', 'expiration' => 9999999999]);

        $summary = app(Importer::class)->importFile($zip, $this->ownDatabaseSection());

        $this->assertSame(17, $summary->rows());
    }

    // The settings and the files ----------------------------------------------

    public function test_a_settings_file_that_cannot_be_read_stops_the_command_and_is_left_alone(): void
    {
        $zip = $this->freshInstallAndExport();

        $path = $this->dataDirectory().DIRECTORY_SEPARATOR.'settings.json';
        file_put_contents($path, '{ damaged');
        $before = $this->stateOfInstall();

        [$exit, $output] = $this->artisanRun('anvil:import', ['file' => $zip]);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('cannot be read', $output);
        $this->assertSame($before, $this->stateOfInstall());
        $this->assertSame('{ damaged', file_get_contents($path));
    }

    public function test_settings_with_a_database_section_are_refused(): void
    {
        $zip = $this->rewriteZip($this->freshInstallAndExport(), function (array &$entries): void {
            $settings = json_decode($entries['data/settings.json'], true);
            $settings['database'] = $this->ownDatabaseSection();
            $this->replaceFile($entries, 'data/settings.json', json_encode($settings, JSON_PRETTY_PRINT));
        });

        $this->assertRefused($zip, 'include database settings');
    }

    public function test_settings_this_version_would_not_write_are_refused(): void
    {
        $zip = $this->rewriteZip($this->freshInstallAndExport(), function (array &$entries): void {
            $this->replaceFile($entries, 'data/settings.json', json_encode(['business' => ['name' => ''], 'chart_of_accounts' => 'template']));
        });

        $this->assertRefused($zip, 'does not accept');
    }

    public function test_settings_with_an_unknown_field_are_refused(): void
    {
        $zip = $this->rewriteZip($this->freshInstallAndExport(), function (array &$entries): void {
            $this->replaceFile($entries, 'data/settings.json', json_encode(['business' => ['name' => 'X'], 'owner_password' => 'secret']));
        });

        $this->assertRefused($zip, 'does not accept');
    }

    public function test_settings_that_are_not_json_are_refused(): void
    {
        $zip = $this->rewriteZip($this->freshInstallAndExport(), function (array &$entries): void {
            $this->replaceFile($entries, 'data/settings.json', 'not json at all');
        });

        $this->assertRefused($zip, 'not valid JSON');
    }

    #[DataProvider('accentsThatAreNotAccepted')]
    public function test_an_accent_that_is_not_a_hex_color_is_refused(string $contents): void
    {
        $zip = $this->rewriteZip($this->freshInstallAndExport(), function (array &$entries) use ($contents): void {
            $this->replaceFile($entries, 'data/branding.json', $contents);
        });

        $this->assertRefused($zip, 'not a color this version accepts');
    }

    /** @return array<string, array{0: string}> */
    public static function accentsThatAreNotAccepted(): array
    {
        return [
            'text that is not a color' => ['{"accent": "red"}'],
            'a color with an unknown field beside it' => ['{"accent": "#112233", "theme": "dark"}'],
            'a list' => ['["#112233"]'],
            'no JSON' => ['accent: #112233'],
            'an empty object' => ['{}'],
        ];
    }

    public function test_a_logo_that_is_not_a_png_is_refused(): void
    {
        $zip = $this->rewriteZip($this->freshInstallAndExport(), function (array &$entries): void {
            $this->replaceFile($entries, 'data/branding/logo.png', "GIF89a\x01\x00\x01\x00\x00\x00\x00;");
        });

        $this->assertRefused($zip, 'not a PNG picture');
    }

    public function test_a_logo_larger_than_this_version_keeps_is_refused(): void
    {
        $zip = $this->rewriteZip($this->freshInstallAndExport(), function (array &$entries): void {
            // The header of the test picture, claiming to be 5000 pixels wide.
            $this->replaceFile($entries, 'data/branding/logo.png', substr_replace($this->tinyPng(), pack('N', 5000), 16, 4));
        });

        $this->assertRefused($zip, 'not a PNG picture of the size this version keeps');
    }

    // Failures half-way -------------------------------------------------------

    public function test_a_row_that_points_at_a_parent_that_is_not_in_the_export_is_refused_and_nothing_stays(): void
    {
        $zip = $this->rewriteZip($this->freshInstallAndExport(), function (array &$entries): void {
            $this->changeRows($entries, 'zz_test_accounts', static function (array $rows): array {
                foreach ($rows as &$row) {
                    if ($row['id'] === '4' || $row['id'] === 4) {
                        $row['parent_id'] = '99';
                    }
                }

                return $rows;
            });
        });

        $this->assertRefused($zip, 'point at a row that is not in the export');
    }

    public function test_rows_that_point_at_each_other_and_at_a_row_outside_the_export_are_refused_and_nothing_stays(): void
    {
        $zip = $this->rewriteZip($this->freshInstallAndExport(), function (array &$entries): void {
            // Rows 2 and 3 name each other, which goes in, but row 4 now points at a row that is in neither.
            $this->changeRows($entries, 'zz_test_accounts', static function (array $rows): array {
                foreach ($rows as &$row) {
                    $row['parent_id'] = match ((string) $row['id']) {
                        '2' => '3', '3' => '2', '4' => '99', default => $row['parent_id'],
                    };
                }

                return $rows;
            });
        });

        $this->assertRefused($zip, 'point at a row that is not in the export');
    }

    public function test_when_the_database_refuses_a_row_every_row_before_it_is_rolled_back(): void
    {
        $zip = $this->rewriteZip($this->freshInstallAndExport(), function (array &$entries): void {
            // Users and accounts go in first and are fine. An entry for a user that does not exist
            // breaks a foreign key in the last table.
            $this->changeRows($entries, 'aa_test_entries', static function (array $rows): array {
                $rows[count($rows) - 1]['user_id'] = '99';

                return $rows;
            });
        });

        $message = $this->assertRefused($zip, 'The database refused the rows of the table "aa_test_entries"');

        // Nothing from the database is in the message, and the users that went in first are gone.
        $this->assertStringNotContainsString('SQLSTATE', $message);
        $this->assertSame(0, DB::table('users')->count());
        $this->assertSame(0, DB::table('zz_test_accounts')->count());
    }

    public function test_a_failure_after_the_files_are_written_puts_every_file_back_and_rolls_the_rows_back(): void
    {
        $zip = $this->freshInstallAndExport();

        // The new install already has branding of its own, which must survive a failed import.
        $ownSettings = (string) file_get_contents($this->dataDirectory().DIRECTORY_SEPARATOR.'settings.json');
        file_put_contents($this->dataDirectory().DIRECTORY_SEPARATOR.'branding.json', "{\n    \"accent\": \"#aa1122\"\n}\n");

        // The install marker is the last thing an import writes. A folder in its place
        // makes that last step fail, after the rows and the other files are in.
        mkdir($this->dataDirectory().DIRECTORY_SEPARATOR.InstallState::FILE);

        $before = $this->stateOfInstall();

        $message = $this->assertRefused($zip, 'Nothing was imported.');

        $this->assertStringContainsString('could not be replaced', $message);
        $this->assertSame($before, $this->stateOfInstall());
        $this->assertSame($ownSettings, file_get_contents($this->dataDirectory().DIRECTORY_SEPARATOR.'settings.json'));
        $this->assertSame("{\n    \"accent\": \"#aa1122\"\n}\n", file_get_contents($this->dataDirectory().DIRECTORY_SEPARATOR.'branding.json'));
        $this->assertFileDoesNotExist($this->dataDirectory().DIRECTORY_SEPARATOR.'branding'.DIRECTORY_SEPARATOR.'logo.png');
        $this->assertDirectoryDoesNotExist($this->dataDirectory().DIRECTORY_SEPARATOR.'branding');
        $this->assertSame(0, DB::table('users')->count());
        $this->assertSame([], glob($this->dataDirectory().DIRECTORY_SEPARATOR.'.*.tmp') ?: []);
    }

    public function test_the_import_can_be_run_again_after_a_failure_has_been_put_right(): void
    {
        $zip = $this->freshInstallAndExport();

        $marker = $this->dataDirectory().DIRECTORY_SEPARATOR.InstallState::FILE;
        mkdir($marker);

        $this->assertRefused($zip, 'Nothing was imported.');

        rmdir($marker);

        $summary = app(Importer::class)->importFile($zip, $this->ownDatabaseSection());

        $this->assertSame(17, $summary->rows());
        $this->assertTrue(app(InstallState::class)->isInstalled());
    }

    public function test_a_refused_file_is_not_left_open(): void
    {
        $zip = $this->rewriteZip($this->freshInstallAndExport(), function (array &$entries): void {
            $entries['tables/users.jsonl'] .= 'x';
        });

        $this->assertRefused($zip, 'does not match its checksum');

        // On Windows a file that is still open cannot be deleted.
        $this->assertTrue(unlink($zip));
    }
}
