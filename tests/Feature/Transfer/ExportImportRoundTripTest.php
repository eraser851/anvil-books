<?php

namespace Tests\Feature\Transfer;

use Anvil\Core\Clock;
use Anvil\Core\SchemaFingerprint;
use Anvil\Platform\Branding;
use Anvil\Platform\InstallState;
use Anvil\Platform\SetupCode;
use Anvil\Platform\Transfer\Importer;
use Anvil\Platform\Transfer\TableCatalog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\MovesAnInstall;
use Tests\TestCase;
use ZipArchive;

/**
 * Export, wipe, import: the install that comes out is the install that went in.
 *
 * Runs on whichever engine ANVIL_TEST_DB selects. Two tables exist only in
 * these tests (see MovesAnInstall), so what is proven here holds for any table
 * a migration adds later, not only for today's.
 */
class ExportImportRoundTripTest extends TestCase
{
    use MovesAnInstall;
    use RunsOnEngines;

    /** Export the filled install, wipe it, and return the export's path. */
    private function exportThenWipe(): string
    {
        $this->makeTransferTables();
        $this->fillInstall();

        $zip = $this->exportInstall();

        $this->wipeInstall();

        return $zip;
    }

    public function test_every_row_of_every_table_and_every_data_file_comes_back_identical(): void
    {
        $this->makeTransferTables();
        $this->fillInstall();

        $rows = $this->snapshot();
        $accent = (string) file_get_contents(app(Branding::class)->path());
        $logo = (string) file_get_contents(app(Branding::class)->logoPath());

        // Not a trivial comparison: the tables really hold the data.
        $this->assertSame([3, 4, 10], [count($rows['users']), count($rows['zz_test_accounts']), count($rows['aa_test_entries'])]);

        $zip = $this->exportInstall();
        $this->wipeInstall();

        // The new install is empty, and a setup code is waiting for it.
        $this->assertSame([], array_filter(array_map('count', $this->snapshot())), 'every table is empty');
        app(SetupCode::class)->current();
        $this->assertFileExists(app(SetupCode::class)->path());
        $this->assertFalse(app(InstallState::class)->isInstalled());

        [$exit, $output] = $this->artisanRun('anvil:import', ['file' => $zip]);

        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('Imported 17 rows into '.$this->exportedTableCount().' tables.', $output);

        // Every row of every table, compared as strings, in primary key order.
        $this->assertSame($rows, $this->snapshot());

        // The data files, byte for byte.
        $this->assertSame($accent, file_get_contents(app(Branding::class)->path()));
        $this->assertSame($logo, file_get_contents(app(Branding::class)->logoPath()));

        // The install counts as installed, and the setup code has done its job.
        $this->assertTrue(app(InstallState::class)->isInstalled());
        $this->assertFileDoesNotExist(app(SetupCode::class)->path());
        $this->assertSame([], glob($this->dataDirectory().DIRECTORY_SEPARATOR.'.*.tmp') ?: []);
    }

    public function test_settings_go_in_without_a_database_section_and_the_importing_install_keeps_its_own(): void
    {
        $this->makeTransferTables();
        $this->fillInstall();

        $zip = $this->exportInstall();
        $entries = $this->zipEntries($zip);

        // In the export: the business, the time zone and the chart, and nothing about a database.
        $exported = json_decode($entries['data/settings.json'], true, 8, JSON_THROW_ON_ERROR);
        $this->assertSame(['business', 'timezone', 'chart_of_accounts'], array_keys($exported));
        $this->assertSame('America/Chicago', $exported['timezone']);
        $this->assertSame(['name' => 'Harbor Studio', 'address' => "1 Dock Road\nTown"], $exported['business']);

        foreach ($entries as $name => $contents) {
            $this->assertStringNotContainsString(self::SOURCE_DATABASE_PASSWORD, $contents, "the database password is in {$name}");
            $this->assertStringNotContainsString('source-host.example.test', $contents, "the database host is in {$name}");
        }

        $this->wipeInstall();
        $this->artisanRun('anvil:import', ['file' => $zip]);

        $saved = json_decode((string) file_get_contents($this->dataDirectory().DIRECTORY_SEPARATOR.'settings.json'), true, 8, JSON_THROW_ON_ERROR);

        $this->assertSame(['database', 'business', 'timezone', 'chart_of_accounts'], array_keys($saved));
        $this->assertSame('America/Chicago', $saved['timezone'], 'an import keeps the time zone the export carries');
        $this->assertSame('America/Chicago', Clock::zone());
        $this->assertSame($this->ownDatabaseSection(), $saved['database']);
        $this->assertSame($exported['business'], $saved['business']);
        $this->assertSame('template', $saved['chart_of_accounts']);
        $this->assertStringNotContainsString(self::SOURCE_DATABASE_PASSWORD, (string) file_get_contents($this->dataDirectory().DIRECTORY_SEPARATOR.'settings.json'));
    }

