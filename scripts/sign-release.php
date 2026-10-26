<?php

declare(strict_types=1);

/*
 * sign-release.php - signs a release's manifests with the release key, offline, on
 * the maintainer's own computer (plan decision P7; the key decided October 24, 2026:
 * an offline key held by the maintainer, never in the repository or in CI). It is
 * what docs/release-process.md runs between "download the release workflow's
 * artifact" and "upload the release by hand".
 *
 * No real key exists yet. Until one does, this has only been run with throwaway keys
 * (its tests make them in a temporary folder).
 *
 * Usage:
 *   php scripts/sign-release.php sign FOLDER SECRET_KEY_FILE [--ci-key PUBLIC_FILE]
 *   php scripts/sign-release.php verify FOLDER PUBLIC_KEY_FILE
 *
 * FOLDER is the release workflow's artifact, unpacked: the packages, SHA256SUMS, the
 * bill of materials, the notices, and ci-public-key.txt (the public half of the
 * throwaway key CI signed the update packages with; --ci-key names another file).
 *
 * sign, in order, changing nothing until every check has passed:
 *   1. every file SHA256SUMS lists is there and matches it;
 *   2. each update package (<id>-<version>-<platform>-x86_64.zip) opens the way the
 *      updater opens it, signed by the CI key (or already by this key), and its own
 *      list of trusted keys (app/resources/update/trusted-keys.txt) holds the key you
 *      are signing with, so an install of it accepts the next release signed the same
 *      way (the release workflow writes the release's public keys there, from its
 *      trusted_public_keys input);
 *   3. each one is written again with the same files and the same manifest, signed
 *      with your key, and opened again as the updater would, trusting only your key;
 *   4. SHA256SUMS is written again with the new packages' checksums, and signed:
 *      SHA256SUMS.sig, one line, "anvil-release-signature:1:<key id>:<signature>", an
 *      Ed25519 signature of "anvil-release/1/sums", a line break and SHA256SUMS's
 *      exact bytes; release-public-key.txt gets the key's public half.
 * The copies of the program folder inside the tarball, the installer, the AUR package
 * and the container image keep the signature CI made: nothing checks that copy (the
 * updater checks the package it is given), and SHA256SUMS.sig covers those files.
 *
 * verify: SHA256SUMS.sig is a signature by the key in PUBLIC_KEY_FILE, every listed
 * file matches SHA256SUMS, and every update package opens, trusting only that key.
 *
 * The secret key file is the one "php packages/platform/desktop/package/make-package.php
 * key" makes ("anvil-update-secret-key:1:..."); the same key signs the packages and
 * SHA256SUMS. It is read, never copied, and never printed.
 *
 * Exit codes: 0 signed or verified, 1 refused (the reason is printed), 2 usage.
 */

use Anvil\Core\ProductDefinition;
use Anvil\Platform\Update\Folders;
use Anvil\Platform\Update\PackageBuilder;
use Anvil\Platform\Update\TrustedKeys;
use Anvil\Platform\Update\UpdateException;
use Anvil\Platform\Update\UpdateFormat;
use Anvil\Platform\Update\UpdatePackage;
use Anvil\Platform\Update\UpdateSignature;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;

const RELEASE_SIGNATURE_PREFIX = 'anvil-release-signature:1:';
const RELEASE_SIGNATURE_CONTEXT = 'anvil-release/1/sums';

$root = dirname(__DIR__);

if (! is_file($root.'/vendor/autoload.php')) {
    fwrite(STDERR, "ERROR: vendor/autoload.php is missing; run composer install first.\n");
    exit(2);
}

require $root.'/vendor/autoload.php';

try {
    $product = ProductDefinition::load($root.'/product.json');
} catch (RuntimeException $exception) {
    fwrite(STDERR, 'ERROR: '.$exception->getMessage()."\n");
    exit(2);
}

// The update classes take the product's names from config('anvil'), as in make-package.php.
Container::setInstance($container = new Container);
$container->instance('config', new Repository(['anvil' => ['product' => $product->key, 'id' => $product->id, 'name' => $product->name]]));

exit(main(array_slice($argv, 1)));

function usage(): int
{
    fwrite(STDERR, "Usage: php scripts/sign-release.php sign FOLDER SECRET_KEY_FILE [--ci-key PUBLIC_FILE]\n       php scripts/sign-release.php verify FOLDER PUBLIC_KEY_FILE\n");

    return 2;
}

function main(array $args): int
{
    $command = array_shift($args);

    try {
        return match ($command) {
            'sign' => sign($args),
            'verify' => verify($args),
            default => usage(),
        };
    } catch (UpdateException|RuntimeException $exception) {
        fwrite(STDERR, 'REFUSED: '.$exception->getMessage()."\n");

        return 1;
    }
}

/**
 * The lines of SHA256SUMS, name => checksum, in their order, after checking each file.
 *
 * @return array<string, string>
 */
