<?php

namespace Tests\Unit;

use Anvil\Platform\SetupCode;
use Tests\Concerns\StartsUninstalled;
use Tests\TestCase;

/**
 * The setup code: setup-code.txt in the data folder.
 */
class SetupCodeTest extends TestCase
{
    use StartsUninstalled;

    private const SHAPE = '/^[0-9A-HJKMNP-TV-Z]{4}-[0-9A-HJKMNP-TV-Z]{4}-[0-9A-HJKMNP-TV-Z]{4}-[0-9A-HJKMNP-TV-Z]{4}$/D';

    private function code(): SetupCode
    {
        return new SetupCode;
    }

    public function test_there_is_no_code_until_one_is_needed(): void
    {
        $this->assertNull($this->code()->read());
        $this->assertNull($this->code()->fingerprint());
        $this->assertFalse($this->code()->matches(''));
        $this->assertFileDoesNotExist($this->code()->path());
    }

    public function test_the_code_is_setup_code_txt_in_the_data_folder(): void
    {
        $this->assertSame($this->dataDirectory().DIRECTORY_SEPARATOR.'setup-code.txt', $this->code()->path());
    }

    public function test_a_new_code_is_sixteen_unambiguous_characters_in_four_groups(): void
    {
        $code = $this->code()->current();

        $this->assertMatchesRegularExpression(self::SHAPE, $code);
        $this->assertSame($code.PHP_EOL, file_get_contents($this->code()->path()));
    }

    public function test_the_same_code_comes_back_until_it_is_forgotten(): void
    {
        $first = $this->code()->current();

        $this->assertSame($first, $this->code()->current());
        $this->assertSame($first, (new SetupCode)->read());

        $this->code()->forget();
        $this->assertFileDoesNotExist($this->code()->path());

        $this->assertMatchesRegularExpression(self::SHAPE, $this->code()->current());
    }

    public function test_codes_are_random(): void
    {
        $seen = [];

        for ($i = 0; $i < 20; $i++) {
            $this->code()->forget();
            $seen[$this->code()->current()] = true;
        }

        $this->assertCount(20, $seen);
    }

    public function test_typing_is_forgiving_about_case_spaces_dashes_and_look_alike_letters(): void
    {
        file_put_contents($this->code()->path(), "7KQ2-M9XD-401W-HC3F\n");

        $this->assertTrue($this->code()->matches('7KQ2-M9XD-401W-HC3F'));
        $this->assertTrue($this->code()->matches('7kq2m9xd401whc3f'));
        $this->assertTrue($this->code()->matches(' 7KQ2 M9XD 401W HC3F '));
        $this->assertTrue($this->code()->matches('7KQ2-M9XD-4OIW-HC3F'));
        $this->assertTrue($this->code()->matches('7KQ2-M9XD-4oLW-HC3F'));

        $this->assertFalse($this->code()->matches('7KQ2-M9XD-401W-HC3G'));
        $this->assertFalse($this->code()->matches('7KQ2-M9XD-401W'));
        $this->assertFalse($this->code()->matches(''));
    }

    public function test_the_fingerprint_follows_the_code_and_does_not_contain_it(): void
    {
        $code = $this->code()->current();
        $fingerprint = $this->code()->fingerprint();

        $this->assertIsString($fingerprint);
        $this->assertSame(64, strlen($fingerprint));
        $this->assertStringNotContainsString(str_replace('-', '', $code), $fingerprint);
        $this->assertSame($fingerprint, $this->code()->fingerprint());

        $this->code()->forget();
        $this->code()->current();

        $this->assertNotSame($fingerprint, $this->code()->fingerprint());
    }

    public function test_a_damaged_file_does_not_count_and_is_replaced_when_a_code_is_needed(): void
    {
        foreach (['', 'not a code', '7KQ2-M9XD-401W-HC3', '7KQ2-M9XD-401W-HC3FF', 'UUUU-UUUU-UUUU-UUUU', str_repeat('A', 300)] as $damaged) {
            file_put_contents($this->code()->path(), $damaged);

            $this->assertNull($this->code()->read(), $damaged);
            $this->assertFalse($this->code()->matches($damaged));

            $this->assertMatchesRegularExpression(self::SHAPE, $this->code()->current());
        }
    }

    public function test_the_code_file_is_private_to_its_owner_where_the_platform_supports_it(): void
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            $this->markTestSkipped('Windows does not have Unix file permissions, so mode 0600 cannot be checked here.');
        }

        $this->code()->current();

        $this->assertSame('0600', substr(sprintf('%o', fileperms($this->code()->path())), -4));
    }

    public function test_forgetting_without_a_code_does_nothing(): void
    {
        $this->code()->forget();

        $this->assertFileDoesNotExist($this->code()->path());
    }
}