    public function test_the_manifest_describes_the_export_and_every_hash_matches_its_file(): void
    {
        $this->makeTransferTables();
        $this->fillInstall();

        $entries = $this->zipEntries($this->exportInstall());
        $manifest = $this->manifestOf($entries);

        $this->assertSame('anvil-export', $manifest['format']);
        $this->assertSame(2, $manifest['format_version']);
        $this->assertSame('books', $manifest['product']);
        $this->assertNull($manifest['app_version'], 'the application has no version setting yet');
        $this->assertSame(SchemaFingerprint::compute(DB::connection()), $manifest['schema_fingerprint']);
        $this->assertSame(SchemaFingerprint::FORMAT, $manifest['schema_format']);
        $this->assertSame($this->engine(), $manifest['database_driver']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $manifest['created_at']);
        $this->assertSame(TableCatalog::migrationLog(DB::connection()), $manifest['migrations']);
        $this->assertNotSame([], $manifest['migrations']);

        // The tables, in an order a table comes after the tables it points to,
        // with the number of rows each file holds.
        $this->assertSame(['users', 'zz_test_accounts', 'aa_test_entries'], $this->filledTablesOnly(array_column($manifest['tables'], 'name')));
        $this->assertSame(['users' => 3, 'zz_test_accounts' => 4, 'aa_test_entries' => 10], array_filter(array_column($manifest['tables'], 'rows', 'name')));

        foreach ($manifest['tables'] as $table) {
            $this->assertSame('tables/'.$table['name'].'.jsonl', $table['file']);
            $this->assertSame($table['rows'], substr_count($entries[$table['file']], "\n"));
        }

        // A SHA-256 of every file in the ZIP except the manifest, and of nothing else.
        $files = array_keys($entries);
        sort($files);
        $this->assertSame(
            ['data/branding.json', 'data/branding/logo.png', 'data/settings.json', 'manifest.json', 'tables/aa_test_entries.jsonl', 'tables/users.jsonl', 'tables/zz_test_accounts.jsonl'],
            array_values(array_filter($files, static fn (string $file): bool => ! str_starts_with($file, 'tables/') || substr_count($entries[$file], "\n") > 0))
        );

        $listed = array_keys($manifest['files']);
        sort($listed);
        $this->assertSame(array_values(array_diff($files, ['manifest.json'])), $listed);

        foreach ($manifest['files'] as $path => $hash) {
            $this->assertSame(hash('sha256', $entries[$path]), $hash, "the hash of {$path}");
        }
    }

    public function test_tables_that_hold_the_state_of_one_install_are_not_exported(): void
    {
        $this->makeTransferTables();
        $this->fillInstall();

        $this->assertSame(1, DB::table('sessions')->count());
        $this->assertSame(1, DB::table('cache')->count());

        $zip = $this->exportInstall();
        $entries = $this->zipEntries($zip);
        $names = array_column($this->manifestOf($entries)['tables'], 'name');

        foreach (['sessions', 'cache', 'cache_locks', 'jobs', 'job_batches', 'failed_jobs', 'password_reset_tokens', 'migrations', 'anvil_schema_fingerprint'] as $table) {
            $this->assertNotContains($table, $names, "{$table} is exported");
            $this->assertArrayNotHasKey("tables/{$table}.jsonl", $entries);
        }

        foreach ($entries as $name => $contents) {
            $this->assertStringNotContainsString('session-one', $contents, "a session is in {$name}");
        }

        $this->wipeInstall();
        $fingerprintRows = DB::table('anvil_schema_fingerprint')->count();
        $migrations = DB::table('migrations')->count();

        $this->artisanRun('anvil:import', ['file' => $zip]);

        $this->assertSame(0, DB::table('sessions')->count());
        $this->assertSame(0, DB::table('cache')->count());
        $this->assertSame($fingerprintRows, DB::table('anvil_schema_fingerprint')->count(), 'the importing database keeps the history of its own layout');
        $this->assertSame($migrations, DB::table('migrations')->count(), 'the importing database keeps its own migration log');
    }