function checkedSums(string $folder): array
{
    $text = @file_get_contents($folder.'/SHA256SUMS');

    if (! is_string($text)) {
        throw new RuntimeException('There is no SHA256SUMS in '.$folder.'.');
    }

    $sums = [];

    foreach (preg_split('/\r\n|\n/', rtrim($text)) ?: [] as $line) {
        if (preg_match('/^([0-9a-f]{64}) [ *]([A-Za-z0-9][A-Za-z0-9._+-]*)$/', $line, $match) !== 1) {
            throw new RuntimeException('SHA256SUMS has a line that is not "<sha256>  <file name>": '.substr($line, 0, 80));
        }

        $path = $folder.'/'.$match[2];

        if (! is_file($path)) {
            throw new RuntimeException($match[2].' is listed in SHA256SUMS but is not in the folder.');
        }

        if (! hash_equals($match[1], (string) hash_file('sha256', $path))) {
            throw new RuntimeException($match[2].' does not match its line in SHA256SUMS: it changed after the build, or the download is damaged.');
        }

        $sums[$match[2]] = $match[1];
    }

    if ($sums === []) {
        throw new RuntimeException('SHA256SUMS lists no file.');
    }

    return $sums;
}

/** Whether a file name is one of this product's update packages. */
function isUpdatePackage(string $name): bool
{
    return preg_match('/^'.preg_quote(UpdateFormat::root(), '/').'-.+-(windows|linux)-x86_64\.zip$/', $name) === 1;
}

/** @return array{0: string, 1: string} the raw 64-byte secret key and the public key text */
function readSecretKey(string $file): array
{
    $text = trim((string) @file_get_contents($file));

    if (! str_starts_with($text, UpdateSignature::SECRET_PREFIX)) {
        throw new RuntimeException('The key file does not hold a signing key ("'.UpdateSignature::SECRET_PREFIX.'...").');
    }

    $secret = base64_decode(substr($text, strlen(UpdateSignature::SECRET_PREFIX)), true);

    if (! is_string($secret) || strlen($secret) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
        throw new RuntimeException('The key file does not hold a signing key.');
    }

    return [$secret, UpdateSignature::publicKeyFor($text)];
}

/** The key id and the raw key of one public key text (the first key line of a file). */
function readPublicKey(string $file): array
{
    $keys = TrustedKeys::parse((string) @file_get_contents($file));

    if (count($keys) !== 1) {
        throw new RuntimeException($file.' does not hold exactly one public key ("'.UpdateSignature::PUBLIC_PREFIX.'...").');
    }

    return [array_key_first($keys), reset($keys)];
}

/** Opens a package as the updater does, unpacks it into a temporary folder to check every byte, and closes it. */
function openAndCheck(string $path, array $trusted): UpdatePackage
{
    $opened = UpdatePackage::open($path, $trusted);
    $target = sys_get_temp_dir().DIRECTORY_SEPARATOR.'anvil-sign-check-'.bin2hex(random_bytes(6));

    try {
        $opened->extractTo($target);
    } finally {
        Folders::removeTree($target);
    }

    return $opened;
}

function signatureMessage(string $sums): string
{
    return RELEASE_SIGNATURE_CONTEXT."\n".$sums;
}

