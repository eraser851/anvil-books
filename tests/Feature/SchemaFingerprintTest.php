<?php

namespace Tests\Feature;

use Anvil\Core\SchemaFingerprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\RunsOnEngines;
use Tests\TestCase;

/**
 * The schema fingerprint against a real migrated database, on whichever engine
 * ANVIL_TEST_DB selected. Only SQLite has been run so far; on MySQL and MariaDB
 * the first test is the one that checks the cross-engine design.
 */
class SchemaFingerprintTest extends TestCase
{
    use RunsOnEngines;

    private const ADD_COLUMN = 'tests/Fixtures/migrations/add_column';

    private const RELATIONS = 'tests/Fixtures/migrations/relations';

    /** @var list<string> */
    private array $temporaryFiles = [];

    protected function tearDown(): void
    {
        foreach ($this->temporaryFiles as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }

        parent::tearDown();
    }

    public function test_a_fresh_migrate_matches_the_committed_fingerprint(): void
    {
        $expected = SchemaFingerprint::parseFile((string) file_get_contents(database_path('schema-fingerprint.json')));
        $live = SchemaFingerprint::describe(DB::connection());

        $this->assertSame(
            [],
            SchemaFingerprint::diff($expected['description'], $live),
            "The {$this->engine()} schema differs from database/schema-fingerprint.json."
        );
        $this->assertSame($expected['fingerprint'], SchemaFingerprint::hash($live));
    }

    public function test_the_committed_file_is_what_write_produces(): void
    {
        $path = $this->temporaryPath();

        [$exit, $output] = $this->artisanRun('anvil:schema:fingerprint', ['--write' => true, '--file' => $path]);

        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('Wrote ', $output);
        $this->assertSame(
            file_get_contents(database_path('schema-fingerprint.json')),
            file_get_contents($path),
            'database/schema-fingerprint.json is out of date. Regenerate it with: php artisan anvil:schema:fingerprint --write'
        );
    }

    public function test_check_passes_on_a_fresh_migrate(): void
    {
        [$exit, $output] = $this->artisanRun('anvil:schema:fingerprint', ['--check' => true]);

        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('Schema matches database/schema-fingerprint.json', $output);
        $this->assertStringContainsString($this->engine(), $output);
    }

    public function test_check_fails_when_a_column_is_added_and_names_it(): void
    {
        $this->migrate(self::ADD_COLUMN);

        [$exit, $output] = $this->artisanRun('anvil:schema:fingerprint', ['--check' => true]);

        $this->assertSame(1, $exit, $output);
        $this->assertStringContainsString('does not match database/schema-fingerprint.json', $output);
        $this->assertStringContainsString('+ column users.nickname: in the database (string, null, default none), but not expected', $output);
        $this->assertStringContainsString('anvil:schema:fingerprint --write', $output);
        $this->assertMatchesRegularExpression('/expected\s+[0-9a-f]{64}/', $output);
        $this->assertMatchesRegularExpression('/live\s+[0-9a-f]{64}/', $output);
    }

    public function test_check_names_a_missing_table(): void
    {
        Schema::drop('cache_locks');

        [$exit, $output] = $this->artisanRun('anvil:schema:fingerprint', ['--check' => true]);

        $this->assertSame(1, $exit, $output);
        $this->assertStringContainsString('- table cache_locks: expected, but not in the database', $output);
    }

    public function test_check_fails_when_the_expected_file_is_missing(): void
    {
        [$exit, $output] = $this->artisanRun('anvil:schema:fingerprint', ['--check' => true, '--file' => $this->temporaryPath()]);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('does not exist', $output);
        $this->assertStringContainsString('--write', $output);
    }

    public function test_check_fails_when_the_expected_file_was_edited_by_hand(): void
    {
        $path = $this->temporaryPath();
        file_put_contents($path, str_replace('"string"', '"text"', (string) file_get_contents(database_path('schema-fingerprint.json'))));

        [$exit, $output] = $this->artisanRun('anvil:schema:fingerprint', ['--check' => true, '--file' => $path]);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('edited by hand', $output);
    }

    public function test_write_and_check_cannot_be_used_together(): void
    {
        [$exit, $output] = $this->artisanRun('anvil:schema:fingerprint', ['--write' => true, '--check' => true]);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('not both', $output);
    }

    public function test_without_options_it_prints_the_live_fingerprint(): void
    {
        [$exit, $output] = $this->artisanRun('anvil:schema:fingerprint');

        $this->assertSame(0, $exit);
        $this->assertSame(SchemaFingerprint::compute(DB::connection()), trim($output));
    }

    public function test_the_migration_log_and_the_fingerprint_table_are_not_described(): void
    {
        $names = array_column(SchemaFingerprint::describe(DB::connection())['tables'], 'name');

        $this->assertContains('users', $names);
        $this->assertNotContains('migrations', $names);
        $this->assertNotContains('anvil_schema_fingerprint', $names);
        $this->assertSame($names, collect($names)->sort(SORT_STRING)->values()->all());
    }

    public function test_keys_indexes_and_defaults_are_described_the_same_on_every_engine(): void
    {
        $this->migrate(self::RELATIONS);

        $tables = collect(SchemaFingerprint::describe(DB::connection())['tables'])->keyBy('name');

        $this->assertSame([
            'name' => 'fixture_parents',
            'columns' => [
                ['name' => 'id', 'type' => 'integer', 'nullable' => false, 'default' => null],
                ['name' => 'name', 'type' => 'string', 'nullable' => false, 'default' => null],
            ],
            'primary_key' => ['id'],
            'unique' => [['name']],
            'indexes' => [],
            'foreign_keys' => [],
        ], $tables['fixture_parents']);

        $this->assertSame([
            'name' => 'fixture_children',
            'columns' => [
                ['name' => 'amount', 'type' => 'decimal', 'nullable' => false, 'default' => '0'],
                ['name' => 'code', 'type' => 'string', 'nullable' => false, 'default' => null],
                ['name' => 'created_at', 'type' => 'datetime', 'nullable' => false, 'default' => 'CURRENT_TIMESTAMP'],
                ['name' => 'fixture_parent_id', 'type' => 'integer', 'nullable' => false, 'default' => null],
                ['name' => 'flag', 'type' => 'boolean', 'nullable' => false, 'default' => '0'],
                ['name' => 'id', 'type' => 'integer', 'nullable' => false, 'default' => null],
                ['name' => 'notes', 'type' => 'text', 'nullable' => true, 'default' => null],
                ['name' => 'state', 'type' => 'string', 'nullable' => false, 'default' => 'draft'],
            ],
            'primary_key' => ['id'],
            'unique' => [['code']],
            'indexes' => [['state', 'code']],
            'foreign_keys' => [[
                'columns' => ['fixture_parent_id'],
                'references' => ['table' => 'fixture_parents', 'columns' => ['id']],
                'on_delete' => 'cascade',
            ]],
        ], $tables['fixture_children']);
    }

    /** Run a migration folder that exists only for the tests. */
    private function migrate(string $path): void
    {
        [$exit, $output] = $this->artisanRun('migrate', ['--path' => $path, '--force' => true]);

        $this->assertSame(0, $exit, $output);
    }

    private function temporaryPath(): string
    {
        $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.'anvil-fingerprint-'.bin2hex(random_bytes(6)).'.json';
        $this->temporaryFiles[] = $path;

        return $path;
    }
}