    public function test_a_table_that_only_the_test_knows_is_exported_and_imported_after_the_tables_it_points_to(): void
    {
        $zip = $this->exportThenWipe();

        // The order the tables are filled in: the one with two foreign keys comes last,
        // although its name comes first in the alphabet.
        $entries = $this->zipEntries($zip);
        $this->assertSame(['users', 'zz_test_accounts', 'aa_test_entries'], $this->filledTablesOnly(array_column($this->manifestOf($entries)['tables'], 'name')));

        $summary = app(Importer::class)->importFile($zip, $this->ownDatabaseSection());

        $this->assertSame(['users' => 3, 'zz_test_accounts' => 4, 'aa_test_entries' => 10], array_filter($summary->tables));
        $this->assertSame(17, $summary->rows());
        $this->assertSame(10, DB::table('aa_test_entries')->count());

        // The foreign keys hold.
        $this->assertSame(0, DB::table('aa_test_entries')->whereNotIn('user_id', DB::table('users')->select('id'))->count());
    }

    public function test_rows_come_out_in_primary_key_order_and_a_table_that_points_at_itself_goes_in_parent_first(): void
    {
        $this->makeTransferTables();
        $this->fillInstall();

        $zip = $this->exportInstall();
        $entries = $this->zipEntries($zip);

        // Row 1 points at row 3, and row 4 at row 1, and the file is in primary key order.
        $lines = array_map(static fn (string $line): array => json_decode($line, true), explode("\n", trim($entries['tables/zz_test_accounts.jsonl'])));
        $this->assertSame(['1', '2', '3', '4'], array_map(static fn (array $row): string => (string) $row['id'], $lines));
        $this->assertSame(['3', null, null, '1'], array_map(static fn (array $row): ?string => $row['parent_id'], $lines));

        $before = $this->snapshot();
        $this->wipeInstall();

        $this->artisanRun('anvil:import', ['file' => $zip]);

        $this->assertSame($before['zz_test_accounts'], $this->snapshot()['zz_test_accounts']);
        $this->assertSame('3', (string) DB::table('zz_test_accounts')->where('id', 1)->value('parent_id'));
        $this->assertSame('1', (string) DB::table('zz_test_accounts')->where('id', 4)->value('parent_id'));
    }

    public function test_a_long_chain_of_parents_goes_in_parent_first_even_when_it_spans_several_inserts(): void
    {
        $this->makeTransferTables();
        DB::table('users')->insert(['id' => 1, 'name' => 'Only', 'email' => 'only@example.test', 'password' => Hash::make('x')]);

        // 250 accounts, each the child of the next one: in primary key order every
        // parent comes after its child, and the rows do not fit in one insert.
        // (Stored root first, as the database needs; the export reads them in key order.)
        foreach (array_chunk(range(250, 1), 50) as $chunk) {
            DB::table('zz_test_accounts')->insert(array_map(static fn (int $id): array => [
                'id' => $id,
                'parent_id' => $id === 250 ? null : $id + 1,
                'code' => 'C'.$id,
                'title' => 'Account '.$id,
            ], $chunk));
        }

        $rows = $this->snapshot();
        $this->assertCount(250, $rows['zz_test_accounts']);

        $zip = $this->exportInstall();
        $this->wipeInstall();

        $summary = app(Importer::class)->importFile($zip, $this->ownDatabaseSection());

        $this->assertSame(250, $summary->tables['zz_test_accounts']);
        $this->assertSame($rows, $this->snapshot());
    }

    public function test_a_row_that_is_its_own_parent_goes_in(): void
    {
        $this->makeTransferTables();
        DB::table('users')->insert(['id' => 1, 'name' => 'Only', 'email' => 'only@example.test', 'password' => Hash::make('x')]);
        DB::table('zz_test_accounts')->insert(['id' => 5, 'parent_id' => null, 'code' => 'S', 'title' => 'Itself']);
        DB::table('zz_test_accounts')->where('id', 5)->update(['parent_id' => 5]);

        $rows = $this->snapshot();
        $zip = $this->exportInstall();
        $this->wipeInstall();

        app(Importer::class)->importFile($zip, $this->ownDatabaseSection());

        $this->assertSame($rows, $this->snapshot());
    }

