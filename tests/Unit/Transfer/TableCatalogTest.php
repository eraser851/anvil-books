<?php

namespace Tests\Unit\Transfer;

use Anvil\Core\SchemaFingerprint;
use Anvil\Platform\Transfer\ExportFormat;
use Anvil\Platform\Transfer\TableCatalog;
use Anvil\Platform\Transfer\TableInfo;
use Anvil\Platform\Transfer\TransferException;
use Tests\TestCase;

/**
 * Which tables travel, in which order they are filled, and what is known
 * about each. All of it is read from the schema, so these tests feed the
 * rules hand-written rows and need no database.
 */
class TableCatalogTest extends TestCase
{
    // The order ---------------------------------------------------------------

    public function test_a_table_comes_after_every_table_it_depends_on(): void
    {
        $order = TableCatalog::order([
            'invoices' => ['clients', 'users'],
            'clients' => ['users'],
            'users' => [],
        ]);

        $this->assertSame(['users', 'clients', 'invoices'], $order);
    }

    public function test_tables_that_are_ready_together_are_in_name_order_whatever_order_they_were_given_in(): void
    {
        $dependencies = ['zebra' => [], 'apple' => [], 'mango' => ['zebra'], 'berry' => ['apple']];

        $order = TableCatalog::order($dependencies);

        $this->assertSame(['apple', 'zebra', 'berry', 'mango'], $order);
        $this->assertSame($order, TableCatalog::order(array_reverse($dependencies, true)));
    }

    public function test_the_wrong_order_alphabetically_is_put_right(): void
    {
        $this->assertSame(['users', 'zz_accounts', 'aa_entries'], TableCatalog::order([
            'aa_entries' => ['users', 'zz_accounts'],
            'users' => [],
            'zz_accounts' => [],
        ]));
    }

    public function test_a_diamond_of_dependencies_is_ordered(): void
    {
        $order = TableCatalog::order(['d' => ['b', 'c'], 'b' => ['a'], 'c' => ['a'], 'a' => []]);

        $this->assertSame(['a', 'b', 'c', 'd'], $order);
    }

    public function test_no_tables_give_no_order(): void
    {
        $this->assertSame([], TableCatalog::order([]));
    }

    public function test_tables_that_point_at_each_other_are_refused_and_named(): void
    {
        try {
            TableCatalog::order(['orders' => ['customers'], 'customers' => ['orders'], 'users' => []]);
            $this->fail('A circle was accepted.');
        } catch (TransferException $exception) {
            $this->assertStringContainsString('in a circle: customers, orders.', $exception->getMessage());
            $this->assertStringContainsString('cannot be exported or imported', $exception->getMessage());
            $this->assertStringNotContainsString('users', $exception->getMessage());
        }
    }

    public function test_a_longer_circle_is_named_without_the_tables_that_only_wait_on_it(): void
    {
        try {
            TableCatalog::order([
                'a' => ['c'],
                'b' => ['a'],
                'c' => ['b'],
                'waits_on_the_circle' => ['a'],
                'waits_on_that' => ['waits_on_the_circle'],
                'fine' => [],
            ]);
            $this->fail('A circle was accepted.');
        } catch (TransferException $exception) {
            $this->assertStringContainsString('in a circle: a, b, c.', $exception->getMessage());
        }
    }

    // What is known about a table ---------------------------------------------

    /** @return list<array<string, mixed>> */
    private function column(string $name, string $type, array $more = []): array
    {
        return $more + ['name' => $name, 'type_name' => $type, 'type' => $type, 'nullable' => false, 'default' => null, 'auto_increment' => false, 'comment' => null, 'generation' => null];
    }

    public function test_columns_the_database_works_out_by_itself_are_not_exported(): void
    {
        $table = TableInfo::fromSchema('mysql', 'prices', [
            $this->column('id', 'bigint unsigned', ['auto_increment' => true]),
            $this->column('net', 'decimal(12,2)'),
            $this->column('gross', 'decimal(12,2)', ['generation' => ['type' => 'stored', 'expression' => 'net * 1.2']]),
            $this->column('label', 'varchar(255)'),
            $this->column('shout', 'varchar(255)', ['generation' => ['type' => 'virtual', 'expression' => 'upper(label)']]),
        ], [], []);

        $this->assertSame(['id', 'net', 'label'], $table->columns);
    }

