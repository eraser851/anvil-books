<?php

namespace Tests\Unit\Update;

use Anvil\Core\ProductDefinition;
use Anvil\Platform\Update\UpdateException;
use Anvil\Platform\Update\UpdateFormat;
use Anvil\Platform\Update\UpdateManifest;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The manifest of a package and the rules for the names inside it. The manifest
 * is only ever read after its signature has been checked, and is trusted no more
 * for that: each of these is refused.
 */
class UpdateManifestTest extends TestCase
{
    private const HASH = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    /** @return array<string, mixed> */
    private static function valid(): array
    {
        return [
            'format' => 'anvil-update',
            'format_version' => 1,
            'product' => 'books',
            'version' => '0.3.1',
            'platform' => 'windows',
            'arch' => 'x86_64',
            'created_at' => '2026-10-23T12:00:00Z',
            'root' => 'anvil-books',
            'files' => [
                ['path' => 'app/artisan', 'size' => 10, 'sha256' => self::HASH, 'mode' => '0644'],
                ['path' => 'launcher.ps1', 'size' => 20, 'sha256' => self::HASH, 'mode' => '0644'],
            ],
        ];
    }

    /**
     * The package's top folder and its runner are named after the product
     * (config('anvil.id')). These tests need no running application, so they get
     * the product's names from product.json, as the package build does.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $product = ProductDefinition::load(dirname(__DIR__, 3).DIRECTORY_SEPARATOR.'product.json');
        Container::setInstance($container = new Container);
        $container->instance('config', new Repository(['anvil' => ['product' => $product->key, 'id' => $product->id, 'name' => $product->name]]));
    }

    protected function tearDown(): void
    {
        Container::setInstance(null);

        parent::tearDown();
    }

    private static function json(array $data): string
    {
        return (string) json_encode($data);
    }

    public function test_a_valid_manifest_is_read_and_written_back_the_same(): void
    {
        $manifest = UpdateManifest::fromJson(self::json(self::valid()));

        $this->assertSame('0.3.1', $manifest->version);
        $this->assertSame('windows', $manifest->platform);
        $this->assertCount(2, $manifest->files);
        $this->assertSame(30, $manifest->totalBytes());
        $this->assertSame(20, $manifest->file('launcher.ps1')['size']);
        $this->assertNull($manifest->file('missing'));

        $again = UpdateManifest::fromJson($manifest->toJson());
        $this->assertSame($manifest->toJson(), $again->toJson());
        $this->assertStringEndsWith("\n", $manifest->toJson());
    }

    /** @return array<string, array{callable(array): array, string}> */
    public static function refusals(): array
    {
        $file = static fn (array $data, array $change): array => ['files' => [array_merge($data['files'][0], $change), $data['files'][1]]] + $data;

        return [
            'not an update package' => [static fn (array $d): array => ['format' => 'zip'] + $d, 'not an update package'],
            'a newer format' => [static fn (array $d): array => ['format_version' => 2] + $d, 'format this version cannot read'],
            'no version' => [static fn (array $d): array => ['version' => ''] + $d, '"version" is missing'],
            'a version that is not one' => [static fn (array $d): array => ['version' => 'v1'] + $d, 'not a version number'],
            'another top folder' => [static fn (array $d): array => ['root' => 'other'] + $d, 'top folder'],
            'an unknown platform' => [static fn (array $d): array => ['platform' => 'darwin'] + $d, 'platform or processor'],
            'an unknown processor' => [static fn (array $d): array => ['arch' => 'riscv64'] + $d, 'platform or processor'],
            'an impossible date' => [static fn (array $d): array => ['created_at' => '2026-13-45T12:00:00Z'] + $d, 'not a date'],
            'no files' => [static fn (array $d): array => ['files' => []] + $d, 'missing, empty or too long'],
            'files as an object' => [static fn (array $d): array => ['files' => ['a' => 1]] + $d, 'missing, empty or too long'],
            'a path with dot dot' => [static fn (array $d): array => $file($d, ['path' => '../evil']), 'not acceptable'],
            'a size as text' => [static fn (array $d): array => $file($d, ['size' => '10']), 'size'],
            'a negative size' => [static fn (array $d): array => $file($d, ['size' => -1]), 'size'],
            'a short checksum' => [static fn (array $d): array => $file($d, ['sha256' => 'abc']), 'not a SHA-256'],
            'an upper case checksum' => [static fn (array $d): array => $file($d, ['sha256' => strtoupper(self::HASH)]), 'not a SHA-256'],
            'a mode that runs as anyone' => [static fn (array $d): array => $file($d, ['mode' => '0777']), 'mode'],
            'an extra field' => [static fn (array $d): array => ['files' => [$d['files'][0] + ['owner' => 'root'], $d['files'][1]]] + $d, 'expected form'],
            'out of order' => [static fn (array $d): array => ['files' => [$d['files'][1], $d['files'][0]]] + $d, 'not in order'],
            'twice' => [static fn (array $d): array => ['files' => [$d['files'][0], $d['files'][0]]] + $d, 'twice'],
            'twice in other letter case' => [static fn (array $d): array => ['files' => [array_merge($d['files'][0], ['path' => 'APP/artisan']), $d['files'][0]]] + $d, 'twice'],
            'the manifest listing itself' => [static fn (array $d): array => ['files' => [array_merge($d['files'][1], ['path' => 'anvil-update.json']), $d['files'][0]]] + $d, 'lists itself'],
            'a file and a folder of one name' => [static fn (array $d): array => ['files' => [array_merge($d['files'][0], ['path' => 'app']), array_merge($d['files'][1], ['path' => 'app/x'])]] + $d, 'as a file and as a folder'],
            'more than the format allows' => [static fn (array $d): array => $file($d, ['size' => UpdateFormat::MAX_FILE_BYTES + 1]), 'size'],
        ];
    }