    public function test_rows_that_point_at_each_other_go_in_and_get_their_links_back(): void
    {
        $this->makeTransferTables();
        DB::table('users')->insert(['id' => 1, 'name' => 'Only', 'email' => 'only@example.test', 'password' => Hash::make('x')]);

        // Two rows that each name the other (as the two sides of a transfer do), a loop of three
        // (7 to 8 to 9 and back), a row hanging off the loop, and an ordinary pair of parent and child.
        $rows = [
            ['id' => 5, 'code' => 'A'], ['id' => 6, 'code' => 'B'],
            ['id' => 7, 'code' => 'L1'], ['id' => 8, 'code' => 'L2'], ['id' => 9, 'code' => 'L3'],
            ['id' => 10, 'code' => 'Off'], ['id' => 11, 'code' => 'Root'], ['id' => 12, 'code' => 'Leaf'],
        ];
        DB::table('zz_test_accounts')->insert(array_map(static fn (array $row): array => $row + ['parent_id' => null, 'title' => 'Account '.$row['code']], $rows));
        foreach ([5 => 6, 6 => 5, 7 => 8, 8 => 9, 9 => 7, 10 => 8, 12 => 11] as $id => $parent) {
            DB::table('zz_test_accounts')->where('id', $id)->update(['parent_id' => $parent]);
        }

        $before = $this->snapshot();
        $zip = $this->exportInstall();
        $this->wipeInstall();

        $summary = app(Importer::class)->importFile($zip, $this->ownDatabaseSection());

        $this->assertSame(8, $summary->tables['zz_test_accounts']);
        $this->assertSame($before, $this->snapshot());
        $this->assertSame(['5' => '6', '6' => '5', '7' => '8', '8' => '9', '9' => '7', '10' => '8', '11' => '', '12' => '11'],
            DB::table('zz_test_accounts')->orderBy('id')->pluck('parent_id', 'id')->mapWithKeys(static fn ($parent, $id): array => [(string) $id => (string) $parent])->all());
    }

    public function test_values_that_look_like_numbers_stay_exactly_what_they_were(): void
    {
        $this->makeTransferTables();
        $this->fillInstall();

        $zip = $this->exportInstall();
        $entries = $this->zipEntries($zip);

        // In the file every value is a string or null, never a JSON number.
        foreach (['users', 'zz_test_accounts', 'aa_test_entries'] as $table) {
            foreach (explode("\n", trim($entries["tables/{$table}.jsonl"])) as $line) {
                foreach (json_decode($line, true) as $column => $value) {
                    $this->assertTrue($value === null || is_string($value), "{$table}.{$column} is not a string in the file");
                }
            }
        }

        $this->assertStringContainsString('"reference":"0012"', $entries['tables/aa_test_entries.jsonl']);
        $this->assertStringContainsString('"reference":"1.50"', $entries['tables/aa_test_entries.jsonl']);
        $this->assertStringContainsString('"reference":"1e3"', $entries['tables/aa_test_entries.jsonl']);

        $this->wipeInstall();
        $this->artisanRun('anvil:import', ['file' => $zip]);

        $this->assertSame(
            ['0012', '1.50', ' 12 ', '1e3', '+7', '-0', '', 'null', '(none)', '0x1A'],
            DB::table('aa_test_entries')->orderBy('id')->pluck('reference')->all()
        );
        $this->assertSame(['0012', '1.50', '1000', '+7'], [
            (string) DB::table('zz_test_accounts')->where('id', 1)->value('code'),
            (string) DB::table('zz_test_accounts')->where('id', 2)->value('code'),
            (string) DB::table('zz_test_accounts')->where('id', 3)->value('code'),
            (string) DB::table('zz_test_accounts')->where('id', 4)->value('code'),
        ]);
    }

    public function test_empty_text_stays_empty_and_null_stays_null(): void
    {
        $zip = $this->exportThenWipe();

        $this->artisanRun('anvil:import', ['file' => $zip]);

        $this->assertSame('', DB::table('zz_test_accounts')->where('id', 3)->value('notes'));
        $this->assertNull(DB::table('zz_test_accounts')->where('id', 1)->value('notes'));
        $this->assertSame('NULL', DB::table('zz_test_accounts')->where('id', 4)->value('notes'));
        $this->assertSame('', DB::table('aa_test_entries')->where('id', 7)->value('reference'));
        $this->assertNull(DB::table('users')->where('id', 2)->value('created_at'));
    }

    public function test_line_breaks_quotes_slashes_accents_and_emoji_come_back_unchanged(): void
    {
        $zip = $this->exportThenWipe();

        $this->artisanRun('anvil:import', ['file' => $zip]);

        $this->assertSame('Zoë Müller 日本語', DB::table('users')->where('id', 1)->value('name'));
        $this->assertSame("Lee\r\nLine two", DB::table('users')->where('id', 2)->value('name'));
        $this->assertSame('😀 "quoted" \\back\\ /forward/ <tag> & more', DB::table('users')->where('id', 7)->value('name'));
        $this->assertSame("two\nlines\n", DB::table('zz_test_accounts')->where('id', 2)->value('notes'));
    }

