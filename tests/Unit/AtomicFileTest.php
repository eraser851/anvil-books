<?php

namespace Tests\Unit;

use Anvil\Platform\AtomicFile;
use Anvil\Platform\StorageException;
use Tests\TestCase;

/**
 * Writing and creating whole files in one step.
 */
class AtomicFileTest extends TestCase
{
    private function path(string $name = 'file.txt'): string
    {
        return $this->dataDirectory().DIRECTORY_SEPARATOR.$name;
    }

    /** @return list<string> */
    private function leftovers(): array
    {
        return glob($this->dataDirectory().DIRECTORY_SEPARATOR.'.*.tmp') ?: [];
    }

    public function test_write_replaces_a_file(): void
    {
        AtomicFile::write($this->path(), 'first');
        AtomicFile::write($this->path(), 'second');

        $this->assertSame('second', file_get_contents($this->path()));
        $this->assertSame([], $this->leftovers());
    }

    public function test_create_makes_a_file_that_is_not_there(): void
    {
        $this->assertTrue(AtomicFile::create($this->path(), 'made'));

        $this->assertSame('made', file_get_contents($this->path()));
        $this->assertSame([], $this->leftovers());
    }

    public function test_create_never_replaces_a_file_that_is_there(): void
    {
        file_put_contents($this->path(), 'already here');

        $this->assertFalse(AtomicFile::create($this->path(), 'new'));

        $this->assertSame('already here', file_get_contents($this->path()));
        $this->assertSame([], $this->leftovers());
    }

    public function test_create_can_make_an_empty_file_and_its_folder(): void
    {
        $path = $this->dataDirectory().DIRECTORY_SEPARATOR.'deeper'.DIRECTORY_SEPARATOR.'empty.sqlite';

        $this->assertTrue(AtomicFile::create($path, ''));

        $this->assertFileExists($path);
        $this->assertSame(0, filesize($path));
    }

    public function test_create_says_so_when_the_folder_cannot_be_made(): void
    {
        $blocker = $this->path('a-file');
        file_put_contents($blocker, 'x');

        $this->expectException(StorageException::class);

        AtomicFile::create($blocker.DIRECTORY_SEPARATOR.'inside'.DIRECTORY_SEPARATOR.'file.txt', 'x');
    }

    public function test_the_new_file_is_private_to_its_owner_where_the_platform_supports_it(): void
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            $this->markTestSkipped('Windows does not have Unix file permissions, so mode 0600 cannot be checked here.');
        }

        AtomicFile::create($this->path(), 'private');

        $this->assertSame('0600', substr(sprintf('%o', fileperms($this->path())), -4));
    }
}