function sign(array $args): int
{
    $ciKey = null;
    $rest = [];

    for ($i = 0; $i < count($args); $i++) {
        if ($args[$i] === '--ci-key' && isset($args[$i + 1])) {
            $ciKey = $args[++$i];
        } else {
            $rest[] = $args[$i];
        }
    }

    if (count($rest) !== 2 || ! is_dir($rest[0])) {
        return usage();
    }

    $folder = rtrim($rest[0], '/\\');
    [$secret, $publicText] = readSecretKey($rest[1]);
    $public = (string) UpdateSignature::decodePublic($publicText);
    $keyId = UpdateSignature::keyId($public);

    try {
        $ciKey ??= $folder.'/ci-public-key.txt';
        [$ciId, $ciPublic] = readPublicKey($ciKey);
        $trusted = [$ciId => $ciPublic, $keyId => $public];

        // 1 and 2: everything is checked before anything is changed.
        $sums = checkedSums($folder);
        $packages = array_values(array_filter(array_keys($sums), 'isUpdatePackage'));

        if ($packages === []) {
            throw new RuntimeException('SHA256SUMS lists no update package ('.UpdateFormat::root().'-<version>-<platform>-x86_64.zip).');
        }

        foreach ($packages as $name) {
            $opened = openAndCheck($folder.'/'.$name, $trusted);

            try {
                $own = TrustedKeys::parse($opened->readListed('app/resources/update/trusted-keys.txt'));
            } finally {
                $opened->close();
            }

            if (! isset($own[$keyId])) {
                throw new RuntimeException(sprintf('%s trusts the keys %s, not the key you are signing with (%s), so an install of it could never take the next release signed with it. Build the release again with this key\'s public half (and the backup key\'s) in the release workflow\'s trusted_public_keys. Nothing was changed.', $name, $own === [] ? '(none)' : implode(', ', array_keys($own)), $keyId));
            }

            echo 'PASS: ', $name, ' is whole, signed by key ', $opened->keyId, ', and trusts key ', $keyId, ".\n";
        }

        // 3. The packages again, signed with this key.
        foreach ($packages as $name) {
            $path = $folder.'/'.$name;
            $opened = UpdatePackage::open($path, $trusted);
            $work = sys_get_temp_dir().DIRECTORY_SEPARATOR.'anvil-sign-'.bin2hex(random_bytes(6));
            $staged = $work.DIRECTORY_SEPARATOR.'folder';
            $signed = $path.'.signing';

            try {
                $opened->extractTo($staged);
                @unlink($staged.DIRECTORY_SEPARATOR.UpdateFormat::MANIFEST);
                @unlink($staged.DIRECTORY_SEPARATOR.UpdateFormat::SIGNATURE);
                @unlink($signed);
                $written = PackageBuilder::write($staged, $signed, $opened->manifest, base64EncodeSecret($secret));

                if ($written !== $opened->manifestBytes) {
                    throw new RuntimeException($name.'\'s manifest would not be written back exactly as it was, so it was not signed.');
                }
            } finally {
                $opened->close();
                Folders::removeTree($work);
            }

            $check = openAndCheck($signed, [$keyId => $public]);
            $check->close();
            echo 'PASS: ', $name, " is signed again with key {$keyId}, and opens trusting that key only.\n";
        }

        // Only now, with every signed copy made and checked, are the packages replaced.
        foreach ($packages as $name) {
            $path = $folder.'/'.$name;

            if (! rename($path.'.signing', $path)) {
                throw new RuntimeException($name.' could not be replaced by its signed copy ('.$name.'.signing is left beside it).');
            }

            $sums[$name] = (string) hash_file('sha256', $path);
        }

        // 4. SHA256SUMS, and its signature.
        $text = '';

        foreach ($sums as $name => $sum) {
            $text .= $sum.'  '.$name."\n";
        }

        $signature = sodium_crypto_sign_detached(signatureMessage($text), $secret);
    } finally {
        sodium_memzero($secret);
    }

    file_put_contents($folder.'/SHA256SUMS', $text);
    file_put_contents($folder.'/SHA256SUMS.sig', RELEASE_SIGNATURE_PREFIX.$keyId.':'.base64_encode($signature)."\n");
    file_put_contents($folder.'/release-public-key.txt', $publicText." release key\n");

    echo "PASS: SHA256SUMS is written again and signed with key {$keyId} (SHA256SUMS.sig); release-public-key.txt holds its public half.\n";
    echo "Signed. Check it with: php scripts/sign-release.php verify {$folder} release-public-key.txt (in that folder)\n";

    return 0;
}

/** The secret key text for PackageBuilder, from the raw key. */
function base64EncodeSecret(string $secret): string
{
    return UpdateSignature::SECRET_PREFIX.base64_encode($secret);
}

function verify(array $args): int
{
    if (count($args) !== 2 || ! is_dir($args[0])) {
        return usage();
    }

    $folder = rtrim($args[0], '/\\');
    $keyFile = is_file($args[1]) ? $args[1] : $folder.'/'.$args[1];
    [$keyId, $public] = readPublicKey($keyFile);
    $sums = (string) @file_get_contents($folder.'/SHA256SUMS');
    $line = trim((string) @file_get_contents($folder.'/SHA256SUMS.sig'));

    if (preg_match('/^'.preg_quote(RELEASE_SIGNATURE_PREFIX, '/').'([0-9a-f]{16}):([A-Za-z0-9+\/]{86}==)$/D', $line, $match) !== 1) {
        throw new RuntimeException('SHA256SUMS.sig is missing or is not a release signature.');
    }

    if ($match[1] !== $keyId) {
        throw new RuntimeException('SHA256SUMS.sig is signed with key '.$match[1].', not with the key given ('.$keyId.').');
    }

    if (! sodium_crypto_sign_verify_detached((string) base64_decode($match[2], true), signatureMessage($sums), $public)) {
        throw new RuntimeException('SHA256SUMS.sig does not match SHA256SUMS: one of them was changed after signing.');
    }

    echo "PASS: SHA256SUMS is signed with key {$keyId}.\n";

    $checked = checkedSums($folder);
    echo 'PASS: all ', count($checked), " files listed in SHA256SUMS match it.\n";

    foreach (array_filter(array_keys($checked), 'isUpdatePackage') as $name) {
        $opened = openAndCheck($folder.'/'.$name, [$keyId => $public]);
        $opened->close();
        echo 'PASS: ', $name, " opens as the updater opens it, signed with key {$keyId}.\n";
    }

    return 0;
}
