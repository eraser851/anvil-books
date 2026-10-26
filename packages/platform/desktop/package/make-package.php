<?php

declare(strict_types=1);

/*
 * make-package.php - the PHP half of the package build: keys, the signed
 * manifest, the ZIP, and SHA256SUMS. package.sh (beside this file) assembles the
 * program folder and calls it. It uses the application's own classes
 * (Anvil\Platform\Update\PackageBuilder, UpdatePackage, UpdateSignature), so a
 * package the build writes is, by construction, one the updater reads. It needs
 * only the autoloader and the product's names from product.json, not a running
 * application.
 *
 * Usage:
 *   php make-package.php key SECRET_FILE PUBLIC_FILE
 *       Make a new signing key pair. The secret file is written private (mode
 *       0600) and must never be committed; the public file is one line for
 *       resources/update/trusted-keys.txt. Prints the key id.
 *   php make-package.php public-key SECRET_FILE
 *       Print the public key text that belongs to a signing key.
 *   php make-package.php build FOLDER VERSION PLATFORM ARCH SECRET_FILE OUT_DIR [PROGRAM ...]
 *       Make OUT_DIR/<id>-VERSION-PLATFORM-ARCH.zip from FOLDER (the whole
 *       program folder), signed with SECRET_FILE. Each PROGRAM is a path inside the
 *       folder that is a program (mode 0755). Prints the package's path.
 *   php make-package.php check PACKAGE PUBLIC_FILE
 *       Open a package the way the updater does, trusting only PUBLIC_FILE, and
 *       unpack it into a temporary folder that is removed again. Exit 0 when the
 *       updater would accept it.
 *   php make-package.php extract PACKAGE PUBLIC_FILE FOLDER
 *       Open a package the way the updater does, trusting only PUBLIC_FILE, and
 *       unpack it into FOLDER (which must not exist yet), with the modes the manifest
 *       lists: the program folder exactly as the updater would install it, plus its
 *       manifest and signature. The Linux tarball holds this folder.
 *   php make-package.php verify-folder FOLDER PUBLIC_FILE
 *       Check an unpacked or installed program folder against the signed manifest in
 *       it: the signature by the key in PUBLIC_FILE, then every listed file there with
 *       the listed size and SHA-256 (and, on Linux, runnable when the list says 0755),
 *       and nothing else there but the files Laravel writes into app/bootstrap/cache.
 *   php make-package.php trusted-keys FILE
 *       Check a file of public keys (one per line, "#" comments allowed), the way the
 *       app reads resources/update/trusted-keys.txt, and print its key lines. Exit 1
 *       when a line is not a key or there is none.
 *   php make-package.php sums OUT_DIR
 *       Write OUT_DIR/SHA256SUMS: one "<sha256>  <name>" line for every .zip and
 *       .tar.gz there.
 *
 * Exit codes: 0 done, 1 refused or failed (the reason is printed), 2 usage.
 *
 * It holds no key and reads none from anywhere but the files named. Nothing is
 * published.
 */

use Anvil\Core\ProductDefinition;
use Anvil\Platform\Update\Folders;
use Anvil\Platform\Update\PackageBuilder;
use Anvil\Platform\Update\TrustedKeys;
use Anvil\Platform\Update\UpdateException;
use Anvil\Platform\Update\UpdateFormat;
use Anvil\Platform\Update\UpdateManifest;
use Anvil\Platform\Update\UpdatePackage;
use Anvil\Platform\Update\UpdateSignature;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;

// The application this desktop build belongs to: this folder is packages/platform/desktop/package in it.
$root = dirname(__DIR__, 4);

if (! is_file($root.'/vendor/autoload.php')) {
    fwrite(STDERR, "ERROR: vendor/autoload.php is missing; run composer install first.\n");
    exit(2);
}

require $root.'/vendor/autoload.php';

// The application's classes take the product's names (the package's top folder, the
// runner's name, the product key in the manifest) from config('anvil'). There is no
// running application here, so they get them from the checkout's product.json, the
// way config/anvil.php does.
try {
    $product = ProductDefinition::load($root.'/product.json');
} catch (RuntimeException $exception) {
    fwrite(STDERR, 'ERROR: '.$exception->getMessage()."\n");
    exit(2);
}