    #[DataProvider('refusals')]
    public function test_a_manifest_is_refused(callable $change, string $expected): void
    {
        $this->expectException(UpdateException::class);
        $this->expectExceptionMessage($expected);

        UpdateManifest::fromJson(self::json($change(self::valid())));
    }

    public function test_text_that_is_not_json_is_refused(): void
    {
        $this->expectException(UpdateException::class);
        $this->expectExceptionMessage('not JSON');

        UpdateManifest::fromJson('{"format": "anvil-update",');
    }

    public function test_files_that_add_up_to_too_much_are_refused(): void
    {
        $data = self::valid();
        $data['files'] = [];

        for ($i = 0; $i < 5; $i++) {
            $data['files'][] = ['path' => 'big'.$i, 'size' => UpdateFormat::MAX_FILE_BYTES, 'sha256' => self::HASH, 'mode' => '0644'];
        }

        $this->expectException(UpdateException::class);
        $this->expectExceptionMessage('add up to more');

        UpdateManifest::fromJson(self::json($data));
    }

    /** @return array<string, array{string}> */
    public static function badPaths(): array
    {
        return [
            'empty' => [''],
            'absolute' => ['/etc/passwd'],
            'dot dot' => ['app/../../evil'],
            'dot' => ['app/./x'],
            'empty part' => ['app//x'],
            'trailing slash' => ['app/'],
            'backslash' => ['app\\x'],
            'a drive' => ['C:/x'],
            'a second stream' => ['app/file.txt:hidden'],
            'a control character' => ["app/x\ty"],
            'a question mark' => ['app/x?'],
            'a reserved device' => ['app/CON'],
            'a reserved device with an extension' => ['app/nul.txt'],
            'a reserved device in lower case' => ['com1'],
            'a trailing dot' => ['app/x.'],
            'a trailing space' => ['app/x '],
            'a leading space' => [' app'],
            'too long' => [str_repeat('a/', 91).'b'],
            'not UTF-8' => ["app/\xff"],
        ];
    }

    #[DataProvider('badPaths')]
    public function test_a_name_neither_windows_nor_linux_should_hold_is_refused(string $path): void
    {
        $this->assertNotNull(UpdateFormat::pathProblem($path));
    }

    public function test_a_part_that_climbs_out_is_refused_for_that_reason(): void
    {
        // "." and ".." would also end in a dot; the reason must still be the one that matters.
        foreach (['app/../evil', '../evil', 'app/./x', 'app/..'] as $path) {
            $this->assertSame('an empty part, or a part that points at a folder above', UpdateFormat::pathProblem($path), $path);
        }
    }

    public function test_ordinary_names_are_accepted(): void
    {
        foreach (['app/artisan', 'app/vendor/symfony/console/Resources/bin/hiddeninput.exe', 'ext/php_pdo_sqlite.dll', 'app/public/build/assets/app-3f2a.css', 'app/.htaccess', 'console.php', 'app/resources/views/auxiliary.blade.php', 'café/ünïcode.txt'] as $path) {
            $this->assertNull(UpdateFormat::pathProblem($path), $path);
        }
    }

    public function test_the_package_name_says_what_it_is_for(): void
    {
        $this->assertSame('anvil-books-0.3.1-windows-x86_64.zip', UpdateFormat::packageName('0.3.1', 'windows', 'x86_64'));
    }
}
