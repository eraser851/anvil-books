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
        $this->writeNotices('v1.13.1');
        $this->writeWorkflowPins('v1.13.1');

        $this->beforeApplicationDestroyed(function (): void {
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $item) {
                $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
            }
            @rmdir($this->root);
        });
    }

    /**
     * A small folder of license texts for a FrankenPHP version, shaped like
     * packages/platform/desktop/notices/frankenphp-<tag>: FrankenPHP's, PHP's and Caddy's, and one library.
     */
    private function writeNotices(string $tag): string
    {
        $folder = $this->root.'/packages/platform/desktop/notices/frankenphp-'.$tag;
        mkdir($folder.'/texts', 0700, true);
        $components = [];

        foreach ([
            ['frankenphp', 'program', 'FrankenPHP', ltrim($tag, 'v'), 'MIT', 'https://github.com/php/frankenphp', $tag, "FrankenPHP license text.\n"],
            ['php', 'component', 'PHP', '8.5.12', 'PHP-3.01', 'https://github.com/php/php-src', 'php-8.5.12', "PHP license text.\n"],
            ['caddy', 'component', 'Caddy', '2.11.7', 'Apache-2.0', 'https://github.com/caddyserver/caddy', 'v2.11.7', "Caddy license text.\n"],
            ['zlib', 'library', 'zlib', '1.3.2', 'Zlib', 'https://zlib.example.org/zlib', 'v1.3.2', "zlib license text.\n"],
        ] as [$name, $kind, $project, $version, $license, $repository, $ref, $text]) {
            file_put_contents($folder.'/texts/'.$name.'.txt', $text);
            $components[] = [
                'name' => $name, 'kind' => $kind, 'project' => $project, 'version' => $version, 'license' => $license,
                'file' => 'texts/'.$name.'.txt', 'repository' => $repository, 'ref' => $ref, 'commit' => '', 'paths' => ['LICENSE'],
                'urls' => [], 'sha256' => hash('sha256', $text), 'version_basis' => 'a test', 'note' => '',
            ];
        }

        file_put_contents($folder.'/sources.json', json_encode(['frankenphp' => $tag, 'components' => $components], JSON_PRETTY_PRINT));

        return $folder;
    }

    private function writeWorkflowPins(string $tag, ?string $packageTag = null): void
    {
        @mkdir($this->root.'/.github/workflows', 0700, true);

        foreach (['release.yml' => $tag, 'desktop-trial.yml' => $tag, 'desktop-package.yml' => $packageTag ?? $tag] as $file => $pin) {
            file_put_contents($this->root.'/.github/workflows/'.$file, "env:\n  PINNED_VERSION: '{$pin}'\n");
        }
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
            'pkg:generic/zlib@1.3.2',
            'pkg:github/caddyserver/caddy@v2.11.7',
            'pkg:github/php/frankenphp@v1.13.1',
            'pkg:github/php/php-src@php-8.5.12',
            'pkg:npm/%40fontsource/inter@5.3.0',
        ], $purls, 'the runtime packages, FrankenPHP and what is built into it, and the base image; no development or optional package');

        $php = $byPurl['pkg:github/php/php-src@php-8.5.12'];
        $this->assertSame('library', $php['type']);
        $this->assertSame([['expression' => 'PHP-3.01']], $php['licenses']);
        $this->assertContains(['name' => 'anvil:inside', 'value' => 'frankenphp v1.13.1'], $php['properties']);
        $this->assertSame([['type' => 'vcs', 'url' => 'https://github.com/php/php-src']], $php['externalReferences']);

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
        $this->assertStringContainsString('=== php 8.5.12 (PHP-3.01), built into frankenphp v1.13.1 ===', $text);
        $this->assertStringContainsString('PHP license text.', $text);
        $this->assertStringContainsString('Caddy license text.', $text);
        $this->assertStringContainsString('zlib license text.', $text);
        $this->assertStringNotContainsString('not collected here yet', $text);
    }

    public function test_the_notices_take_frankenphps_own_text_from_the_folder_when_none_is_given(): void
    {
        $result = $this->script(['notices', '--version', '0.5.0-preview.1', '--frankenphp', 'v1.13.1']);

        $this->assertSame(0, $result->exitCode(), $result->errorOutput());
        $this->assertStringContainsString("FrankenPHP license text.\n", $result->output());
    }

    public function test_a_frankenphp_version_without_its_license_texts_is_refused(): void
    {
        foreach (['sbom', 'notices'] as $command) {
            $result = $this->script([$command, '--version', '0.5.0', '--frankenphp', 'v1.14.0']);

            $this->assertSame(1, $result->exitCode(), $command);
            $this->assertStringContainsString('There are no license texts for this FrankenPHP version', $result->errorOutput());
        }
    }

    public function test_a_license_text_that_is_not_the_one_recorded_is_refused(): void
    {
        file_put_contents($this->root.'/packages/platform/desktop/notices/frankenphp-v1.13.1/texts/caddy.txt', "Something else.\n");

        $result = $this->script(['notices', '--version', '0.5.0', '--frankenphp', 'v1.13.1']);

        $this->assertSame(1, $result->exitCode());
        $this->assertStringContainsString('texts/caddy.txt is not the text sources.json records', $result->errorOutput());
    }

    public function test_check_notices_passes_when_the_pinned_version_has_its_folder_whole(): void
    {
        $result = $this->script(['check-notices']);

        $this->assertSame(0, $result->exitCode(), $result->output());
        $this->assertStringContainsString('PASS: FrankenPHP v1.13.1 (pinned in 3 workflows) has its license texts: 4 components', $result->output());
    }

    public function test_check_notices_fails_for_a_pin_without_a_folder_or_pins_that_differ(): void
    {
        $this->writeWorkflowPins('v1.14.0');
        $missing = $this->script(['check-notices']);
        $this->assertSame(1, $missing->exitCode());
        $this->assertStringContainsString('FAIL: There are no license texts for this FrankenPHP version', $missing->output());

        $this->writeWorkflowPins('v1.13.1', 'v1.14.0');
        $differ = $this->script(['check-notices']);
        $this->assertSame(1, $differ->exitCode());
        $this->assertStringContainsString('FAIL: the workflows pin different FrankenPHP versions', $differ->output());
    }

    /**
     * The repository's own lock files: every package package.json says the app ships
     * (its "dependencies", which are the bundled fonts) is in the bill of materials as
     * an npm component with its license, and no development package is.
     */
    public function test_the_repositorys_own_bill_of_materials_lists_the_npm_packages_and_the_fonts(): void
    {
        $result = Process::path(base_path())->timeout(60)->run([PHP_BINARY, 'scripts/bill-of-materials.php', 'sbom', '--version', '0.0.0-test',
            '--timestamp', '2026-11-13T12:00:00Z']);
        $this->assertSame(0, $result->exitCode(), $result->errorOutput());

        $bom = json_decode($result->output(), true, 64, JSON_THROW_ON_ERROR);
        $package = json_decode((string) file_get_contents(base_path('package.json')), true, 32, JSON_THROW_ON_ERROR);
        $byName = [];

        foreach ($bom['components'] as $component) {
            if (str_starts_with($component['purl'] ?? '', 'pkg:npm/')) {
                $byName[(isset($component['group']) && $component['group'] !== '' ? $component['group'].'/' : '').$component['name']] = $component;
            }
        }

        $this->assertNotEmpty($package['dependencies']);

        foreach (array_keys($package['dependencies']) as $name) {
            $this->assertArrayHasKey($name, $byName, "{$name} is missing from the bill of materials.");
            $this->assertNotEmpty($byName[$name]['licenses'] ?? [], "{$name} has no license in the bill of materials.");
        }

        foreach (array_keys($package['devDependencies']) as $name) {
            $this->assertArrayNotHasKey($name, $byName, "{$name} is a development package and is not shipped.");
        }
    }

    public function test_the_repositorys_own_pin_has_its_folder(): void
    {
        $result = Process::path(base_path())->timeout(60)->run([PHP_BINARY, 'scripts/bill-of-materials.php', 'check-notices']);

        $this->assertSame(0, $result->exitCode(), $result->output());
        $this->assertStringStartsWith('PASS: FrankenPHP v', $result->output());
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
