<?php

namespace Tests\Unit;

use Anvil\Platform\AppKey;
use Tests\TestCase;

/**
 * The application key kept in app.key in the data folder.
 */
class AppKeyTest extends TestCase
{
    private function keys(): AppKey
    {
        return new AppKey;
    }

    public function test_there_is_no_key_until_one_is_made(): void
    {
        $this->assertFalse($this->keys()->exists());
        $this->assertNull($this->keys()->read());
        $this->assertSame($this->dataDirectory().DIRECTORY_SEPARATOR.'app.key', $this->keys()->path());
    }

    public function test_a_new_key_is_32_random_bytes_in_the_framework_format(): void
    {
        $key = $this->keys()->readOrCreate();

        $this->assertIsString($key);
        $this->assertMatchesRegularExpression(AppKey::PATTERN, $key);
        $this->assertSame(32, strlen((string) base64_decode(substr($key, 7), true)));
        $this->assertNotSame(AppKey::generate(), AppKey::generate());
    }

    public function test_a_saved_key_is_read_back_and_never_replaced(): void
    {
        $key = $this->keys()->readOrCreate();

        $this->assertSame($key, $this->keys()->readOrCreate());
        $this->assertSame($key, $this->keys()->read());
    }

    public function test_a_key_written_by_a_desktop_launcher_is_read_with_or_without_a_line_ending(): void
    {
        $key = AppKey::generate();

        file_put_contents($this->keys()->path(), $key);
        $this->assertSame($key, $this->keys()->read());

        file_put_contents($this->keys()->path(), $key."\n");
        $this->assertSame($key, $this->keys()->read());
    }

    public function test_a_damaged_file_is_left_alone(): void
    {
        file_put_contents($this->keys()->path(), 'base64:not-a-key');

        $this->assertTrue($this->keys()->exists());
        $this->assertNull($this->keys()->read());
        $this->assertNull($this->keys()->readOrCreate());
        $this->assertSame('base64:not-a-key', file_get_contents($this->keys()->path()));
    }

    public function test_the_key_file_is_private_to_its_owner_where_the_platform_supports_it(): void
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            $this->markTestSkipped('Windows does not have Unix file permissions, so mode 0600 cannot be checked here.');
        }

        $this->keys()->readOrCreate();

        $this->assertSame('0600', substr(sprintf('%o', fileperms($this->keys()->path())), -4));
    }
}
