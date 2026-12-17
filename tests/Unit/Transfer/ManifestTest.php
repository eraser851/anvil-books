<?php

namespace Tests\Unit\Transfer;

use Anvil\Platform\Transfer\ExportFormat;
use Anvil\Platform\Transfer\Manifest;
use Anvil\Platform\Transfer\TransferException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The manifest as text, and the checks an import makes on it before it trusts
 * a single field. (Refusals of whole files are in the import tests.)
 */
class ManifestTest extends TestCase
{
    private function manifest(): Manifest
    {
        return new Manifest(
            'books',
            '0.1.0',
            str_repeat('a', 64),
            1,
            'sqlite',
            '2026-10-20T12:00:00Z',
            ['0001_01_01_000000_create_users_table'],
            [
                ['name' => 'users', 'rows' => 3, 'columns' => ['id', 'name'], 'binary_columns' => [], 'file' => 'tables/users.jsonl'],
                ['name' => 'files', 'rows' => 0, 'columns' => ['id', 'data'], 'binary_columns' => ['data'], 'file' => 'tables/files.jsonl'],
            ],
            ['tables/users.jsonl' => str_repeat('b', 64), 'tables/files.jsonl' => str_repeat('c', 64), 'data/settings.json' => str_repeat('d', 64)],
        );
    }

    /** @return array<string, mixed> */
    private function decoded(?Manifest $manifest = null): array
    {
        return json_decode(($manifest ?? $this->manifest())->toJson(), true, 16, JSON_THROW_ON_ERROR);
    }

    public function test_a_manifest_survives_being_written_and_read(): void
    {
        $manifest = $this->manifest();
        $read = Manifest::fromJson($manifest->toJson());

        $this->assertEquals($manifest, $read);
        $this->assertSame(['users', 'files'], $read->tableNames());
        $this->assertSame(3, $read->table('users')['rows']);
        $this->assertNull($read->table('missing'));
    }

    public function test_the_text_names_the_format_and_every_field(): void
    {
        $data = $this->decoded();

        $this->assertSame(
            ['format', 'format_version', 'product', 'app_version', 'schema_fingerprint', 'schema_format', 'database_driver', 'created_at', 'migrations', 'tables', 'files'],
            array_keys($data)
        );
        $this->assertSame(ExportFormat::NAME, $data['format']);
        $this->assertSame(ExportFormat::VERSION, $data['format_version']);
    }

    public function test_no_files_still_make_an_object_not_a_list(): void
    {
        $empty = new Manifest('books', null, str_repeat('a', 64), 1, 'sqlite', '2026-10-20T12:00:00Z', [], [], []);

        $this->assertStringContainsString('"files": {}', $empty->toJson());
        $this->assertNull(Manifest::fromJson($empty->toJson())->appVersion);
    }

    public function test_stored_files_survive_being_written_and_read_and_name_their_paths(): void
    {
        $a = str_repeat('1', 64);
        $b = str_repeat('2', 64);
        $base = $this->manifest();
        $manifest = new Manifest($base->product, $base->appVersion, $base->schemaFingerprint, $base->schemaFormat, $base->databaseDriver, $base->createdAt, $base->migrations, $base->tables, $base->files, ['receipts' => [$a, $b], 'empty_store' => []]);

        $data = $this->decoded($manifest);
        $this->assertSame('stored_files', array_key_last($data));
        $this->assertSame(['receipts' => [$a, $b], 'empty_store' => []], $data['stored_files']);

        $read = Manifest::fromJson($manifest->toJson());
        $this->assertSame(['empty_store' => [], 'receipts' => [$a, $b]], $read->storedFiles);
        $this->assertSame(['files/receipts/'.$a => $a, 'files/receipts/'.$b => $b], $read->storedPaths());
        $this->assertSame(['empty_store' => 0, 'receipts' => 2], $read->storedCounts());
        $this->assertSame(2, $read->formatVersion);
    }

    public function test_a_version_1_manifest_is_read(): void
    {
        $data = $this->decoded();
        $data['format_version'] = 1;

        $read = Manifest::fromJson(json_encode($data));

        $this->assertSame(1, $read->formatVersion);
        $this->assertSame([], $read->storedFiles);
        $this->assertStringContainsString('"format_version": 1,', $read->toJson());
    }

    public function test_a_version_1_manifest_with_stored_files_is_damaged(): void
    {
        $data = $this->decoded();
        $data['format_version'] = 1;
        $data['stored_files'] = ['receipts' => []];

        $this->expectException(TransferException::class);
        $this->expectExceptionMessage('a version 1 export never holds stored files');

        Manifest::fromJson(json_encode($data));
    }

