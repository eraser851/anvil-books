<?php

namespace Tests\Support;

use Anvil\Platform\Update\PackageBuilder;
use Anvil\Platform\Update\UpdateFormat;
use Anvil\Platform\Update\UpdateHelper;
use Anvil\Platform\Update\UpdateManifest;
use Anvil\Platform\Update\UpdateSignature;
use Anvil\Platform\Update\UpdateTarget;
use ArrayObject;
use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ZipArchive;

/**
 * Helpers for the update tests: a throwaway signing key that the app trusts, a
 * pretend program folder (the "install"), and update packages built the way the
 * package build makes them (Anvil\Platform\Update\PackageBuilder), for any version, platform
 * or key a test needs. The update helper of the launchers cannot run in a test,
 * so a stand-in records what it was asked to start.
 *
 * The program folder and the packages live in a folder of their own beside the
 * test's data folder, never inside it (the updater refuses that layout), and are
 * removed afterwards. Nothing here is a real key: every key is made for one test.
 */
trait MakesUpdates
{
    /** The version the pretend install is, unless a test says otherwise. */
    protected const INSTALLED_VERSION = '0.3.0';

    private ?string $updateWorkFolder = null;

    /** @var array{secret: string, public: string}|null */
    private ?array $updateKeys = null;

    /** What the stand-in helper was asked to start, one list per call: platform, install folder, port, working folder. */
    protected ?ArrayObject $helperCalls = null;

    protected function setUpMakesUpdates(): void
    {
        $this->updateWorkFolder = sys_get_temp_dir().DIRECTORY_SEPARATOR.'anvil-update-test-'.bin2hex(random_bytes(6));
        mkdir($this->updateWorkFolder, 0700, true);

        $this->updateKeys = UpdateSignature::generate();
        $trusted = $this->updateWorkFolder.DIRECTORY_SEPARATOR.'trusted-keys.txt';
        file_put_contents($trusted, "# test key\n".$this->updateKeys['public']." test\n");

        config([
            'anvil.version' => self::INSTALLED_VERSION,
            'anvil.update.trusted_keys_file' => $trusted,
            'anvil.update.install_dir' => $this->installFolder(),
            'anvil.update.port' => '48231',
        ]);

        $this->app->instance(UpdateTarget::class, new UpdateTarget('linux', 'x86_64'));

        $this->helperCalls = new ArrayObject;
        $this->app->instance(UpdateHelper::class, new class($this->helperCalls) extends UpdateHelper
        {
            public function __construct(private readonly ArrayObject $calls) {}

            public function start(string $platform, string $installDir, ?int $port, string $workingDirectory): void
            {
                $this->calls->append([$platform, $installDir, $port, $workingDirectory]);
            }
        });

        $this->makeInstallFolder(self::INSTALLED_VERSION);

        $this->beforeApplicationDestroyed(function (): void {
            if ($this->updateWorkFolder !== null) {
                $this->removeUpdateFolder($this->updateWorkFolder);
                $this->updateWorkFolder = null;
            }
        });
    }

    /** The folder for this test's program folder and packages (outside the data folder). */
    protected function updateWork(): string
    {
        return (string) $this->updateWorkFolder;
    }

    /** The pretend program folder: "<work>/Anvil Books" (with a space, as a real one may have). */
    protected function installFolder(): string
    {
        return $this->updateWork().DIRECTORY_SEPARATOR.'Anvil Books';
    }

    protected function stagingFolder(): string
    {
        return $this->installFolder().UpdateFormat::STAGING_SUFFIX;
    }

    /** The test's trusted signing key (the secret text). */
    protected function signingKey(): string
    {
        return (string) $this->updateKeys['secret'];
    }

    /** A program folder holding the version given, with what every version has. */
    protected function makeInstallFolder(string $version): void
    {
        $this->writeProgram($this->installFolder(), $version, 'linux', 'old');

        // A program folder that came from a package holds the package's list of files.
        file_put_contents($this->installFolder().DIRECTORY_SEPARATOR.UpdateFormat::MANIFEST, "{}\n");
    }

    /**
     * Build a package and return its path.
     *
     * @param  array{platform?: string, arch?: string, product?: string, key?: string|null, signature?: string|null, release?: string|null, omit?: list<string>, extra?: array<string, string>, name?: string}  $options
     */
    protected function makePackage(string $version, array $options = []): string
    {
        $platform = $options['platform'] ?? 'linux';
        $folder = $this->updateWork().DIRECTORY_SEPARATOR.'source-'.bin2hex(random_bytes(4));

        $this->writeProgram($folder, $options['release'] ?? $version, $platform, 'new '.$version);

        foreach ($options['omit'] ?? [] as $path) {
            unlink($folder.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $path));
        }