Container::setInstance($container = new Container);
$container->instance('config', new Repository(['anvil' => ['product' => $product->key, 'id' => $product->id, 'name' => $product->name]]));

exit(main(array_slice($argv, 1)));

function usage(): int
{
    fwrite(STDERR, "Usage: php make-package.php key|public-key|build|check|extract|verify-folder|trusted-keys|sums ... (see the comment at the top of this file)\n");

    return 2;
}

function main(array $args): int
{
    $command = array_shift($args);

    try {
        return match ($command) {
            'key' => makeKey($args),
            'public-key' => publicKey($args),
            'build' => build($args),
            'check' => check($args),
            'extract' => extractPackage($args),
            'verify-folder' => verifyFolder($args),
            'trusted-keys' => trustedKeys($args),
            'sums' => sums($args),
            default => usage(),
        };
    } catch (UpdateException $exception) {
        fwrite(STDERR, 'ERROR: '.$exception->getMessage()."\n");

        return 1;
    }
}

function readSecret(string $file): string
{
    if (! is_file($file)) {
        throw new UpdateException('There is no signing key at '.$file.'.');
    }

    return trim((string) file_get_contents($file));
}

function makeKey(array $args): int
{
    if (count($args) !== 2) {
        return usage();
    }

    [$secretFile, $publicFile] = $args;

    if (file_exists($secretFile)) {
        throw new UpdateException('A file is already at '.$secretFile.'; a key is never written over.');
    }

    $keys = UpdateSignature::generate();
    $previous = umask(0077);

    try {
        if (file_put_contents($secretFile, $keys['secret']."\n") === false) {
            throw new UpdateException('The signing key could not be written.');
        }
    } finally {
        umask($previous);
    }

    @chmod($secretFile, 0600);
    file_put_contents($publicFile, $keys['public']."\n");

    echo UpdateSignature::keyId((string) UpdateSignature::decodePublic($keys['public'])), "\n";

    return 0;
}

function publicKey(array $args): int
{
    if (count($args) !== 1) {
        return usage();
    }

    echo UpdateSignature::publicKeyFor(readSecret($args[0])), "\n";

    return 0;
}

function build(array $args): int
{
    if (count($args) < 6) {
        return usage();
    }

    [$folder, $version, $platform, $arch, $secretFile, $out] = array_slice($args, 0, 6);
    $programs = array_slice($args, 6);

    if (! is_dir($out) && ! mkdir($out, 0755, true) && ! is_dir($out)) {
        throw new UpdateException('The output folder could not be made.');
    }

    $manifest = PackageBuilder::manifestFor($folder, $version, $platform, $arch, $programs);
    $destination = rtrim($out, '/\\').DIRECTORY_SEPARATOR.UpdateFormat::packageName($version, $platform, $arch);

    foreach ([...UpdateFormat::REQUIRED_FILES, ...UpdateFormat::platformFiles($platform)] as $required) {
        if ($manifest->file($required) === null) {
            throw new UpdateException('The program folder lacks "'.$required.'", which every package must hold.');
        }
    }

    PackageBuilder::write($folder, $destination, $manifest, readSecret($secretFile));

    echo $destination, "\n";

    return 0;
}

function check(array $args): int
{
    if (count($args) !== 2) {
        return usage();
    }

    [$package, $publicFile] = $args;
    $trusted = TrustedKeys::parse((string) @file_get_contents($publicFile));
    $opened = UpdatePackage::open($package, $trusted);
    $target = sys_get_temp_dir().DIRECTORY_SEPARATOR.'anvil-package-check-'.bin2hex(random_bytes(6));

    try {
        $opened->extractTo($target);
    } finally {
        $opened->close();
        Folders::removeTree($target);
    }

    printf("PASS: %s is version %s for %s %s, %d files, signed with key %s; it unpacks whole.\n", basename($package), $opened->manifest->version, $opened->manifest->platform, $opened->manifest->arch, count($opened->manifest->files), $opened->keyId);

    return 0;
}

function extractPackage(array $args): int
{
    if (count($args) !== 3) {
        return usage();
    }

    [$package, $publicFile, $target] = $args;
    $trusted = TrustedKeys::parse((string) @file_get_contents($publicFile));
    $opened = UpdatePackage::open($package, $trusted);

    try {
        $opened->extractTo($target);
    } finally {
        $opened->close();
    }

    printf("Unpacked %s (version %s, %d files, signed with key %s) into %s.\n", basename($package), $opened->manifest->version, count($opened->manifest->files), $opened->keyId, $target);

    return 0;
}

