<?php

namespace Tests\Feature\Release;

use FilesystemIterator;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\Process;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Tests\TestCase;

/**
 * scripts/bill-of-materials.php: the CycloneDX bill of materials and the
 * third-party notices of a release, from lock files (plan decision P6). Each test
 * runs it as a separate PHP process on a small checkout of its own.
 */
class BillOfMaterialsScriptTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        parent::setUp();

        $this->root = sys_get_temp_dir().DIRECTORY_SEPARATOR.'anvil-bom-test-'.bin2hex(random_bytes(6));
        mkdir($this->root.'/vendor/acme/widgets', 0700, true);
        mkdir($this->root.'/node_modules/@fontsource/inter', 0700, true);
        copy(base_path('product.json'), $this->root.'/product.json');
        file_put_contents($this->root.'/composer.json', json_encode(['name' => 'anvil/anvil-books', 'license' => 'AGPL-3.0-or-later']));
        file_put_contents($this->root.'/composer.lock', json_encode([
            'packages' => [
                ['name' => 'anvil/core', 'version' => '0.1.0', 'dist' => ['type' => 'path', 'url' => 'packages/core'], 'license' => ['AGPL-3.0-or-later']],
                ['name' => 'acme/widgets', 'version' => 'v2.3.4', 'source' => ['type' => 'git', 'url' => 'https://example.org/acme/widgets.git'], 'dist' => ['type' => 'zip', 'shasum' => ''], 'license' => ['MIT', 'Apache-2.0'], 'description' => 'Widgets.'],
            ],
            'packages-dev' => [
                ['name' => 'acme/test-tool', 'version' => '1.0.0', 'license' => ['MIT']],
            ],
        ]));
        file_put_contents($this->root.'/package-lock.json', json_encode([
            'lockfileVersion' => 3,
            'packages' => [
                '' => ['dependencies' => ['@fontsource/inter' => '^5.0.0']],
                'node_modules/@fontsource/inter' => ['version' => '5.3.0', 'license' => 'OFL-1.1', 'resolved' => 'https://registry.npmjs.org/@fontsource/inter/-/inter-5.3.0.tgz', 'integrity' => 'sha512-'.base64_encode(str_repeat("\x01", 64))],
                'node_modules/vite' => ['version' => '8.0.0', 'license' => 'MIT', 'dev' => true],
                'node_modules/@laravel/multiplex' => ['version' => '0.4.1', 'license' => 'MIT', 'optional' => true],
            ],
        ]));
        file_put_contents($this->root.'/vendor/acme/widgets/LICENSE', "Widgets license text.\n");
        file_put_contents($this->root.'/node_modules/@fontsource/inter/LICENSE', "Inter font license text.\n");

        $this->beforeApplicationDestroyed(function (): void {
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $item) {
                $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
            }
            @rmdir($this->root);
        });
    }

    /** @param  list<string>  $arguments */
    private function script(array $arguments): ProcessResult
    {
        return Process::path(base_path())->timeout(60)->run([PHP_BINARY, 'scripts/bill-of-materials.php', ...$arguments, '--root', $this->root]);
    }

    private function sbom(): array
    {
        $result = $this->script(['sbom', '--version', '0.4.0-preview.1', '--frankenphp', 'v1.13.1',
            '--asset', 'frankenphp-linux-x86_64='.str_repeat('a', 64), '--docker-base', 'dunglas/frankenphp:1.13.1-php8.5@sha256:'.str_repeat('b', 64),
            '--timestamp', '2026-10-25T12:00:00Z']);

        $this->assertSame(0, $result->exitCode(), $result->errorOutput());

        return json_decode($result->output(), true, 32, JSON_THROW_ON_ERROR);
    }

    public function test_the_bill_of_materials_is_cyclonedx_and_lists_what_a_release_ships(): void
    {
        $bom = $this->sbom();

        $this->assertSame('CycloneDX', $bom['bomFormat']);
        $this->assertSame('1.6', $bom['specVersion']);
        $this->assertMatchesRegularExpression('/^urn:uuid:[0-9a-f]{8}-[0-9a-f]{4}-8[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $bom['serialNumber']);
        $this->assertSame('2026-10-25T12:00:00Z', $bom['metadata']['timestamp']);
        $this->assertSame('Anvil Books', $bom['metadata']['component']['name']);
        $this->assertSame('0.4.0-preview.1', $bom['metadata']['component']['version']);
        $this->assertSame([['expression' => 'AGPL-3.0-or-later']], $bom['metadata']['component']['licenses']);

        $byPurl = array_column($bom['components'], null, 'purl');
        $purls = array_keys($byPurl);
        sort($purls);
        $this->assertSame([
            'pkg:composer/acme/widgets@v2.3.4',
            'pkg:composer/anvil/core@0.1.0',
            'pkg:docker/dunglas/frankenphp@sha256%3A'.str_repeat('b', 64).'?tag=1.13.1-php8.5',
            'pkg:github/php/frankenphp@v1.13.1',
            'pkg:npm/%40fontsource/inter@5.3.0',
        ], $purls, 'the runtime packages, FrankenPHP and the base image; no development or optional package');

        $widgets = $byPurl['pkg:composer/acme/widgets@v2.3.4'];
        $this->assertSame([['expression' => 'MIT OR Apache-2.0']], $widgets['licenses']);
        $this->assertSame([['type' => 'vcs', 'url' => 'https://example.org/acme/widgets.git']], $widgets['externalReferences']);
        $this->assertContains(['name' => 'anvil:first-party', 'value' => 'true'], $byPurl['pkg:composer/anvil/core@0.1.0']['properties']);

        $inter = $byPurl['pkg:npm/%40fontsource/inter@5.3.0'];
        $this->assertSame('@fontsource', $inter['group']);
        $this->assertSame([['alg' => 'SHA-512', 'content' => str_repeat('01', 64)]], $inter['hashes']);

        $frankenphp = $byPurl['pkg:github/php/frankenphp@v1.13.1'];
        $this->assertSame('application', $frankenphp['type']);
        $this->assertSame([['alg' => 'SHA-256', 'content' => str_repeat('a', 64)]], $frankenphp['hashes']);
        $this->assertSame('container', $byPurl['pkg:docker/dunglas/frankenphp@sha256%3A'.str_repeat('b', 64).'?tag=1.13.1-php8.5']['type']);

        $refs = array_column($bom['components'], 'bom-ref');
        $this->assertSame($refs, array_values(array_unique($refs)), 'every bom-ref is unique');
        $this->assertSame($refs, $bom['dependencies'][0]['dependsOn']);
    }

    public function test_the_same_lock_files_give_the_same_bill_of_materials(): void
    {
        $this->assertSame($this->sbom(), $this->sbom());
    }

    public function test_the_notices_hold_the_third_party_licenses_and_leave_out_development_packages(): void
    {
        $license = $this->root.'/frankenphp-LICENSE';
        file_put_contents($license, "FrankenPHP license text.\n");

        $result = $this->script(['notices', '--version', '0.4.0-preview.1', '--frankenphp', 'v1.13.1', '--frankenphp-license', $license]);

        $this->assertSame(0, $result->exitCode(), $result->errorOutput());
        $text = $result->output();
        $this->assertStringStartsWith("Third-party notices for Anvil Books 0.4.0-preview.1\n", $text);
        $this->assertStringContainsString('=== acme/widgets v2.3.4 (MIT OR Apache-2.0) ===', $text);
        $this->assertStringContainsString('Widgets license text.', $text);
        $this->assertStringContainsString('=== @fontsource/inter 5.3.0 (OFL-1.1) ===', $text);
        $this->assertStringContainsString('Inter font license text.', $text);
        $this->assertStringContainsString('FrankenPHP license text.', $text);
        $this->assertStringNotContainsString('anvil/core', $text, 'first-party packages are not third-party notices');
        $this->assertStringNotContainsString('vite', $text);
        $this->assertStringNotContainsString('multiplex', $text);
        $this->assertStringNotContainsString('acme/test-tool', $text);
    }

    public function test_it_refuses_a_missing_lock_file_and_a_bad_command_line(): void
    {
        unlink($this->root.'/package-lock.json');
        $missing = $this->script(['sbom', '--version', '0.4.0']);
        $this->assertSame(1, $missing->exitCode());
        $this->assertStringContainsString('package-lock.json is missing', $missing->errorOutput());

        $this->assertSame(2, $this->script(['sbom'])->exitCode());
        $this->assertSame(2, $this->script(['sbom', '--version', '0.4.0', '--asset', 'not-a-sum'])->exitCode());
    }
}
