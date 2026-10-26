<?php

declare(strict_types=1);

/*
 * bill-of-materials.php - the software bill of materials (CycloneDX 1.6 JSON) and
 * the third-party notices of a release, made from the lock files. It needs no
 * dependency of its own (plan decision P6) and no running application.
 *
 * Usage:
 *   php scripts/bill-of-materials.php sbom    --version VERSION [options]
 *   php scripts/bill-of-materials.php notices --version VERSION [options]
 *
 * Options:
 *   --version VERSION          the release's version (required)
 *   --frankenphp TAG           the FrankenPHP release the packages hold (such as v1.13.1)
 *   --asset NAME=SHA256        one FrankenPHP release asset the build used, with its
 *                              SHA-256 (repeat it for each)
 *   --docker-base IMAGE        the image the container image is built on, with its digest
 *                              (name:tag@sha256:...)
 *   --frankenphp-license FILE  FrankenPHP's license text, for the notices
 *   --timestamp TIME           the time written into the bill of materials (ISO 8601,
 *                              UTC); default SOURCE_DATE_EPOCH when it is set, else now
 *   --root DIR                 the checkout to read (default: the one this file is in)
 *   --out FILE                 write there instead of to standard output
 *
 * What it lists, from the checkout:
 *   - the application itself (product.json, composer.json's license);
 *   - every PHP package in composer.lock's "packages" (what "composer install
 *     --no-dev" installs, which is what every build ships); the platform's own path
 *     packages (packages/*) are marked first-party;
 *   - every npm package in package-lock.json that is not marked dev, optional or
 *     devOptional (the ones the front-end build can take in; development tools never
 *     ship);
 *   - FrankenPHP (the program in the desktop packages), with the assets' checksums, and
 *     the base image of the container image, when they are given.
 * The notices hold the same third-party packages with their license names, and the
 * license texts the installed packages carry (vendor/, node_modules/), and FrankenPHP's.
 *
 * Exit codes: 0 written, 1 a lock file or product.json is missing or wrong, 2 usage.
 */

exit(main(array_slice($argv, 1)));

function main(array $args): int
{
    $command = array_shift($args);
    $options = parseOptions($args);

    if (! in_array($command, ['sbom', 'notices'], true) || $options === null || ($options['version'] ?? '') === '') {
        fwrite(STDERR, "Usage: php scripts/bill-of-materials.php sbom|notices --version VERSION [options] (see the comment at the top of this file)\n");

        return 2;
    }

    $root = rtrim($options['root'] ?? dirname(__DIR__), '/\\');

    try {
        $inventory = inventory($root, $options);
        $text = $command === 'sbom' ? sbom($inventory, $options) : notices($inventory, $options, $root);
    } catch (RuntimeException $exception) {
        fwrite(STDERR, 'ERROR: '.$exception->getMessage()."\n");

        return 1;
    }

    if (isset($options['out'])) {
        if (file_put_contents($options['out'], $text) === false) {
            fwrite(STDERR, 'ERROR: '.$options['out']." could not be written.\n");

            return 1;
        }

        return 0;
    }

    echo $text;

    return 0;
}

/**
 * @return array<string, mixed>|null
 */
function parseOptions(array $args): ?array
{
    $options = ['asset' => []];
    $single = ['version', 'frankenphp', 'docker-base', 'frankenphp-license', 'timestamp', 'root', 'out'];

    for ($i = 0; $i < count($args); $i++) {
        $argument = (string) $args[$i];

        if (! str_starts_with($argument, '--')) {
            return null;
        }

        $name = substr($argument, 2);
        $value = null;

        if (str_contains($name, '=')) {
            [$name, $value] = explode('=', $name, 2);
        } elseif (isset($args[$i + 1])) {
            $value = (string) $args[++$i];
        }

        if ($value === null) {
            return null;
        }

        if ($name === 'asset') {
            if (preg_match('/^([A-Za-z0-9._-]+)=([0-9a-f]{64})$/', $value, $match) !== 1) {
                return null;
            }

            $options['asset'][$match[1]] = $match[2];
        } elseif (in_array($name, $single, true)) {
            $options[$name] = $value;
        } else {
            return null;
        }
    }

    return $options;
}

