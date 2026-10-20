<?php

namespace Tests\Feature;

use Anvil\Platform\InstallState;
use Anvil\Platform\SetupCode;
use Illuminate\Support\Facades\Artisan;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\TestCase;

/**
 * php artisan anvil:setup-code
 */
class SetupCodeCommandTest extends TestCase
{
    /** @return array{int, string} */
    private function runCommand(string ...$options): array
    {
        $output = new BufferedOutput;
        $exit = Artisan::call('anvil:setup-code', array_fill_keys($options, true), $output);

        return [$exit, $output->fetch()];
    }

    private function uninstall(): void
    {
        unlink(app(InstallState::class)->path());
    }

    public function test_before_setup_it_shows_the_code_and_where_it_is_kept(): void
    {
        $this->uninstall();

        [$exit, $output] = $this->runCommand();

        $code = app(SetupCode::class)->read();
        $this->assertSame(0, $exit);
        $this->assertNotNull($code);
        $this->assertStringContainsString('Enter this code on the first page of setup', $output);
        $this->assertStringContainsString($code, $output);
        $this->assertStringContainsString('setup-code.txt', $output);
    }

    public function test_raw_prints_the_code_alone(): void
    {
        $this->uninstall();

        [$exit, $output] = $this->runCommand('--raw');

        $this->assertSame(0, $exit);
        $this->assertSame(app(SetupCode::class)->read().PHP_EOL, $output);
    }

    public function test_it_shows_the_same_code_each_time(): void
    {
        $this->uninstall();

        $first = $this->runCommand('--raw')[1];

        $this->assertSame($first, $this->runCommand('--raw')[1]);
    }

    public function test_after_setup_there_is_no_code(): void
    {
        [$exit, $output] = $this->runCommand();

        $this->assertSame(0, $exit);
        $this->assertStringContainsString('Setup has finished, so there is no setup code.', $output);
        $this->assertFileDoesNotExist(app(SetupCode::class)->path());

        [$exit, $output] = $this->runCommand('--raw');
        $this->assertSame(0, $exit);
        $this->assertSame('', $output);
    }

    public function test_it_says_so_when_the_data_folder_cannot_be_written(): void
    {
        $this->uninstall();

        $blocker = $this->dataDirectory().DIRECTORY_SEPARATOR.'a-file';
        file_put_contents($blocker, 'x');
        config(['anvil.data_dir' => $blocker.DIRECTORY_SEPARATOR.'data']);

        [$exit, $output] = $this->runCommand();

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('The data folder could not be created.', $output);
    }
}
