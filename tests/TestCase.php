<?php

namespace Tests;

use Anvil\Platform\InstallState;
use FilesystemIterator;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

abstract class TestCase extends BaseTestCase
{
    /** The data folder made for the running test, or null before it exists. */
    private ?string $dataDirectory = null;

    protected function setUp(): void
    {
        // tests/bootstrap.php sets this when the engine chosen with
        // ANVIL_TEST_DB has no connection values in the environment.
        $skip = $_ENV['ANVIL_TEST_DB_SKIP'] ?? '';

        if ($skip !== '') {
            $this->markTestSkipped($skip);
        }

        parent::setUp();

        // Pages are tested without a built front end, so tests do not need
        // "npm run build" first.
        $this->withoutVite();

        // Every test gets its own empty data folder, so nothing is read from
        // or written to a real one, and tests cannot affect each other.
        $this->dataDirectory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'anvil-test-'.bin2hex(random_bytes(8));
        mkdir($this->dataDirectory, 0700, true);
        config(['anvil.data_dir' => $this->dataDirectory]);

        // Most tests are about an installed application. The setup wizard's
        // tests opt out with Tests\Concerns\StartsUninstalled.
        if ($this->startsInstalled()) {
            app(InstallState::class)->markInstalled();
        }
    }

    protected function tearDown(): void
    {
        try {
            // First, so the application lets go of any file it still has open
            // (a log file, for example). On Windows an open file keeps its folder alive.
            parent::tearDown();
        } finally {
            if ($this->dataDirectory !== null) {
                $this->removeDirectory($this->dataDirectory);
                $this->dataDirectory = null;
            }
        }
    }

    /** Whether the application counts as installed when the test starts. */
    protected function startsInstalled(): bool
    {
        return true;
    }

    /** The temporary data folder of the running test. */
    protected function dataDirectory(): string
    {
        return (string) $this->dataDirectory;
    }

    private function removeDirectory(string $directory): void
    {
        if (! is_dir($directory)) {
            return;
        }

        // Collect everything first and let go of the iterator: on Windows a folder
        // that is still open cannot be removed.
        $paths = [];
        $items = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($items as $item) {
            $paths[$item->getPathname()] = $item->isDir() && ! $item->isLink();
        }

        unset($items, $item);

        foreach ($paths as $path => $isDirectory) {
            $isDirectory ? @rmdir($path) : @unlink($path);
        }

        @rmdir($directory);
    }
}
