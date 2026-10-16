<?php

namespace Tests\Feature;

use Anvil\Core\SchemaFingerprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\RunsOnEngines;
use Tests\TestCase;

/**
 * The anvil_schema_fingerprint table, and the listener that fills it after a
 * migration run. Runs on whichever engine ANVIL_TEST_DB selected.
 */
class SchemaFingerprintRecordingTest extends TestCase
{
    use RunsOnEngines;

    private const ADD_COLUMN = 'tests/Fixtures/migrations/add_column';

    public function test_the_fingerprint_table_has_the_expected_columns(): void
    {
        $this->assertTrue(Schema::hasTable('anvil_schema_fingerprint'));
        $this->assertTrue(Schema::hasColumns('anvil_schema_fingerprint', ['id', 'fingerprint', 'recorded_at', 'app_version']));

        $columns = collect(Schema::getColumns('anvil_schema_fingerprint'))->keyBy('name');

        $this->assertFalse($columns['fingerprint']['nullable']);
        $this->assertFalse($columns['recorded_at']['nullable']);
        $this->assertTrue($columns['app_version']['nullable']);
    }

    public function test_migrate_records_the_live_fingerprint_in_one_row(): void
    {
        // The trait ran "migrate:fresh" before this test.
        $rows = DB::table('anvil_schema_fingerprint')->get();

        $this->assertCount(1, $rows);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $rows[0]->fingerprint);
        $this->assertSame(SchemaFingerprint::compute(DB::connection()), $rows[0]->fingerprint);
        $this->assertNotNull($rows[0]->recorded_at);
        $this->assertNull($rows[0]->app_version);
    }

    public function test_the_row_holds_the_app_version_when_the_application_has_one(): void
    {
        config(['anvil.version' => '0.1.0-test']);

        $this->migrate(self::ADD_COLUMN);

        $this->assertSame(
            [null, '0.1.0-test'],
            DB::table('anvil_schema_fingerprint')->orderBy('id')->pluck('app_version')->all()
        );
    }

    public function test_another_migration_run_adds_a_row_with_the_new_fingerprint(): void
    {
        $before = DB::table('anvil_schema_fingerprint')->value('fingerprint');

        $this->migrate(self::ADD_COLUMN);

        $rows = DB::table('anvil_schema_fingerprint')->orderBy('id')->get();

        $this->assertCount(2, $rows);
        $this->assertSame($before, $rows[0]->fingerprint);
        $this->assertNotSame($before, $rows[1]->fingerprint);
        $this->assertSame(SchemaFingerprint::compute(DB::connection()), $rows[1]->fingerprint);
    }

    public function test_a_rollback_records_the_fingerprint_it_leaves_behind(): void
    {
        $before = DB::table('anvil_schema_fingerprint')->value('fingerprint');

        $this->migrate(self::ADD_COLUMN);

        [$exit, $output] = $this->artisanRun('migrate:rollback', ['--path' => self::ADD_COLUMN, '--force' => true]);

        $this->assertSame(0, $exit, $output);

        $rows = DB::table('anvil_schema_fingerprint')->orderBy('id')->pluck('fingerprint')->all();

        $this->assertCount(3, $rows);
        $this->assertSame($before, $rows[2]);
        $this->assertNotSame($before, $rows[1]);
    }

    public function test_a_pretend_run_records_nothing(): void
    {
        [$exit, $output] = $this->artisanRun('migrate', ['--path' => self::ADD_COLUMN, '--pretend' => true, '--force' => true]);

        $this->assertSame(0, $exit, $output);
        $this->assertSame(1, DB::table('anvil_schema_fingerprint')->count());
    }

    public function test_a_run_with_nothing_to_migrate_records_nothing(): void
    {
        [$exit, $output] = $this->artisanRun('migrate', ['--force' => true]);

        $this->assertSame(0, $exit, $output);
        $this->assertSame(1, DB::table('anvil_schema_fingerprint')->count());
    }

    public function test_record_returns_null_when_the_table_does_not_exist(): void
    {
        Schema::drop('anvil_schema_fingerprint');

        $this->assertNull(SchemaFingerprint::record(DB::connection()));
    }

    private function migrate(string $path): void
    {
        [$exit, $output] = $this->artisanRun('migrate', ['--path' => $path, '--force' => true]);

        $this->assertSame(0, $exit, $output);
    }
}