    public function test_a_newer_format_version_is_reported_as_a_newer_format_even_if_the_rest_is_unknown(): void
    {
        try {
            Manifest::fromJson(json_encode(['format' => 'anvil-export', 'format_version' => 7, 'brand_new_field' => true]));
            $this->fail('A newer version was accepted.');
        } catch (TransferException $exception) {
            $this->assertStringContainsString('format version 7', $exception->getMessage());
            $this->assertStringNotContainsString('damaged', $exception->getMessage());
        }
    }

    // Version 3: an archive inside a backup that carries the application's secrets -----------------------

    /** @return array<string, mixed> a version 3 manifest, with its secrets entry */
    private function withSecrets(): array
    {
        $data = $this->decoded();
        $data['format_version'] = ExportFormat::SECRETS_VERSION;
        $data['files'][ExportFormat::SECRETS] = str_repeat('e', 64);

        return $data;
    }

    public function test_a_version_3_manifest_is_read_only_where_a_backup_is_opened(): void
    {
        $json = json_encode($this->withSecrets());

        $read = Manifest::fromJson($json, secretsAllowed: true);
        $this->assertSame(3, $read->formatVersion);
        $this->assertTrue($read->hasSecrets());
        $this->assertStringContainsString('"format_version": 3,', $read->toJson());

        // An import (and anything else that reads an export) refuses it, with the message for a newer format.
        try {
            Manifest::fromJson($json);
            $this->fail('An archive with secrets was read as an export.');
        } catch (TransferException $exception) {
            $this->assertStringContainsString('format version 3', $exception->getMessage());
            $this->assertStringContainsString('reads only versions 1 and 2', $exception->getMessage());
        }

        $this->assertFalse(Manifest::fromJson($this->manifest()->toJson())->hasSecrets());
        $this->assertFalse(Manifest::fromJson($this->manifest()->toJson(), secretsAllowed: true)->hasSecrets());
    }

    public function test_where_a_backup_is_opened_a_version_4_is_still_refused_and_the_message_names_3(): void
    {
        $data = $this->withSecrets();
        $data['format_version'] = 4;

        $this->expectException(TransferException::class);
        $this->expectExceptionMessage('reads only versions 1, 2 and 3');

        Manifest::fromJson(json_encode($data), secretsAllowed: true);
    }

    public function test_secrets_and_the_version_always_go_together(): void
    {
        $withoutSecrets = $this->withSecrets();
        unset($withoutSecrets['files'][ExportFormat::SECRETS]);

        $secretsInVersion2 = $this->withSecrets();
        $secretsInVersion2['format_version'] = 2;

        $secretsInVersion1 = $this->withSecrets();
        $secretsInVersion1['format_version'] = 1;

        foreach ([
            [$withoutSecrets, 'a version 3 archive always holds secrets'],
            [$secretsInVersion2, 'a version 2 export never holds secrets'],
            [$secretsInVersion1, 'a version 1 export never holds secrets'],
        ] as [$data, $expected]) {
            try {
                Manifest::fromJson(json_encode($data), secretsAllowed: true);
                $this->fail($expected);
            } catch (TransferException $exception) {
                $this->assertStringContainsString($expected, $exception->getMessage());
                $this->assertStringContainsString('damaged', $exception->getMessage());
            }
        }

        // And where only exports are read, a version 2 that holds secrets is damaged too.
        $this->expectException(TransferException::class);
        $this->expectExceptionMessage('a version 2 export never holds secrets');
        Manifest::fromJson(json_encode($secretsInVersion2));
    }

