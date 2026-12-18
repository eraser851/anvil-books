<?php

namespace Tests\Feature\Transfer;

use Anvil\Platform\InstallState;
use Anvil\Platform\Transfer\ExportArchive;
use Anvil\Platform\Transfer\Exporter;
use Anvil\Platform\Transfer\TransferException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\MovesAnInstall;
use Tests\TestCase;

/**
 * php artisan anvil:export and anvil:import.
 */
class TransferCommandsTest extends TestCase
{
    use MovesAnInstall;
    use RunsOnEngines;

    private function exportsFolder(): string
    {
        return $this->dataDirectory().DIRECTORY_SEPARATOR.'exports';
    }

    /** @return list<string> */
    private function filesIn(string $folder): array
    {
        return array_values(array_diff(scandir($folder) ?: [], ['.', '..']));
    }

    // anvil:export ------------------------------------------------------------

    public function test_the_export_goes_into_the_exports_folder_of_the_data_folder_by_default(): void
    {
        $this->makeTransferTables();
        $this->fillInstall();

        [$exit, $output] = $this->artisanRun('anvil:export');

        $this->assertSame(0, $exit, $output);

        $files = $this->filesIn($this->exportsFolder());
        $this->assertCount(1, $files, 'one file, and no temporary leftovers');
        $this->assertMatchesRegularExpression('/^anvil-books-export-\d{8}-\d{6}\.zip$/', $files[0]);

        // What it says: the numbers, the place, and the warning about what the file holds.
        $this->assertStringContainsString('Exported 17 rows from '.$this->exportedTableCount().' tables', $output);
        $this->assertStringContainsString($this->exportsFolder().DIRECTORY_SEPARATOR.$files[0], $output);
        $this->assertStringContainsString('password hashes', $output);

        // The file is a good export.
        $archive = ExportArchive::open($this->exportsFolder().DIRECTORY_SEPARATOR.$files[0]);
        $this->assertSame(['users', 'zz_test_accounts', 'aa_test_entries'], $this->filledTablesOnly($archive->manifest()->tableNames()));
        $archive->close();
    }

    public function test_the_export_file_is_private_to_its_owner(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('Windows has no file modes. The data folder is protected by its own permissions there.');
        }

        $this->artisanRun('anvil:export');

        $file = $this->exportsFolder().DIRECTORY_SEPARATOR.$this->filesIn($this->exportsFolder())[0];

