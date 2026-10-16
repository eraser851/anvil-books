<?php

namespace Tests\Unit;

use Anvil\Core\SchemaFingerprint;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Pure tests of the schema fingerprint rules: no application, no database.
 *
 * The MySQL and MariaDB samples below are written by hand from Laravel's
 * schema inspection code and the engines' documented behavior. They are not
 * captured from a running server, so they prove the rules, not the engines.
 */
class SchemaFingerprintTest extends TestCase
{
    /**
     * @return array<string, array{string, string, string}>
     */
    public static function nativeTypes(): array
    {
        return [
            // SQLite: the loose declared types Laravel's SQLite grammar writes.
            'sqlite integer' => ['sqlite', 'integer', 'integer'],
            'sqlite varchar' => ['sqlite', 'varchar', 'string'],
            'sqlite text' => ['sqlite', 'text', 'text'],
            'sqlite numeric' => ['sqlite', 'numeric', 'decimal'],
            'sqlite float' => ['sqlite', 'float', 'float'],
            'sqlite double' => ['sqlite', 'double', 'float'],
            'sqlite boolean' => ['sqlite', 'tinyint(1)', 'boolean'],
            'sqlite date' => ['sqlite', 'date', 'date'],
            'sqlite time' => ['sqlite', 'time', 'time'],
            'sqlite datetime' => ['sqlite', 'datetime', 'datetime'],
            'sqlite blob' => ['sqlite', 'blob', 'binary'],
            'sqlite native json' => ['sqlite', 'json', 'text'],
            'sqlite geometry' => ['sqlite', 'geometry', 'geometry'],

            // MySQL 8: column_type from information_schema.
            'mysql bigint unsigned' => ['mysql', 'bigint unsigned', 'integer'],
            'mysql int' => ['mysql', 'int', 'integer'],
            'mysql int unsigned' => ['mysql', 'int unsigned', 'integer'],
            'mysql mediumint' => ['mysql', 'mediumint', 'integer'],
            'mysql smallint unsigned' => ['mysql', 'smallint unsigned', 'integer'],
            'mysql tinyint' => ['mysql', 'tinyint', 'integer'],
            'mysql boolean' => ['mysql', 'tinyint(1)', 'boolean'],
            'mysql year' => ['mysql', 'year', 'integer'],
            'mysql varchar' => ['mysql', 'varchar(255)', 'string'],
            'mysql char' => ['mysql', 'char(36)', 'string'],
            'mysql enum' => ['mysql', "enum('draft','sent','paid')", 'string'],
            'mysql set' => ['mysql', "set('a','b')", 'string'],
            'mysql tinytext' => ['mysql', 'tinytext', 'text'],
            'mysql text' => ['mysql', 'text', 'text'],
            'mysql mediumtext' => ['mysql', 'mediumtext', 'text'],
            'mysql longtext' => ['mysql', 'longtext', 'text'],
            'mysql json' => ['mysql', 'json', 'text'],
            'mysql decimal' => ['mysql', 'decimal(12,2)', 'decimal'],
            'mysql decimal unsigned' => ['mysql', 'decimal(8,2) unsigned', 'decimal'],
            'mysql float' => ['mysql', 'float', 'float'],
            'mysql double' => ['mysql', 'double', 'float'],
            'mysql date' => ['mysql', 'date', 'date'],
            'mysql time with precision' => ['mysql', 'time(3)', 'time'],
            'mysql datetime' => ['mysql', 'datetime', 'datetime'],
            'mysql datetime with precision' => ['mysql', 'datetime(6)', 'datetime'],
            'mysql timestamp' => ['mysql', 'timestamp', 'datetime'],
            'mysql timestamp with precision' => ['mysql', 'timestamp(3)', 'datetime'],
            'mysql blob' => ['mysql', 'blob', 'binary'],
            'mysql varbinary' => ['mysql', 'varbinary(16)', 'binary'],
            'mysql binary' => ['mysql', 'binary(16)', 'binary'],
            'mysql point' => ['mysql', 'point', 'geometry'],
            'mysql uppercase' => ['mysql', 'BIGINT UNSIGNED', 'integer'],

            // MariaDB 11.8: column_type keeps display widths and has no json type.
            'mariadb bigint' => ['mariadb', 'bigint(20) unsigned', 'integer'],
            'mariadb int' => ['mariadb', 'int(11)', 'integer'],
            'mariadb smallint' => ['mariadb', 'smallint(5) unsigned', 'integer'],
            'mariadb tinyint' => ['mariadb', 'tinyint(4)', 'integer'],
            'mariadb unsigned tinyint' => ['mariadb', 'tinyint(3) unsigned', 'integer'],
            'mariadb boolean' => ['mariadb', 'tinyint(1)', 'boolean'],
            'mariadb varchar' => ['mariadb', 'varchar(255)', 'string'],
            'mariadb uuid' => ['mariadb', 'uuid', 'string'],
            'mariadb inet6' => ['mariadb', 'inet6', 'string'],
            'mariadb enum' => ['mariadb', "enum('a','b')", 'string'],
            'mariadb longtext (how json is stored)' => ['mariadb', 'longtext', 'text'],
            'mariadb text' => ['mariadb', 'text', 'text'],
            'mariadb decimal' => ['mariadb', 'decimal(12,2)', 'decimal'],
            'mariadb double' => ['mariadb', 'double', 'float'],
            'mariadb timestamp' => ['mariadb', 'timestamp', 'datetime'],
            'mariadb datetime with precision' => ['mariadb', 'datetime(6)', 'datetime'],
            'mariadb blob' => ['mariadb', 'blob', 'binary'],
            'mariadb geometry' => ['mariadb', 'geometry', 'geometry'],

            // Unknown types are kept by name, so they show up in a diff.
            'unknown mysql type' => ['mysql', 'bit(1)', 'other:bit'],
            'unknown mariadb type' => ['mariadb', 'vector(3)', 'other:vector'],
            'unknown sqlite type' => ['sqlite', 'money', 'other:money'],
            'empty type' => ['sqlite', '', 'other:'],
        ];
    }