    /** @return array<string, array{0: callable(array<string, mixed>&): void, 1: string}> */
    public static function spoilings(): array
    {
        return [
            'a fingerprint with capital letters' => [static function (array &$data): void {
                $data['schema_fingerprint'] = str_repeat('A', 64);
            }, 'schema_fingerprint'],
            'a version longer than a label' => [static function (array &$data): void {
                $data['app_version'] = str_repeat('1', 65);
            }, 'app_version'],
            'a schema format that is text' => [static function (array &$data): void {
                $data['schema_format'] = 'one';
            }, 'schema_format'],
            'a row count that is text' => [static function (array &$data): void {
                $data['tables'][0]['rows'] = '3';
            }, 'row count'],
            'tables as an object' => [static function (array &$data): void {
                $data['tables'] = ['users' => $data['tables'][0]];
            }, '"tables"'],
            'a table name with a dollar sign' => [static function (array &$data): void {
                $data['tables'][0]['name'] = 'users$';
            }, 'no usable name'],
            'a file name with a dot dot' => [static function (array &$data): void {
                $data['files']['tables/../x.jsonl'] = str_repeat('a', 64);
            }, 'never holds'],
            'a table file no table owns' => [static function (array &$data): void {
                $data['files']['tables/orphan.jsonl'] = str_repeat('a', 64);
            }, 'no table in the list owns'],
            'a stored file listed among the checksummed files' => [static function (array &$data): void {
                $data['files']['files/receipts/'.str_repeat('a', 64)] = str_repeat('a', 64);
            }, 'never holds'],
            'stored files as a list' => [static function (array &$data): void {
                $data['stored_files'] = [[str_repeat('a', 64)]];
            }, '"stored_files" is not a list of stores'],
            'a store name that climbs out' => [static function (array &$data): void {
                $data['stored_files'] = ['..' => []];
            }, 'names a store that cannot be one'],
            'a store name the data folder uses' => [static function (array &$data): void {
                $data['stored_files'] = ['backups' => []];
            }, 'names a store that cannot be one'],
            'a stored file with capital letters' => [static function (array &$data): void {
                $data['stored_files'] = ['receipts' => [str_repeat('A', 64)]];
            }, 'not named by 64 hexadecimal digits'],
            'a stored file listed twice' => [static function (array &$data): void {
                $data['stored_files'] = ['receipts' => [str_repeat('a', 64), str_repeat('a', 64)]];
            }, 'listed once each, in order'],
            'stored files out of order' => [static function (array &$data): void {
                $data['stored_files'] = ['receipts' => [str_repeat('b', 64), str_repeat('a', 64)]];
            }, 'listed once each, in order'],
            'a store that is not a list' => [static function (array &$data): void {
                $data['stored_files'] = ['receipts' => str_repeat('a', 64)];
            }, 'are not a list'],
        ];
    }

    /** @param callable(array<string, mixed>&): void $spoil */
    #[DataProvider('spoilings')]
    public function test_a_field_of_the_wrong_kind_is_refused_and_named(callable $spoil, string $named): void
    {
        $data = $this->decoded();
        $spoil($data);

        try {
            Manifest::fromJson(json_encode($data));
            $this->fail('The manifest was accepted.');
        } catch (TransferException $exception) {
            $this->assertStringContainsString('The manifest in this file is damaged', $exception->getMessage());
            $this->assertStringContainsString($named, $exception->getMessage());
        }
    }

    public function test_a_label_is_repeated_only_when_it_is_plain(): void
    {
        $this->assertSame('0.1.0-beta+3', Manifest::label('0.1.0-beta+3'));
        $this->assertSame('books', Manifest::label('books'));
        $this->assertNull(Manifest::label(null));
        $this->assertNull(Manifest::label(''));
        $this->assertNull(Manifest::label('has space'));
        $this->assertNull(Manifest::label("line\nbreak"));
        $this->assertNull(Manifest::label('<b>'));
        $this->assertNull(Manifest::label(str_repeat('a', 65)));
    }

    public function test_only_names_an_export_holds_are_known(): void
    {
        foreach (['data/settings.json', 'data/branding.json', 'data/branding/logo.png', 'data/secrets.json', 'tables/users.jsonl', 'tables/zz_test_accounts.jsonl'] as $path) {
            $this->assertTrue(ExportFormat::isKnownFile($path), $path);
        }

        foreach (['manifest.json', 'tables/', 'tables/a.b.jsonl', 'tables/a/b.jsonl', 'data/app.key', '../tables/users.jsonl', 'tables/users.jsonl/', 'tables/users.jsonl.php', "tables/users.jsonl\n"] as $path) {
            $this->assertFalse(ExportFormat::isKnownFile($path), $path);
        }

        $hash = str_repeat('0123456789abcdef', 4);
        $this->assertSame(['receipts', $hash], ExportFormat::parseStoredFile('files/receipts/'.$hash));
        $this->assertSame('files/receipts/'.$hash, ExportFormat::storedFile('receipts', $hash));

        foreach (['files/receipts/'.strtoupper($hash), 'files/receipts/'.$hash.'.pdf', 'files/../'.$hash, 'files/backups/'.$hash, 'files/receipts/sub/'.$hash, 'files/Receipts/'.$hash, 'files/receipts/'.$hash."\n", 'files/receipts/'] as $path) {
            $this->assertNull(ExportFormat::parseStoredFile($path), $path);
            $this->assertFalse(ExportFormat::isKnownFile($path), $path);
        }

        $this->assertTrue(ExportFormat::isTableName('users'));
        $this->assertTrue(ExportFormat::isTableName('Table_9'));
        $this->assertFalse(ExportFormat::isTableName(''));
        $this->assertFalse(ExportFormat::isTableName('a-b'));
        $this->assertFalse(ExportFormat::isTableName(str_repeat('a', 65)));
        $this->assertFalse(ExportFormat::isTableName("users\n"));
    }
}