        $this->assertSame(0600, fileperms($file) & 0777);
        $this->assertSame(0700, fileperms($this->exportsFolder()) & 0777);
    }

    public function test_output_names_the_file_to_write(): void
    {
        $target = $this->scratch().DIRECTORY_SEPARATOR.'my-books.zip';

        [$exit, $output] = $this->artisanRun('anvil:export', ['--output' => $target]);

        $this->assertSame(0, $exit, $output);
        $this->assertFileExists($target);
        $this->assertSame(['my-books.zip'], $this->filesIn($this->scratch()));
        $this->assertDirectoryDoesNotExist($this->exportsFolder());
    }

    public function test_a_file_that_exists_is_never_replaced(): void
    {
        $target = $this->scratch().DIRECTORY_SEPARATOR.'my-books.zip';
        file_put_contents($target, 'precious');

        [$exit, $output] = $this->artisanRun('anvil:export', ['--output' => $target]);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('already exists', $output);
        $this->assertSame('precious', file_get_contents($target));
    }

    public function test_an_export_is_never_written_inside_the_public_folder(): void
    {
        $this->artisanRun('anvil:export');

        foreach ([
            public_path('books-export.zip'),
            public_path('sub'.DIRECTORY_SEPARATOR.'books-export.zip'),
            public_path().DIRECTORY_SEPARATOR.'..'.DIRECTORY_SEPARATOR.'public'.DIRECTORY_SEPARATOR.'books-export.zip',
        ] as $target) {
            [$exit, $output] = $this->artisanRun('anvil:export', ['--output' => $target]);

            $this->assertSame(1, $exit, $target);
            $this->assertStringContainsString('never written inside the public folder', $output);
            $this->assertFileDoesNotExist($target);
        }

        $this->assertDirectoryDoesNotExist(public_path('sub'));
    }

    public function test_the_public_folder_is_refused_for_the_exporter_itself_too(): void
    {
        $this->expectException(TransferException::class);
        $this->expectExceptionMessage('never written inside the public folder');

        app(Exporter::class)->export(public_path('x.zip'));
    }

    public function test_a_relative_path_is_taken_from_where_the_command_runs(): void
    {
        $before = getcwd();
        chdir($this->scratch());

        try {
            [$exit, $output] = $this->artisanRun('anvil:export', ['--output' => 'relative.zip']);
        } finally {
            chdir((string) $before);
        }

        $this->assertSame(0, $exit, $output);
        $this->assertFileExists($this->scratch().DIRECTORY_SEPARATOR.'relative.zip');
    }

    public function test_an_install_that_is_not_set_up_has_nothing_to_export(): void
    {
        unlink(app(InstallState::class)->path());

        [$exit, $output] = $this->artisanRun('anvil:export');

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('Setup has not finished', $output);
        $this->assertDirectoryDoesNotExist($this->exportsFolder());
    }

    public function test_a_settings_file_that_cannot_be_read_stops_the_export_and_leaves_nothing_behind(): void
    {
        file_put_contents($this->dataDirectory().DIRECTORY_SEPARATOR.'settings.json', '{ damaged');
        $target = $this->scratch().DIRECTORY_SEPARATOR.'my-books.zip';

        [$exit, $output] = $this->artisanRun('anvil:export', ['--output' => $target]);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('settings file in the data folder could not be read', $output);
        $this->assertSame([], $this->filesIn($this->scratch()));
        $this->assertSame('{ damaged', file_get_contents($this->dataDirectory().DIRECTORY_SEPARATOR.'settings.json'));
    }

    public function test_leftovers_of_an_export_that_died_are_swept_up_but_nothing_else(): void
    {
        $folder = $this->scratch();
        $old = $folder.DIRECTORY_SEPARATOR.'.anvil-export-0123456789abcdef.table';
        $fresh = $folder.DIRECTORY_SEPARATOR.'.anvil-export-fedcba9876543210.zip';
        $keep = $folder.DIRECTORY_SEPARATOR.'anvil-books-export-old.zip';
        $other = $folder.DIRECTORY_SEPARATOR.'.hidden-notes';

        foreach ([$old, $fresh, $keep, $other] as $path) {
            file_put_contents($path, 'x');
        }

        touch($old, time() - 7200);
        touch($keep, time() - 7200);
        touch($other, time() - 7200);

        $this->artisanRun('anvil:export', ['--output' => $folder.DIRECTORY_SEPARATOR.'new.zip']);

        $this->assertFileDoesNotExist($old, 'a leftover older than an hour is deleted');
        $this->assertFileExists($fresh, 'a recent one may belong to an export that is still running');
        $this->assertFileExists($keep, 'a finished export is never deleted');
        $this->assertFileExists($other);
        $this->assertFileExists($folder.DIRECTORY_SEPARATOR.'new.zip');
    }

    public function test_a_failure_in_the_middle_leaves_no_file_under_the_real_name_and_no_temporary_files(): void
    {
        if ($this->engine() !== 'sqlite') {
            $this->markTestSkipped('Bytes that are not text cannot be put into a text column on MySQL or MariaDB.');
        }

        $this->makeTransferTables();
        $this->fillInstall();

        // A text column that holds bytes which are not valid text fails the export after the first tables are written.
        DB::table('zz_test_accounts')->where('id', 2)->update(['title' => "bad \xff bytes"]);
        $target = $this->scratch().DIRECTORY_SEPARATOR.'my-books.zip';

        [$exit, $output] = $this->artisanRun('anvil:export', ['--output' => $target]);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('The column "title" in the table "zz_test_accounts"', $output);
        $this->assertSame([], $this->filesIn($this->scratch()));
    }

    public function test_tables_that_point_at_each_other_stop_an_export_and_are_named(): void
    {
        // Other engines refuse to make the first table while the second does not exist.
        $this->requireEngine('sqlite');

        Schema::create('cyc_a', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('b_id')->nullable();
            $table->foreign('b_id')->references('id')->on('cyc_b');
        });
        Schema::create('cyc_b', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('a_id')->nullable();
            $table->foreign('a_id')->references('id')->on('cyc_a');
        });

        $target = $this->scratch().DIRECTORY_SEPARATOR.'my-books.zip';

        [$exit, $output] = $this->artisanRun('anvil:export', ['--output' => $target]);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('in a circle: cyc_a, cyc_b.', $output);
        $this->assertSame([], $this->filesIn($this->scratch()));
    }

    public function test_a_table_with_a_foreign_key_to_a_table_that_exports_leave_out_stops_the_export(): void
    {
        Schema::create('zz_session_notes', function (Blueprint $table): void {
            $table->id();
            $table->string('session_id');
            $table->foreign('session_id')->references('id')->on('sessions');
        });

        [$exit, $output] = $this->artisanRun('anvil:export', ['--output' => $this->scratch().DIRECTORY_SEPARATOR.'my-books.zip']);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('The table "zz_session_notes" has a foreign key to the table "sessions", which exports leave out.', $output);
        $this->assertSame([], $this->filesIn($this->scratch()));
    }

    // anvil:import ------------------------------------------------------------

    public function test_import_says_what_it_brought_in_and_who_can_sign_in(): void
    {
        $this->makeTransferTables();
        $this->fillInstall();
        $zip = $this->exportInstall();
        $this->wipeInstall();

        [$exit, $output] = $this->artisanRun('anvil:import', ['file' => $zip]);

        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('Imported 17 rows into '.$this->exportedTableCount().' tables.', $output);
        $this->assertStringContainsString('Sign in with an account from the install the export came from.', $output);
        $this->assertSame(3, DB::table('users')->count());
    }

    public function test_import_names_the_problem_and_exits_with_an_error(): void
    {
        $file = $this->scratch().DIRECTORY_SEPARATOR.'broken.zip';
        file_put_contents($file, 'not a zip');

        [$exit, $output] = $this->artisanRun('anvil:import', ['file' => $file]);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('not a ZIP file', $output);
    }

    public function test_import_refuses_a_database_that_has_data_and_changes_nothing(): void
    {
        $this->makeTransferTables();
        $this->fillInstall();
        $zip = $this->exportInstall();

        // Importing an export into the install it came from: the rows are still there.
        $before = $this->stateOfInstall();

        [$exit, $output] = $this->artisanRun('anvil:import', ['file' => $zip]);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('already holds data', $output);
        $this->assertSame($before, $this->stateOfInstall());
    }

    public function test_import_keeps_the_install_marker_of_an_install_that_was_already_set_up(): void
    {
        $this->makeTransferTables();
        $this->fillInstall();
        $zip = $this->exportInstall();

        // An install that finished setup but whose database is empty: rows go, files stay.
        DB::table('aa_test_entries')->delete();
        DB::table('zz_test_accounts')->update(['parent_id' => null]);
        DB::table('zz_test_accounts')->delete();
        DB::table('users')->delete();

        $marker = (string) file_get_contents(app(InstallState::class)->path());

        [$exit, $output] = $this->artisanRun('anvil:import', ['file' => $zip]);

        $this->assertSame(0, $exit, $output);
        $this->assertSame($marker, file_get_contents(app(InstallState::class)->path()), 'the time setup finished is not rewritten');
        $this->assertSame(3, DB::table('users')->count());
    }
}