    #[DataProvider('nativeTypes')]
    public function test_native_types_map_to_the_shared_families(string $engine, string $native, string $family): void
    {
        $this->assertSame($family, SchemaFingerprint::typeFamily($engine, $native));
    }

    /**
     * @return array<string, array{mixed, string, ?string}>
     */
    public static function defaults(): array
    {
        return [
            'no default' => [null, 'string', null],
            'mariadb DEFAULT NULL' => ['NULL', 'datetime', null],
            'sqlite quoted string' => ["'draft'", 'string', 'draft'],
            'mysql unquoted string' => ['draft', 'string', 'draft'],
            'mariadb quoted string' => ["'draft'", 'string', 'draft'],
            'empty string, quoted' => ["''", 'string', ''],
            'empty string, mysql' => ['', 'string', ''],
            'quote inside a string' => ["'it''s'", 'string', "it's"],
            'quoted text that reads like NULL stays text' => ["'null'", 'string', 'null'],
            'sqlite integer 0' => ["'0'", 'integer', '0'],
            'mysql integer 0' => ['0', 'integer', '0'],
            'negative integer' => ['-5', 'integer', '-5'],
            'mysql decimal zero' => ['0.00', 'decimal', '0'],
            'sqlite decimal zero' => ["'0'", 'decimal', '0'],
            'decimal with fraction' => ['1.50', 'decimal', '1.5'],
            'decimal whole number' => ['100.00', 'decimal', '100'],
            'float' => ["'0.5'", 'float', '0.5'],
            'sqlite boolean false' => ["'0'", 'boolean', '0'],
            'sqlite boolean true' => ["'1'", 'boolean', '1'],
            'mysql boolean true' => ['1', 'boolean', '1'],
            'boolean as word' => ['true', 'boolean', '1'],
            'current timestamp' => ['CURRENT_TIMESTAMP', 'datetime', 'CURRENT_TIMESTAMP'],
            'mariadb current timestamp' => ['current_timestamp()', 'datetime', 'CURRENT_TIMESTAMP'],
            'current timestamp with precision' => ['CURRENT_TIMESTAMP(6)', 'datetime', 'CURRENT_TIMESTAMP'],
            'now function' => ['now()', 'datetime', 'CURRENT_TIMESTAMP'],
            'current date in parentheses' => ['(CURDATE())', 'date', 'CURRENT_DATE'],
            'current date word' => ['CURRENT_DATE', 'date', 'CURRENT_DATE'],
            'fixed date' => ["'2026-01-31'", 'date', '2026-01-31'],
            'a string that is a time function name stays text' => ['now()', 'string', 'now()'],
        ];
    }