/** @return array<string, mixed> */
function readJson(string $path): array
{
    $text = @file_get_contents($path);

    if (! is_string($text)) {
        throw new RuntimeException($path.' is missing.');
    }

    $data = json_decode($text, true);

    if (! is_array($data)) {
        throw new RuntimeException($path.' is not JSON.');
    }

    return $data;
}

/**
 * The product and its components, in a fixed order.
 *
 * @return array{product: array<string, mixed>, components: list<array<string, mixed>>, sources: array<string, string>}
 */
function inventory(string $root, array $options): array
{
    $product = readJson($root.'/product.json');
    $composer = readJson($root.'/composer.json');
    $composerLock = readJson($root.'/composer.lock');
    $npmLock = readJson($root.'/package-lock.json');

    foreach (['name', 'id', 'summary'] as $field) {
        if (! is_string($product[$field] ?? null) || $product[$field] === '') {
            throw new RuntimeException('product.json has no "'.$field.'".');
        }
    }

    $components = [];

    foreach ($composerLock['packages'] ?? [] as $package) {
        $name = (string) ($package['name'] ?? '');
        $version = (string) ($package['version'] ?? '');

        if ($name === '' || $version === '') {
            continue;
        }

        $firstParty = ($package['dist']['type'] ?? '') === 'path';
        [$group, $short] = str_contains($name, '/') ? explode('/', $name, 2) : ['', $name];
        $hashes = [];
        $shasum = (string) ($package['dist']['shasum'] ?? '');

        if (preg_match('/^[0-9a-f]{40}$/', $shasum) === 1) {
            $hashes[] = ['alg' => 'SHA-1', 'content' => $shasum];
        }

        $reference = (string) ($package['source']['url'] ?? $package['dist']['url'] ?? '');

        $components[] = [
            'ecosystem' => 'composer',
            'name' => $name,
            'group' => $group,
            'short' => $short,
            'version' => $version,
            'purl' => 'pkg:composer/'.$name.'@'.rawurlencode($version),
            'licenses' => array_values(array_map('strval', (array) ($package['license'] ?? []))),
            'description' => (string) ($package['description'] ?? ''),
            'hashes' => $hashes,
            'reference' => $firstParty ? '' : $reference,
            'reference_type' => isset($package['source']['url']) ? 'vcs' : 'distribution',
            'first_party' => $firstParty,
            'folder' => 'vendor/'.$name,
        ];
    }

    foreach ($npmLock['packages'] ?? [] as $path => $package) {
        if ($path === '' || ! is_array($package) || ($package['dev'] ?? false) || ($package['optional'] ?? false) || ($package['devOptional'] ?? false) || ($package['link'] ?? false)) {
            continue;
        }

        $position = strrpos((string) $path, 'node_modules/');
        $name = $position === false ? (string) $path : substr((string) $path, $position + strlen('node_modules/'));
        $version = (string) ($package['version'] ?? '');

        if ($name === '' || $version === '') {
            continue;
        }

        [$group, $short] = str_starts_with($name, '@') && str_contains($name, '/') ? explode('/', $name, 2) : ['', $name];
        $hashes = [];

        if (preg_match('/^sha512-([A-Za-z0-9+\/=]+)$/', (string) ($package['integrity'] ?? ''), $match) === 1) {
            $raw = base64_decode($match[1], true);

            if (is_string($raw) && strlen($raw) === 64) {
                $hashes[] = ['alg' => 'SHA-512', 'content' => bin2hex($raw)];
            }
        }

        $components[] = [
            'ecosystem' => 'npm',
            'name' => $name,
            'group' => $group,
            'short' => $short,
            'version' => $version,
            'purl' => 'pkg:npm/'.($group === '' ? '' : rawurlencode($group).'/').$short.'@'.rawurlencode($version),
            'licenses' => isset($package['license']) ? [(string) $package['license']] : [],
            'description' => '',
            'hashes' => $hashes,
            'reference' => (string) ($package['resolved'] ?? ''),
            'reference_type' => 'distribution',
            'first_party' => false,
            'folder' => (string) $path,
        ];
    }

    if (isset($options['frankenphp'])) {
        $tag = (string) $options['frankenphp'];
        $version = ltrim($tag, 'v');
        $assets = $options['asset'] === [] ? ['' => ''] : $options['asset'];

        foreach ($assets as $asset => $sum) {
            $components[] = [
                'ecosystem' => 'frankenphp',
                'name' => 'frankenphp'.($asset === '' ? '' : ' ('.$asset.')'),
                'group' => '',
                'short' => 'frankenphp',
                'version' => $version,
                'purl' => 'pkg:github/php/frankenphp@'.rawurlencode($tag),
                'licenses' => ['MIT'],
                'description' => 'The server program of the desktop packages: FrankenPHP, with PHP and Caddy inside it.',
                'hashes' => $sum === '' ? [] : [['alg' => 'SHA-256', 'content' => $sum]],
                'reference' => $asset === '' ? 'https://github.com/php/frankenphp/releases/tag/'.$tag : 'https://github.com/php/frankenphp/releases/download/'.$tag.'/'.$asset,
                'reference_type' => 'distribution',
                'first_party' => false,
                'folder' => '',
                'asset' => $asset,
            ];
        }
    }

    if (isset($options['docker-base'])) {
        $image = (string) $options['docker-base'];
        $digest = str_contains($image, '@') ? substr($image, strpos($image, '@') + 1) : '';
        $nameTag = str_contains($image, '@') ? substr($image, 0, strpos($image, '@')) : $image;
        $tagAt = strrpos($nameTag, ':');
        $imageName = $tagAt === false ? $nameTag : substr($nameTag, 0, $tagAt);
        $tag = $tagAt === false ? 'latest' : substr($nameTag, $tagAt + 1);

        $components[] = [
            'ecosystem' => 'container',
            'name' => $imageName,
            'group' => '',
            'short' => $imageName,
            'version' => $tag,
            'purl' => 'pkg:docker/'.$imageName.($digest === '' ? '' : '@'.rawurlencode($digest)).'?tag='.rawurlencode($tag),
            'licenses' => [],
            'description' => 'The image the container image is built on (FrankenPHP\'s official image, on Debian).',
            'hashes' => preg_match('/^sha256:([0-9a-f]{64})$/', $digest, $match) === 1 ? [['alg' => 'SHA-256', 'content' => $match[1]]] : [],
            'reference' => '',
            'reference_type' => 'distribution',
            'first_party' => false,
            'folder' => '',
        ];
    }

    $unique = [];

    foreach ($components as $component) {
        $unique[$component['ecosystem'].' '.$component['name'].'@'.$component['version']] = $component;
    }

    ksort($unique, SORT_STRING);

    return [
        'product' => [
            'name' => $product['name'],
            'id' => $product['id'],
            'summary' => $product['summary'],
            'licenses' => array_values(array_map('strval', (array) ($composer['license'] ?? []))),
        ],
        'components' => array_values($unique),
        'sources' => [
            'composer.lock' => hash_file('sha256', $root.'/composer.lock'),
            'package-lock.json' => hash_file('sha256', $root.'/package-lock.json'),
        ],
    ];
}