    public function test_a_binary_column_is_written_as_base64_and_comes_back_as_the_same_bytes(): void
    {
        $this->makeTransferTables();
        $this->fillInstall();

        // Bytes that are not valid text cannot go into JSON as they are.
        $bytes = "\xff\xfe\x00\x80binary\xc3";
        DB::table('zz_test_accounts')->where('id', 2)->update(['stamp' => $bytes]);

        $zip = $this->exportInstall();
        $entries = $this->zipEntries($zip);
        $manifest = $this->manifestOf($entries);
        $accounts = collect($manifest['tables'])->firstWhere('name', 'zz_test_accounts');

        $this->assertSame(['stamp'], $accounts['binary_columns']);
        $this->assertStringContainsString('"stamp":"'.base64_encode($bytes).'"', $entries['tables/zz_test_accounts.jsonl']);

        $this->wipeInstall();
        $this->artisanRun('anvil:import', ['file' => $zip]);

        $this->assertSame(bin2hex($bytes), bin2hex((string) DB::table('zz_test_accounts')->where('id', 2)->value('stamp')));
        $this->assertSame(bin2hex("\x00\x01stamp\x7f"), bin2hex((string) DB::table('zz_test_accounts')->where('id', 3)->value('stamp')));
    }

    public function test_more_rows_than_one_page_and_one_insert_hold_together(): void
    {
        $this->makeTransferTables();
        $this->fillInstall();

        // 10 rows exist; add enough for several pages of the export and several inserts of the import.
        $now = '2026-10-20 12:00:00';

        foreach (array_chunk(range(11, 1310), 200) as $chunk) {
            DB::table('aa_test_entries')->insert(array_map(static fn (int $id): array => [
                'id' => $id,
                'user_id' => 1,
                'account_id' => null,
                'reference' => 'R'.$id,
                'amount' => '12.34',
                'booked_on' => '2026-03-05',
                'cleared' => 0,
                'posted_at' => $now,
            ], $chunk));
        }

        $rows = $this->snapshot();
        $this->assertCount(1310, $rows['aa_test_entries']);

        $zip = $this->exportInstall();
        $this->wipeInstall();

        $this->artisanRun('anvil:import', ['file' => $zip]);

        $this->assertSame($rows, $this->snapshot());
    }

    public function test_a_table_with_no_rows_is_exported_as_an_empty_file(): void
    {
        $this->makeTransferTables();
        DB::table('users')->insert(['id' => 1, 'name' => 'Only', 'email' => 'only@example.test', 'password' => Hash::make('x')]);

        $entries = $this->zipEntries($this->exportInstall());

        $this->assertSame('', $entries['tables/aa_test_entries.jsonl']);
        $this->assertSame(0, collect($this->manifestOf($entries)['tables'])->firstWhere('name', 'aa_test_entries')['rows']);
        $this->assertArrayNotHasKey('data/settings.json', $entries, 'no settings file, nothing to carry');
        $this->assertArrayNotHasKey('data/branding.json', $entries);
        $this->assertArrayNotHasKey('data/branding/logo.png', $entries);
    }

    public function test_an_account_from_the_export_can_sign_in_after_the_import(): void
    {
        $zip = $this->exportThenWipe();

        app(Importer::class)->importFile($zip, $this->ownDatabaseSection());

        auth()->logout();

        $this->post('/login', ['email' => 'zoe@example.test', 'password' => 'Known password one'])->assertRedirect(route('home'));
        $this->assertAuthenticated();
        $this->assertTrue(Hash::check('Known password three', (string) DB::table('users')->where('id', 7)->value('password')));
    }

    public function test_folder_entries_that_another_zip_tool_adds_are_ignored(): void
    {
        $zip = $this->exportThenWipe();

        // Some tools write an entry for each folder. It is not a file, so it is not a problem.
        $archive = new ZipArchive;
        $this->assertTrue($archive->open($zip));
        $archive->addEmptyDir('tables');
        $archive->addEmptyDir('data');
        $archive->addEmptyDir('data/branding');
        $this->assertTrue($archive->close());

        $summary = app(Importer::class)->importFile($zip, $this->ownDatabaseSection());

        $this->assertSame(17, $summary->rows());
    }

    public function test_importing_the_same_export_twice_is_refused_the_second_time(): void
    {
        $zip = $this->exportThenWipe();

        $first = app(Importer::class)->importFile($zip, $this->ownDatabaseSection());
        $this->assertSame(17, $first->rows());

        $after = $this->stateOfInstall();

        [$exit, $output] = $this->artisanRun('anvil:import', ['file' => $zip]);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('already holds data', $output);
        $this->assertSame($after, $this->stateOfInstall());
    }
}