    #[DataProvider('defaults')]
    public function test_defaults_are_written_the_same_way_on_every_engine(mixed $raw, string $family, ?string $expected): void
    {
        $this->assertSame($expected, SchemaFingerprint::normalizeDefault($raw, $family));
    }

    public function test_no_action_and_restrict_are_one_delete_rule(): void
    {
        $this->assertSame('restrict', SchemaFingerprint::deleteRule('NO ACTION'));
        $this->assertSame('restrict', SchemaFingerprint::deleteRule('no action'));
        $this->assertSame('restrict', SchemaFingerprint::deleteRule('RESTRICT'));
        $this->assertSame('restrict', SchemaFingerprint::deleteRule(''));
        $this->assertSame('cascade', SchemaFingerprint::deleteRule('CASCADE'));
        $this->assertSame('set null', SchemaFingerprint::deleteRule('SET NULL'));
        $this->assertSame('set default', SchemaFingerprint::deleteRule('set default'));
    }

    /**
     * One table as each engine's schema inspection reports it. It is the table
     * made by tests/Fixtures/migrations/relations (fixture_children).
     *
     * @return array<string, array{string, array<int, array<string, mixed>>, array<int, array<string, mixed>>, array<int, array<string, mixed>>}>
     */
    public static function theSameTableOnEachEngine(): array
    {
        $column = static fn (string $name, string $type, bool $nullable, ?string $default): array => [
            'name' => $name,
            'type_name' => strtok($type, ' ('),
            'type' => $type,
            'collation' => null,
            'nullable' => $nullable,
            'default' => $default,
            'auto_increment' => false,
            'comment' => null,
            'generation' => null,
        ];

        $index = static fn (string $name, array $columns, bool $unique, bool $primary): array => [
            'name' => $name,
            'columns' => $columns,
            'type' => null,
            'unique' => $unique,
            'primary' => $primary,
        ];

        $foreignKey = static fn (?string $name, string $onDelete): array => [
            'name' => $name,
            'columns' => ['fixture_parent_id'],
            'foreign_schema' => null,
            'foreign_table' => 'fixture_parents',
            'foreign_columns' => ['id'],
            'on_update' => 'no action',
            'on_delete' => $onDelete,
        ];

        return [
            'sqlite' => [
                'sqlite',
                [
                    $column('id', 'integer', false, null),
                    $column('fixture_parent_id', 'integer', false, null),
                    $column('code', 'varchar', false, null),
                    $column('state', 'varchar', false, "'draft'"),
                    $column('amount', 'numeric', false, "'0'"),
                    $column('flag', 'tinyint(1)', false, "'0'"),
                    $column('notes', 'text', true, null),
                    $column('created_at', 'datetime', false, 'CURRENT_TIMESTAMP'),
                ],
                [
                    $index('primary', ['id'], true, true),
                    $index('fixture_children_code_unique', ['code'], true, false),
                    $index('fixture_children_state_code_index', ['state', 'code'], false, false),
                ],
                [$foreignKey(null, 'cascade')],
            ],
            'mysql' => [
                'mysql',
                [
                    $column('id', 'bigint unsigned', false, null),
                    $column('fixture_parent_id', 'bigint unsigned', false, null),
                    $column('code', 'varchar(40)', false, null),
                    $column('state', 'varchar(20)', false, 'draft'),
                    $column('amount', 'decimal(12,2)', false, '0.00'),
                    $column('flag', 'tinyint(1)', false, '0'),
                    $column('notes', 'text', true, null),
                    $column('created_at', 'timestamp', false, 'CURRENT_TIMESTAMP'),
                ],
                [
                    $index('primary', ['id'], true, true),
                    $index('fixture_children_code_unique', ['code'], true, false),
                    $index('fixture_children_state_code_index', ['state', 'code'], false, false),
                    // The index MySQL adds by itself for the foreign key.
                    $index('fixture_children_fixture_parent_id_foreign', ['fixture_parent_id'], false, false),
                ],
                [$foreignKey('fixture_children_fixture_parent_id_foreign', 'cascade')],
            ],
            'mariadb' => [
                'mariadb',
                [
                    $column('id', 'bigint(20) unsigned', false, null),
                    $column('fixture_parent_id', 'bigint(20) unsigned', false, null),
                    $column('code', 'varchar(40)', false, null),
                    $column('state', 'varchar(20)', false, "'draft'"),
                    $column('amount', 'decimal(12,2)', false, '0.00'),
                    $column('flag', 'tinyint(1)', false, '0'),
                    $column('notes', 'text', true, 'NULL'),
                    $column('created_at', 'timestamp', false, 'current_timestamp()'),
                ],
                [
                    $index('primary', ['id'], true, true),
                    $index('fixture_children_code_unique', ['code'], true, false),
                    $index('fixture_children_state_code_index', ['state', 'code'], false, false),
                    $index('fixture_children_fixture_parent_id_foreign', ['fixture_parent_id'], false, false),
                ],
                [$foreignKey('fixture_children_fixture_parent_id_foreign', 'cascade')],
            ],
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $columns
     * @param  array<int, array<string, mixed>>  $indexes
     * @param  array<int, array<string, mixed>>  $foreignKeys
     */
    #[DataProvider('theSameTableOnEachEngine')]
    public function test_each_engines_rows_describe_the_table_as_expected(string $engine, array $columns, array $indexes, array $foreignKeys): void
    {
        $table = SchemaFingerprint::describeTable($engine, 'fixture_children', $columns, $indexes, $foreignKeys);

        $this->assertSame(self::expectedFixtureTable(), $table);
    }

    public function test_the_same_table_gives_the_same_fingerprint_on_all_three_engines(): void
    {
        $hashes = [];

        foreach (self::theSameTableOnEachEngine() as $engine => [$driver, $columns, $indexes, $foreignKeys]) {
            $description = [
                'format' => SchemaFingerprint::FORMAT,
                'tables' => [SchemaFingerprint::describeTable($driver, 'fixture_children', $columns, $indexes, $foreignKeys)],
            ];

            $hashes[$engine] = SchemaFingerprint::hash($description);
        }

        $this->assertCount(3, $hashes);
        $this->assertCount(1, array_unique($hashes), 'The three engines gave different fingerprints: '.json_encode($hashes));
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $hashes['sqlite']);
    }

    public function test_an_explicit_index_on_a_foreign_key_column_is_kept(): void
    {
        [, $columns, $indexes, $foreignKeys] = self::theSameTableOnEachEngine()['mysql'];

        // A person-made index with its own name is not the one MySQL adds for the key.
        $indexes[] = ['name' => 'children_by_parent', 'columns' => ['fixture_parent_id'], 'type' => 'btree', 'unique' => false, 'primary' => false];

        $table = SchemaFingerprint::describeTable('mysql', 'fixture_children', $columns, $indexes, $foreignKeys);

        $this->assertContains(['fixture_parent_id'], $table['indexes']);
    }

    public function test_an_unspecified_delete_rule_matches_on_all_engines(): void
    {
        $rows = [
            'sqlite' => 'no action',
            'mysql' => 'no action',
            'mariadb' => 'restrict',
        ];

        foreach ($rows as $engine => $rule) {
            $table = SchemaFingerprint::describeTable($engine, 't', [], [], [[
                'name' => $engine === 'sqlite' ? null : 't_p_foreign',
                'columns' => ['p'],
                'foreign_table' => 'p',
                'foreign_columns' => ['id'],
                'on_delete' => $rule,
            ]]);

            $this->assertSame('restrict', $table['foreign_keys'][0]['on_delete'], $engine);
        }
    }

    public function test_a_table_prefix_is_not_part_of_the_description(): void
    {
        $table = SchemaFingerprint::describeTable('mysql', 'child', [], [], [[
            'name' => 'x_child_parent_id_foreign',
            'columns' => ['parent_id'],
            'foreign_table' => 'x_parent',
            'foreign_columns' => ['id'],
            'on_delete' => 'cascade',
        ]], 'x_');

        $this->assertSame('parent', $table['foreign_keys'][0]['references']['table']);
    }

    public function test_lists_do_not_depend_on_the_order_the_engine_returns_them_in(): void
    {
        $columns = [
            ['name' => 'b', 'type' => 'text', 'nullable' => true, 'default' => null],
            ['name' => 'a', 'type' => 'integer', 'nullable' => false, 'default' => null],
        ];
        $indexes = [
            ['name' => 'i2', 'columns' => ['b'], 'unique' => false, 'primary' => false],
            ['name' => 'i1', 'columns' => ['a'], 'unique' => false, 'primary' => false],
        ];

        $forward = SchemaFingerprint::describeTable('sqlite', 't', $columns, $indexes, []);
        $backward = SchemaFingerprint::describeTable('sqlite', 't', array_reverse($columns), array_reverse($indexes), []);

        $this->assertSame($forward, $backward);
        $this->assertSame(['a', 'b'], array_column($forward['columns'], 'name'));
        $this->assertSame([['a'], ['b']], $forward['indexes']);
    }

    public function test_the_order_of_columns_inside_a_composite_index_matters(): void
    {
        $one = SchemaFingerprint::describeTable('sqlite', 't', [], [['name' => 'i', 'columns' => ['a', 'b'], 'unique' => false, 'primary' => false]], []);
        $two = SchemaFingerprint::describeTable('sqlite', 't', [], [['name' => 'i', 'columns' => ['b', 'a'], 'unique' => false, 'primary' => false]], []);

        $this->assertNotSame($one['indexes'], $two['indexes']);
    }

    public function test_the_hash_is_sha256_of_the_canonical_json(): void
    {
        $description = ['format' => 1, 'tables' => []];

        $this->assertSame('{"format":1,"tables":[]}', SchemaFingerprint::canonicalJson($description));
        $this->assertSame(hash('sha256', '{"format":1,"tables":[]}'), SchemaFingerprint::hash($description));
    }

    public function test_a_changed_type_family_changes_the_fingerprint(): void
    {
        $text = ['format' => 1, 'tables' => [['name' => 't', 'columns' => [['name' => 'c', 'type' => 'text', 'nullable' => false, 'default' => null]]]]];
        $string = ['format' => 1, 'tables' => [['name' => 't', 'columns' => [['name' => 'c', 'type' => 'string', 'nullable' => false, 'default' => null]]]]];

        $this->assertNotSame(SchemaFingerprint::hash($text), SchemaFingerprint::hash($string));
    }

    public function test_the_expected_file_round_trips_and_has_two_space_indentation(): void
    {
        $description = ['format' => 1, 'tables' => [self::expectedFixtureTable()]];

        $contents = SchemaFingerprint::fileContents($description);

        $this->assertStringEndsWith("}\n", $contents);
        $this->assertStringContainsString("\n  \"fingerprint\": \"".SchemaFingerprint::hash($description)."\",\n", $contents);
        $this->assertStringNotContainsString("\t", $contents);

        $parsed = SchemaFingerprint::parseFile($contents);

        $this->assertSame(SchemaFingerprint::hash($description), $parsed['fingerprint']);
        $this->assertSame($description, $parsed['description']);
    }

    public function test_a_file_edited_by_hand_is_refused(): void
    {
        $contents = SchemaFingerprint::fileContents(['format' => 1, 'tables' => [self::expectedFixtureTable()]]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('edited by hand');

        // Change one column's type without changing the recorded hash.
        SchemaFingerprint::parseFile(str_replace('"string"', '"text"', $contents));
    }

    public function test_a_file_that_is_not_json_or_has_the_wrong_shape_is_refused(): void
    {
        foreach (['', 'not json', '[]', '{"fingerprint":"abc","description":{"tables":[]}}', '{"fingerprint":"'.str_repeat('a', 64).'"}'] as $contents) {
            try {
                SchemaFingerprint::parseFile($contents);
                $this->fail("Expected a refusal for: {$contents}");
            } catch (InvalidArgumentException $e) {
                $this->assertNotSame('', $e->getMessage());
            }
        }
    }

    public function test_identical_descriptions_have_no_differences(): void
    {
        $description = ['format' => 1, 'tables' => [self::expectedFixtureTable()]];

        $this->assertSame([], SchemaFingerprint::diff($description, $description));
    }

    public function test_the_diff_names_every_kind_of_change(): void
    {
        $expected = ['format' => 1, 'tables' => [self::expectedFixtureTable(), ['name' => 'gone'] + self::emptyTable()]];

        $actualTable = self::expectedFixtureTable();
        $actualTable['columns'][] = ['name' => 'extra', 'type' => 'string', 'nullable' => true, 'default' => null];
        $actualTable['columns'] = array_values(array_filter($actualTable['columns'], fn (array $c) => $c['name'] !== 'notes'));

        foreach ($actualTable['columns'] as &$column) {
            if ($column['name'] === 'fixture_parent_id') {
                $column['type'] = 'text';
            }
        }
        unset($column);

        $actualTable['unique'] = [];
        $actualTable['indexes'][] = ['notes'];
        $actualTable['foreign_keys'][0]['on_delete'] = 'restrict';
        $actualTable['primary_key'] = ['id', 'code'];

        $actual = ['format' => 1, 'tables' => [$actualTable, ['name' => 'fresh'] + self::emptyTable()]];

        $text = implode("\n", SchemaFingerprint::diff($expected, $actual));

        $this->assertStringContainsString('- table gone: expected, but not in the database', $text);
        $this->assertStringContainsString('+ table fresh: in the database, but not expected', $text);
        $this->assertStringContainsString('+ column fixture_children.extra: in the database (string, null, default none), but not expected', $text);
        $this->assertStringContainsString('- column fixture_children.notes: expected (text, null, default none), but not in the database', $text);
        $this->assertStringContainsString('~ column fixture_children.fixture_parent_id: type integer -> text', $text);
        $this->assertStringContainsString('- unique index on fixture_children(code): expected, but not in the database', $text);
        $this->assertStringContainsString('+ index on fixture_children(notes): in the database, but not expected', $text);
        $this->assertStringContainsString('~ foreign key on fixture_children (fixture_parent_id) -> fixture_parents(id): on delete cascade -> restrict', $text);
        $this->assertStringContainsString('~ primary key of fixture_children: (id) -> (id, code)', $text);
    }

    public function test_a_changed_default_and_nullability_are_described(): void
    {
        $expected = ['format' => 1, 'tables' => [self::expectedFixtureTable()]];
        $actualTable = self::expectedFixtureTable();

        foreach ($actualTable['columns'] as &$column) {
            if ($column['name'] === 'state') {
                $column['default'] = 'open';
                $column['nullable'] = true;
            }
        }
        unset($column);

        $lines = SchemaFingerprint::diff($expected, ['format' => 1, 'tables' => [$actualTable]]);

        $this->assertSame(["~ column fixture_children.state: not null -> null; default 'draft' -> 'open'"], $lines);
    }

    /**
     * What every engine's rows in {@see self::theSameTableOnEachEngine()} must become.
     *
     * @return array<string, mixed>
     */
    private static function expectedFixtureTable(): array
    {
        return [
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
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function emptyTable(): array
    {
        return ['columns' => [], 'primary_key' => [], 'unique' => [], 'indexes' => [], 'foreign_keys' => []];
    }
}
