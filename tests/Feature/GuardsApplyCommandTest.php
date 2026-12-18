<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\RunsOnEngines;
use Tests\TestCase;

/**
 * The anvil:guards:apply command. The no-op and never-cross-engines tests run
 * on every engine. The tests that apply SQL to a server run only on MySQL and
 * MariaDB, and are skipped on SQLite with a message.
 */
class GuardsApplyCommandTest extends TestCase
{
    use RunsOnEngines;

    private string $folder = '';

    protected function tearDown(): void
    {
        if ($this->folder !== '') {
            $this->removeFolder($this->folder);
        }

        parent::tearDown();
    }

    public function test_it_does_nothing_on_sqlite_and_exits_zero(): void
    {
        $this->requireEngine('sqlite');

        [$exit, $output] = $this->artisanRun('anvil:guards:apply');

        $this->assertSame(0, $exit);
        $this->assertStringContainsString('apply to MySQL and MariaDB only', $output);
        $this->assertStringContainsString('sqlite', $output);
    }

    public function test_the_shipped_guard_folders_hold_the_same_files_for_both_engines(): void
    {
        $names = [];

        foreach (['mysql', 'mariadb'] as $engine) {
            $names[$engine] = array_map('basename', glob(database_path("guards/{$engine}/*.sql")) ?: []);

            $this->assertNotSame([], $names[$engine], "database/guards/{$engine} should hold the ledger's guard pack.");
            $this->assertFileExists(database_path("guards/{$engine}/README.md"));
        }

        $this->assertSame($names['mysql'], $names['mariadb']);
    }

    public function test_it_reports_an_empty_pack_and_exits_zero(): void
    {
        $this->requireMysqlFamily();

        // An empty folder for this engine: the shipped pack is not empty.
        $this->writeGuard("{$this->engine()}/README.md", 'No SQL here.');

        [$exit, $output] = $this->artisanRun('anvil:guards:apply', ['--path' => $this->folder]);

        $this->assertSame(0, $exit);
        $this->assertStringContainsString('guard pack has no .sql files', $output);
    }

    public function test_it_never_runs_sql_from_a_folder_that_does_not_match_the_connection(): void
    {
        foreach (['mysql', 'mariadb', 'sqlite'] as $folder) {
            $this->writeGuard("{$folder}/0001_probe.sql", "create table guard_probe_{$folder} (id integer);");
        }

        [$exit, $output] = $this->artisanRun('anvil:guards:apply', ['--path' => $this->folder]);

        $this->assertSame(0, $exit, $output);
        $this->assertFalse(Schema::hasTable('guard_probe_sqlite'), 'A sqlite folder is never a guard pack.');

        foreach (['mysql', 'mariadb'] as $folder) {
            $this->assertSame(
                $folder === $this->engine(),
                Schema::hasTable("guard_probe_{$folder}"),
                "On {$this->engine()}, the {$folder} folder should ".($folder === $this->engine() ? '' : 'not ').'have run.'
            );
        }
    }

    public function test_pretend_lists_the_files_without_running_them(): void
    {
        $this->requireMysqlFamily();

        $this->writeGuard("{$this->engine()}/0002_second.sql", 'create table guard_pretend_b (id integer);');
        $this->writeGuard("{$this->engine()}/0001_first.sql", 'create table guard_pretend_a (id integer);');

        [$exit, $output] = $this->artisanRun('anvil:guards:apply', ['--path' => $this->folder, '--pretend' => true]);

        $this->assertSame(0, $exit, $output);
        $this->assertLessThan(strpos($output, '0002_second.sql'), strpos($output, '0001_first.sql'));
        $this->assertFalse(Schema::hasTable('guard_pretend_a'));
        $this->assertFalse(Schema::hasTable('guard_pretend_b'));
    }

    public function test_it_applies_each_file_whole_and_in_name_order(): void
    {
        $this->requireMysqlFamily();

        // Written out of order on purpose. The first file holds two statements.
        $this->writeGuard("{$this->engine()}/0010_third.sql", 'insert into guard_order (n) values (3);');
        $this->writeGuard("{$this->engine()}/0002_second.sql", 'insert into guard_order (n) values (2);');
        $this->writeGuard(
            "{$this->engine()}/0001_first.sql",
            "create table guard_order (id integer not null auto_increment primary key, n integer not null);\ninsert into guard_order (n) values (1);"
        );

        [$exit, $output] = $this->artisanRun('anvil:guards:apply', ['--path' => $this->folder]);

        $this->assertSame(0, $exit, $output);
        $this->assertSame([1, 2, 3], array_map('intval', DB::table('guard_order')->orderBy('id')->pluck('n')->all()));
        $this->assertStringContainsString('Applied 3 '.$this->engine().' guard files', $output);
    }

    public function test_a_failing_file_stops_the_run_with_a_non_zero_exit(): void
    {
        $this->requireMysqlFamily();

        $this->writeGuard("{$this->engine()}/0001_bad.sql", 'this is not sql;');
        $this->writeGuard("{$this->engine()}/0002_never.sql", 'create table guard_never (id integer);');

        [$exit, $output] = $this->artisanRun('anvil:guards:apply', ['--path' => $this->folder]);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('0001_bad.sql', $output);
        $this->assertFalse(Schema::hasTable('guard_never'));
    }

    private function writeGuard(string $relative, string $contents): void
    {
        if ($this->folder === '') {
            $this->folder = sys_get_temp_dir().DIRECTORY_SEPARATOR.'anvil-guards-'.bin2hex(random_bytes(6));
            mkdir($this->folder);
        }

        $path = $this->folder.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $relative);

        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0777, true);
        }

        file_put_contents($path, $contents);
    }

    private function removeFolder(string $folder): void
    {
        foreach (scandir($folder) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $path = $folder.DIRECTORY_SEPARATOR.$entry;

            is_dir($path) ? $this->removeFolder($path) : unlink($path);
        }

        rmdir($folder);
    }
}
