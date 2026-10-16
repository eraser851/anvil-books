<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\SkippedWithMessageException;
use ReflectionMethod;
use Tests\Concerns\RunsOnEngines;
use Tests\TestCase;

/**
 * The test harness itself: the helpers that skip a test for the wrong engine,
 * and the refusal to empty a server database that is not marked for testing.
 */
class RunsOnEnginesTest extends TestCase
{
    use RunsOnEngines;

    private ?string $engineBefore = null;

    private string|false $wipeBefore = false;

    protected function setUp(): void
    {
        $this->engineBefore = $_ENV['ANVIL_TEST_DB_ENGINE'] ?? null;
        $this->wipeBefore = getenv('ANVIL_TEST_DB_ALLOW_WIPE');

        parent::setUp();
    }

    protected function tearDown(): void
    {
        if ($this->engineBefore === null) {
            unset($_ENV['ANVIL_TEST_DB_ENGINE']);
        } else {
            $_ENV['ANVIL_TEST_DB_ENGINE'] = $this->engineBefore;
        }

        putenv($this->wipeBefore === false ? 'ANVIL_TEST_DB_ALLOW_WIPE' : 'ANVIL_TEST_DB_ALLOW_WIPE='.$this->wipeBefore);

        parent::tearDown();
    }

    public function test_the_engine_is_the_one_the_bootstrap_chose(): void
    {
        $this->assertContains($this->engine(), ['sqlite', 'mysql', 'mariadb']);
        $this->assertSame(config('database.default'), $this->engine());
    }

    public function test_the_trait_migrated_the_database_before_the_test(): void
    {
        $this->assertTrue(Schema::hasTable('users'));
        $this->assertTrue(Schema::hasTable('anvil_schema_fingerprint'));
    }

    public function test_a_test_that_needs_the_server_family_is_skipped_on_sqlite(): void
    {
        $_ENV['ANVIL_TEST_DB_ENGINE'] = 'sqlite';

        $this->expectException(SkippedWithMessageException::class);
        $this->expectExceptionMessage('needs MySQL or MariaDB');

        $this->requireMysqlFamily();
    }

    public function test_a_test_that_needs_the_server_family_runs_on_mysql_and_mariadb(): void
    {
        foreach (['mysql', 'mariadb'] as $engine) {
            $_ENV['ANVIL_TEST_DB_ENGINE'] = $engine;

            $this->requireMysqlFamily();
            $this->requireEngine($engine);
        }

        $this->addToAssertionCount(1);
    }

    public function test_a_test_for_another_engine_is_skipped_with_a_message(): void
    {
        $_ENV['ANVIL_TEST_DB_ENGINE'] = 'mariadb';

        $this->expectException(SkippedWithMessageException::class);
        $this->expectExceptionMessage('needs sqlite or mysql; the engine is mariadb');

        $this->requireEngine('sqlite', 'mysql');
    }

    public function test_it_refuses_to_empty_a_server_database_that_is_not_marked_for_testing(): void
    {
        $this->pretendToBeOn('mysql', 'important_data');

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('drop every table in the mysql database "important_data"');

        $this->callGuard();
    }

    public function test_it_allows_a_server_database_with_test_in_its_name(): void
    {
        $this->pretendToBeOn('mariadb', 'Anvil_TEST_db');

        $this->callGuard();

        $this->addToAssertionCount(1);
    }

    public function test_it_allows_any_server_database_when_wiping_is_switched_on(): void
    {
        $this->pretendToBeOn('mysql', 'ci_database');
        putenv('ANVIL_TEST_DB_ALLOW_WIPE=1');

        $this->callGuard();

        $this->addToAssertionCount(1);
    }

    public function test_sqlite_in_memory_needs_no_permission(): void
    {
        $this->pretendToBeOn('sqlite', ':memory:');

        $this->callGuard();

        $this->addToAssertionCount(1);
    }

    private function pretendToBeOn(string $engine, string $database): void
    {
        putenv('ANVIL_TEST_DB_ALLOW_WIPE');
        $_ENV['ANVIL_TEST_DB_ENGINE'] = $engine;
        config(['database.default' => $engine, "database.connections.{$engine}.database" => $database]);
    }

    private function callGuard(): void
    {
        (new ReflectionMethod($this, 'refuseToWipeARealDatabase'))->invoke($this);
    }
}