function verifyFolder(array $args): int
{
    if (count($args) !== 2 || ! is_dir($args[0])) {
        return usage();
    }

    [$folder, $publicFile] = $args;
    $folder = rtrim($folder, '/\\');
    $manifestBytes = @file_get_contents($folder.DIRECTORY_SEPARATOR.UpdateFormat::MANIFEST);
    $signature = @file_get_contents($folder.DIRECTORY_SEPARATOR.UpdateFormat::SIGNATURE);

    if (! is_string($manifestBytes) || ! is_string($signature)) {
        throw new UpdateException('The folder holds no '.UpdateFormat::MANIFEST.' and '.UpdateFormat::SIGNATURE.', so it is not a program folder made from a package.');
    }

    $keyId = UpdateSignature::verify($manifestBytes, $signature, TrustedKeys::parse((string) @file_get_contents($publicFile)));
    $manifest = UpdateManifest::fromJson($manifestBytes);
    $problems = [];
    $listed = [UpdateFormat::MANIFEST => true, UpdateFormat::SIGNATURE => true];

    foreach ($manifest->files as $file) {
        $listed[$file['path']] = true;
        $path = $folder.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $file['path']);

        if (! is_file($path) || is_link($path)) {
            $problems[] = $file['path'].' is missing';
        } elseif (filesize($path) !== $file['size'] || hash_file('sha256', $path) !== $file['sha256']) {
            $problems[] = $file['path'].' differs from the signed list';
        } elseif (DIRECTORY_SEPARATOR === '/' && $file['mode'] === '0755' && ! is_executable($path)) {
            $problems[] = $file['path'].' is not runnable';
        }
    }

    $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($folder, FilesystemIterator::SKIP_DOTS));

    foreach ($items as $item) {
        $relative = ltrim(str_replace('\\', '/', substr($item->getPathname(), strlen($folder))), '/');

        // Laravel writes its own cache files here the first time the app runs; nothing else belongs in the folder.
        if (! isset($listed[$relative]) && ! str_starts_with($relative, 'app/bootstrap/cache/')) {
            $problems[] = $relative.' is not in the signed list';
        }
    }

    foreach (array_slice($problems, 0, 20) as $problem) {
        echo 'FAIL: ', $problem, "\n";
    }

    if ($problems !== []) {
        printf("FAIL: %s does not match its signed list (%d problems).\n", $folder, count($problems));

        return 1;
    }

    printf("PASS: %s is version %s for %s %s, %d files, exactly as signed with key %s.\n", $folder, $manifest->version, $manifest->platform, $manifest->arch, count($manifest->files), $keyId);

    return 0;
}

function trustedKeys(array $args): int
{
    if (count($args) !== 1 || ! is_file($args[0])) {
        return usage();
    }

    $text = (string) file_get_contents($args[0]);

    if (TrustedKeys::parse($text) === []) {
        throw new UpdateException('The file holds no public key, or a line that is not one ("anvil-update-public-key:1:..."), so the app would trust nothing.');
    }

    foreach (preg_split('/\r\n|\r|\n/', $text) ?: [] as $line) {
        $line = trim($line);

        if ($line !== '' && ! str_starts_with($line, '#')) {
            echo $line, "\n";
        }
    }

    return 0;
}

function sums(array $args): int
{
    if (count($args) !== 1 || ! is_dir($args[0])) {
        return usage();
    }

    $lines = [];
    $base = rtrim($args[0], '/\\').DIRECTORY_SEPARATOR;
    $files = [...(glob($base.'*.zip') ?: []), ...(glob($base.'*.tar.gz') ?: [])];
    sort($files, SORT_STRING);

    foreach ($files as $file) {
        $lines[] = hash_file('sha256', $file).'  '.basename($file);
    }

    if ($lines === []) {
        throw new UpdateException('There is no package in '.$args[0].'.');
    }

    file_put_contents(rtrim($args[0], '/\\').DIRECTORY_SEPARATOR.'SHA256SUMS', implode("\n", $lines)."\n");
    echo implode("\n", $lines), "\n";

    return 0;
}
