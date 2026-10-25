<?php

namespace Tests\Unit\Transfer;

use Anvil\Platform\Transfer\FileChanges;
use Tests\TestCase;

/**
 * Putting files back as they were after a failed import.
 */
class FileChangesTest extends TestCase
{
    private function path(string $name): string
    {
        return $this->dataDirectory().DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $name);
    }

    public function test_a_replaced_file_gets_its_old_contents_back(): void
    {
        file_put_contents($this->path('settings.json'), 'old');
        $changes = new FileChanges;

        $changes->write($this->path('settings.json'), 'new');
        $this->assertSame('new', file_get_contents($this->path('settings.json')));

        $changes->rollBack();

        $this->assertSame('old', file_get_contents($this->path('settings.json')));
    }

    public function test_a_file_that_did_not_exist_is_deleted_and_so_is_the_folder_made_for_it(): void
    {
        $changes = new FileChanges;

        $changes->write($this->path('branding/logo.png'), 'picture');
        $this->assertFileExists($this->path('branding/logo.png'));

        $changes->rollBack();

        $this->assertFileDoesNotExist($this->path('branding/logo.png'));
        $this->assertDirectoryDoesNotExist($this->path('branding'));
    }

    public function test_a_folder_that_was_there_before_is_left_alone(): void
    {
        mkdir($this->path('branding'));
        file_put_contents($this->path('branding/other.txt'), 'mine');
        $changes = new FileChanges;

        $changes->write($this->path('branding/logo.png'), 'picture');
        $changes->rollBack();

        $this->assertFileDoesNotExist($this->path('branding/logo.png'));
        $this->assertSame('mine', file_get_contents($this->path('branding/other.txt')));
    }

    public function test_only_the_first_change_to_a_file_counts_as_the_state_to_go_back_to(): void
    {
        file_put_contents($this->path('a.txt'), 'original');
        $changes = new FileChanges;

        $changes->write($this->path('a.txt'), 'first');
        $changes->write($this->path('a.txt'), 'second');
        $changes->rollBack();

        $this->assertSame('original', file_get_contents($this->path('a.txt')));
    }

    public function test_a_file_noted_before_something_else_changes_it_is_put_back_too(): void
    {
        file_put_contents($this->path('marker.json'), 'before');
        $changes = new FileChanges;

        $changes->remember($this->path('marker.json'));
        file_put_contents($this->path('marker.json'), 'changed by someone else');
        $changes->rollBack();

        $this->assertSame('before', file_get_contents($this->path('marker.json')));
    }

    public function test_a_file_noted_that_was_never_made_is_not_an_error(): void
    {
        $changes = new FileChanges;

        $changes->remember($this->path('marker.json'));
        $changes->rollBack();

        $this->assertFileDoesNotExist($this->path('marker.json'));
    }

    public function test_rolling_back_twice_does_nothing_the_second_time(): void
    {
        file_put_contents($this->path('a.txt'), 'original');
        $changes = new FileChanges;

        $changes->write($this->path('a.txt'), 'new');
        $changes->rollBack();
        file_put_contents($this->path('a.txt'), 'later');
        $changes->rollBack();

        $this->assertSame('later', file_get_contents($this->path('a.txt')));
    }

    public function test_a_folder_that_has_other_files_in_it_by_then_is_not_removed(): void
    {
        $changes = new FileChanges;

        $changes->write($this->path('branding/logo.png'), 'picture');
        file_put_contents($this->path('branding/someone-elses.txt'), 'keep');
        $changes->rollBack();

        $this->assertFileDoesNotExist($this->path('branding/logo.png'));
        $this->assertSame('keep', file_get_contents($this->path('branding/someone-elses.txt')));
    }
}