        foreach ($options['extra'] ?? [] as $path => $contents) {
            $file = $folder.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $path);
            @mkdir(dirname($file), 0755, true);
            file_put_contents($file, $contents);
        }

        $manifest = PackageBuilder::manifestFor($folder, $version, $platform, $options['arch'] ?? 'x86_64', $platform === 'linux' ? ['anvil-books-run', 'frankenphp'] : []);

        if (isset($options['product'])) {
            $manifest = new UpdateManifest($options['product'], $manifest->version, $manifest->platform, $manifest->arch, $manifest->createdAt, $manifest->files);
        }

        $destination = $this->updateWork().DIRECTORY_SEPARATOR.($options['name'] ?? UpdateFormat::packageName($version, $platform, $options['arch'] ?? 'x86_64'));
        @unlink($destination);

        $key = array_key_exists('key', $options) ? $options['key'] : $this->signingKey();
        PackageBuilder::write($folder, $destination, $manifest, $key, $options['signature'] ?? null);

        $this->removeUpdateFolder($folder);

        return $destination;
    }

    /** A copy of a package with one entry's bytes replaced (or removed, with null) or a new entry added. */
    protected function alteredPackage(string $package, string $entry, ?string $contents): string
    {
        $copy = $this->updateWork().DIRECTORY_SEPARATOR.'altered-'.bin2hex(random_bytes(4)).'.zip';
        copy($package, $copy);

        $zip = new ZipArchive;
        $this->assertTrue($zip->open($copy) === true);

        if ($contents === null) {
            $zip->deleteName($entry);
        } else {
            $zip->addFromString($entry, $contents);
        }

        $zip->close();

        return $copy;
    }

    /**
     * Every file under a folder, relative path => SHA-256, for "did anything change".
     *
     * @return array<string, string>
     */
    protected function treeOf(string $folder): array
    {
        if (! is_dir($folder)) {
            return [];
        }

        $files = [];
        $base = strlen(rtrim($folder, '/\\')) + 1;

        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($folder, FilesystemIterator::SKIP_DOTS)) as $item) {
            if ($item->isFile()) {
                $files[str_replace('\\', '/', substr($item->getPathname(), $base))] = (string) hash_file('sha256', $item->getPathname());
            }
        }

        ksort($files);

        return $files;
    }

    /** A program folder's worth of files: what every package must hold, and a little more. */
    private function writeProgram(string $folder, string $version, string $platform, string $marker): void
    {
        $files = [
            'Caddyfile' => "# server settings\n",
            'LICENSE' => "license text\n",
            'app/artisan' => "<?php // artisan\n",
            'app/artisan.php' => "<?php // artisan.php\n",
            'app/RELEASE.json' => json_encode(['version' => $version])."\n",
            'app/public/index.php' => '<?php // '.$marker."\n",
            'app/vendor/autoload.php' => "<?php // autoload\n",
            'app/resources/views/home.blade.php' => '<p>'.$marker."</p>\n",
            'app/database/migrations/0001_01_01_000000_create_users_table.php' => "<?php // migration\n",
        ];

        $files += $platform === 'windows'
            ? ['launcher.ps1' => "# launcher\n", 'start.cmd' => "@echo off\r\n", 'php.ini' => "; php\n", 'php.exe' => 'MZ'.$marker, 'frankenphp.exe' => 'MZ'.$marker, 'ext/php_zip.dll' => 'MZ']
            : ['anvil-books-run' => "#!/usr/bin/env bash\n# runner ".$marker."\n", 'frankenphp' => "\x7fELF ".$marker];

        foreach ($files as $path => $contents) {
            $file = $folder.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $path);
            @mkdir(dirname($file), 0755, true);
            file_put_contents($file, $contents);
        }
    }

    private function removeUpdateFolder(string $folder): void
    {
        if (! is_dir($folder)) {
            return;
        }

        $paths = [];

        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($folder, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $item) {
            $paths[$item->getPathname()] = $item->isDir() && ! $item->isLink();
        }

        foreach ($paths as $path => $isFolder) {
            $isFolder ? @rmdir($path) : @unlink($path);
        }

        @rmdir($folder);
    }
}