/** A license list as one SPDX expression (Composer's list of several means a choice). */
function licenseExpression(array $licenses): string
{
    $licenses = array_values(array_filter($licenses, static fn (string $license): bool => trim($license) !== ''));

    if ($licenses === []) {
        return 'NOASSERTION';
    }

    if (count($licenses) === 1) {
        return $licenses[0];
    }

    return implode(' OR ', array_map(static fn (string $license): string => str_contains($license, ' ') ? '('.$license.')' : $license, $licenses));
}

function timestamp(array $options): string
{
    if (isset($options['timestamp'])) {
        $time = strtotime((string) $options['timestamp']);

        if ($time === false) {
            throw new RuntimeException('--timestamp is not a time.');
        }

        return gmdate('Y-m-d\TH:i:s\Z', $time);
    }

    $epoch = getenv('SOURCE_DATE_EPOCH');

    return gmdate('Y-m-d\TH:i:s\Z', is_string($epoch) && ctype_digit($epoch) ? (int) $epoch : time());
}

/** A UUID made from the inputs (RFC 9562 version 8), so the same release gives the same serial number. */
function serialNumber(array $inventory, array $options): string
{
    $hex = hash('sha256', json_encode([$options['version'], $inventory['sources'], array_column($inventory['components'], 'purl'), $options['asset']], JSON_THROW_ON_ERROR));
    $hex[12] = '8';
    $hex[16] = dechex((hexdec($hex[16]) & 0x3) | 0x8);

    return 'urn:uuid:'.substr($hex, 0, 8).'-'.substr($hex, 8, 4).'-'.substr($hex, 12, 4).'-'.substr($hex, 16, 4).'-'.substr($hex, 20, 12);
}