    public function test_columns_that_hold_bytes_are_found_by_their_type_on_every_engine(): void
    {
        foreach (['sqlite' => ['blob', 'blob'], 'mysql' => ['longblob', 'varbinary(16)'], 'mariadb' => ['blob', 'binary(16)']] as $engine => [$first, $second]) {
            $table = TableInfo::fromSchema($engine, 'files', [
                $this->column('id', 'integer'),
                $this->column('title', 'varchar(255)'),
                $this->column('contents', $first),
                $this->column('token', $second),
                $this->column('body', 'longtext'),
            ], [], []);

            $this->assertSame(['contents', 'token'], $table->binaryColumns, $engine);
        }
    }

    public function test_the_primary_key_gives_the_order_and_a_table_without_one_is_ordered_by_all_its_columns(): void
    {
        $columns = [$this->column('a', 'integer'), $this->column('b', 'integer'), $this->column('c', 'text')];

        $keyed = TableInfo::fromSchema('sqlite', 't', $columns, [
            ['name' => 't_b_index', 'columns' => ['c'], 'type' => null, 'unique' => false, 'primary' => false],
            ['name' => 'primary', 'columns' => ['b', 'a'], 'type' => null, 'unique' => true, 'primary' => true],
        ], []);
        $keyless = TableInfo::fromSchema('sqlite', 't', $columns, [], []);

        $this->assertSame(['b', 'a'], $keyed->orderBy());
        $this->assertSame(['a', 'b', 'c'], $keyless->orderBy());
    }

    public function test_foreign_keys_to_other_tables_are_dependencies_and_to_the_same_table_are_self_references(): void
    {
        $table = TableInfo::fromSchema('mysql', 'accounts', [$this->column('id', 'bigint')], [], [
            ['name' => 'a_user_fk', 'columns' => ['user_id'], 'foreign_schema' => 'db', 'foreign_table' => 'app_users', 'foreign_columns' => ['id'], 'on_update' => 'no action', 'on_delete' => 'cascade'],
            ['name' => 'a_user_fk2', 'columns' => ['reviewer_id'], 'foreign_schema' => 'db', 'foreign_table' => 'app_users', 'foreign_columns' => ['id'], 'on_update' => 'no action', 'on_delete' => 'cascade'],
            ['name' => 'a_parent_fk', 'columns' => ['parent_id'], 'foreign_schema' => 'db', 'foreign_table' => 'app_accounts', 'foreign_columns' => ['id'], 'on_update' => 'no action', 'on_delete' => 'restrict'],
            ['name' => 'a_group_fk', 'columns' => ['group_id'], 'foreign_schema' => 'db', 'foreign_table' => 'app_groups', 'foreign_columns' => ['id'], 'on_update' => 'no action', 'on_delete' => 'restrict'],
        ], 'app_');

        // The table prefix is taken off, and a table that is pointed at twice is listed once.
        $this->assertSame(['groups', 'users'], $table->dependsOn);
        $this->assertSame([['columns' => ['parent_id'], 'references' => ['id']]], $table->selfReferences);
    }

    public function test_the_laravel_tables_that_hold_state_are_excluded_with_a_reason_each(): void
    {
        $exclusions = TableCatalog::exclusions();

        foreach (['sessions', 'cache', 'cache_locks', 'jobs', 'job_batches', 'failed_jobs', 'password_reset_tokens'] as $table) {
            $this->assertArrayHasKey($table, $exclusions);
            $this->assertArrayHasKey($table, ExportFormat::EXCLUDED_TABLES);
        }

        // The migrations log and the fingerprint table are left out as well.
        foreach (SchemaFingerprint::excludedTables() as $table) {
            $this->assertArrayHasKey($table, $exclusions);
        }

        foreach ($exclusions as $table => $reason) {
            $this->assertNotSame('', trim($reason), "{$table} has no reason");
        }

        $this->assertArrayNotHasKey('users', $exclusions, 'the accounts are what an owner moves');
    }
}