function sbom(array $inventory, array $options): string
{
    $product = $inventory['product'];
    $rootRef = $product['id'].'@'.$options['version'];
    $components = [];

    foreach ($inventory['components'] as $component) {
        $entry = [
            'type' => match ($component['ecosystem']) {
                'frankenphp' => 'application',
                'container' => 'container',
                default => 'library',
            },
            'bom-ref' => $component['ecosystem'] === 'frankenphp' && ($component['asset'] ?? '') !== ''
                ? $component['purl'].'#'.$component['asset']
                : $component['purl'],
        ];

        if ($component['group'] !== '') {
            $entry['group'] = $component['group'];
        }

        $entry['name'] = $component['ecosystem'] === 'frankenphp' ? 'frankenphp' : $component['short'];
        $entry['version'] = $component['version'];

        if ($component['description'] !== '') {
            $entry['description'] = $component['description'];
        }

        if ($component['licenses'] !== []) {
            $entry['licenses'] = [['expression' => licenseExpression($component['licenses'])]];
        }

        $entry['purl'] = $component['purl'];

        if ($component['hashes'] !== []) {
            $entry['hashes'] = $component['hashes'];
        }

        if ($component['reference'] !== '') {
            $entry['externalReferences'] = [['type' => $component['reference_type'], 'url' => $component['reference']]];
        }

        $properties = [['name' => 'anvil:ecosystem', 'value' => $component['ecosystem']]];

        if ($component['first_party']) {
            $properties[] = ['name' => 'anvil:first-party', 'value' => 'true'];
        }

        if (($component['asset'] ?? '') !== '') {
            $properties[] = ['name' => 'anvil:asset', 'value' => $component['asset']];
        }

        $entry['properties'] = $properties;
        $components[] = $entry;
    }

    $bom = [
        'bomFormat' => 'CycloneDX',
        'specVersion' => '1.6',
        'serialNumber' => serialNumber($inventory, $options),
        'version' => 1,
        'metadata' => [
            'timestamp' => timestamp($options),
            'tools' => [
                'components' => [[
                    'type' => 'application',
                    'name' => 'bill-of-materials.php',
                    'description' => 'scripts/bill-of-materials.php in the '.$product['name'].' repository: the lock files, read without any dependency.',
                ]],
            ],
            'component' => [
                'type' => 'application',
                'bom-ref' => $rootRef,
                'name' => $product['name'],
                'version' => $options['version'],
                'description' => $product['summary'],
                'licenses' => [['expression' => licenseExpression($product['licenses'])]],
            ],
            'properties' => [
                ['name' => 'anvil:source', 'value' => 'composer.lock packages (no development packages); package-lock.json packages not marked dev, optional or devOptional; the FrankenPHP release and the container base image the build used'],
                ['name' => 'anvil:composer.lock:sha256', 'value' => $inventory['sources']['composer.lock']],
                ['name' => 'anvil:package-lock.json:sha256', 'value' => $inventory['sources']['package-lock.json']],
            ],
        ],
        'components' => $components,
        'dependencies' => [[
            'ref' => $rootRef,
            'dependsOn' => array_column($components, 'bom-ref'),
        ]],
    ];

    return json_encode($bom, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n";
}

/** The license text an installed package carries, or null. */
function licenseText(string $root, string $folder): ?string
{
    if ($folder === '' || ! is_dir($root.'/'.$folder)) {
        return null;
    }

    foreach (['LICENSE', 'LICENSE.md', 'LICENSE.txt', 'LICENCE', 'LICENCE.md', 'LICENSE-MIT', 'COPYING', 'license', 'license.md', 'License.md'] as $name) {
        $path = $root.'/'.$folder.'/'.$name;

        if (is_file($path) && filesize($path) <= 262144) {
            return rtrim(str_replace("\r\n", "\n", (string) file_get_contents($path)))."\n";
        }
    }

    return null;
}

function notices(array $inventory, array $options, string $root): string
{
    $product = $inventory['product'];
    $title = 'Third-party notices for '.$product['name'].' '.$options['version'];
    $third = array_values(array_filter($inventory['components'], static fn (array $component): bool => ! $component['first_party'] && $component['ecosystem'] !== 'container'));
    $lines = [
        $title,
        str_repeat('=', strlen($title)),
        '',
        wordwrap($product['name'].' is free software under '.licenseExpression($product['licenses']).' (see LICENSE). A release ships the third-party software listed below, each under its own license. This list was made from the lock files of the release (the PHP packages installed without development packages, and the npm packages that are not development or optional only) and from FrankenPHP\'s own license, by scripts/bill-of-materials.php. The software bill of materials of the same release lists the same packages with their versions and checksums.', 78),
        '',
        'The packages',
        '------------',
        '',
    ];

    foreach ($third as $component) {
        $lines[] = sprintf('%-48s %-16s %s', $component['name'], $component['version'], licenseExpression($component['licenses']));
    }

    $lines[] = '';
    $lines[] = 'FrankenPHP';
    $lines[] = '----------';
    $lines[] = '';
    $lines[] = wordwrap('The desktop packages hold FrankenPHP'.(isset($options['frankenphp']) ? ' '.$options['frankenphp'] : '').' (MIT License, below), the official release program. FrankenPHP contains PHP, Caddy and the libraries they are built with, each under its own license; their texts are not collected here yet. The Windows package keeps the license files FrankenPHP\'s release folder carries in its "licenses" folder. The container image is built on FrankenPHP\'s official image, whose Debian packages keep their own copyright files in /usr/share/doc.', 78);
    $lines[] = '';
    $frankenphp = isset($options['frankenphp-license']) ? @file_get_contents((string) $options['frankenphp-license']) : false;
    $lines[] = is_string($frankenphp) && trim($frankenphp) !== ''
        ? rtrim(str_replace("\r\n", "\n", $frankenphp))
        : '(FrankenPHP\'s license text was not given to this build: see https://github.com/php/frankenphp/blob/main/LICENSE)';
    $lines[] = '';
    $lines[] = 'The license texts';
    $lines[] = '-----------------';

    foreach ($third as $component) {
        if ($component['ecosystem'] === 'frankenphp') {
            continue;
        }

        $lines[] = '';
        $lines[] = '=== '.$component['name'].' '.$component['version'].' ('.licenseExpression($component['licenses']).') ===';
        $lines[] = '';
        $text = licenseText($root, $component['folder']);
        $lines[] = $text === null
            ? '(The installed package carries no license file. Its license is '.licenseExpression($component['licenses']).($component['reference'] !== '' ? '; source: '.$component['reference'] : '').'.)'
            : rtrim($text);
    }

    return implode("\n", $lines)."\n";
}
