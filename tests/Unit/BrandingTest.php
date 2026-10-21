<?php

namespace Tests\Unit;

use Anvil\Platform\Branding;
use Anvil\Platform\StorageException;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\MakesImages;
use Tests\TestCase;

/**
 * branding.json and branding/logo.png: only the known fields, written atomically.
 */
class BrandingTest extends TestCase
{
    use MakesImages;

    private function branding(): Branding
    {
        return new Branding;
    }

    private function separator(): string
    {
        return DIRECTORY_SEPARATOR;
    }

    public function test_the_files_are_in_the_configured_data_folder(): void
    {
        $this->assertSame($this->dataDirectory().$this->separator().'branding.json', $this->branding()->path());
        $this->assertSame($this->dataDirectory().$this->separator().'branding'.$this->separator().'logo.png', $this->branding()->logoPath());
    }

    public function test_a_fresh_data_folder_has_no_branding(): void
    {
        $this->assertSame([], $this->branding()->read());
        $this->assertNull($this->branding()->accent());
        $this->assertFalse($this->branding()->hasLogo());
        $this->assertNull($this->branding()->logoContents());
        $this->assertNull($this->branding()->logoVersion());
        $this->assertNull($this->branding()->logoModified());
    }

    public function test_the_accent_is_saved_and_read_back(): void
    {
        $this->branding()->saveAccent('#c0392b');

        $this->assertSame('#c0392b', $this->branding()->accent());
        $this->assertSame(['accent' => '#c0392b'], $this->branding()->read());
    }

    public function test_the_accent_is_kept_in_lower_case(): void
    {
        $this->branding()->saveAccent('#C0392B');

        $this->assertSame('#c0392b', $this->branding()->accent());
    }

    public function test_the_file_holds_only_the_known_fields_as_readable_json(): void
    {
        $this->branding()->saveAccent('#c0392b');

        $text = (string) file_get_contents($this->branding()->path());

        $this->assertStringEndsWith("\n", $text);
        $this->assertSame(['accent' => '#c0392b'], json_decode($text, true, 4, JSON_THROW_ON_ERROR));
    }

    public function test_fields_the_class_does_not_know_are_ignored_when_reading(): void
    {
        file_put_contents($this->branding()->path(), json_encode([
            'accent' => '#112233',
            'password' => 'not-a-branding-field',
            'logo' => ['path' => '../../../etc/passwd'],
        ]));

        $this->assertSame(['accent' => '#112233'], $this->branding()->read());
    }

    public function test_fields_the_class_does_not_know_are_dropped_when_writing(): void
    {
        file_put_contents($this->branding()->path(), json_encode(['accent' => '#112233', 'password' => 'not-a-branding-field']));

        $this->branding()->saveAccent('#445566');

        $this->assertSame(['accent' => '#445566'], json_decode((string) file_get_contents($this->branding()->path()), true));
        $this->assertStringNotContainsString('not-a-branding-field', (string) file_get_contents($this->branding()->path()));
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function refusedAccents(): array
    {
        return [
            'a name' => ['red'],
            'three digits' => ['#abc'],
            'no hash' => ['c0392b'],
            'too long' => ['#c0392b0'],
            'not hex' => ['#gggggg'],
            'empty' => [''],
            'a css function' => ['rgb(0,0,0)'],
            'a way out of the stylesheet' => ['#fff;}body{display:none'],
            'a trailing new line' => ["#c0392b\n"],
        ];
    }

    #[DataProvider('refusedAccents')]
    public function test_an_accent_that_is_not_a_six_digit_hex_color_is_refused_and_nothing_is_written(string $accent): void
    {
        try {
            $this->branding()->saveAccent($accent);
            $this->fail('The accent should have been refused.');
        } catch (InvalidArgumentException) {
            // Expected.
        }

        $this->assertFileDoesNotExist($this->branding()->path());
    }

    public function test_a_refused_accent_leaves_the_earlier_one_alone(): void
    {
        $this->branding()->saveAccent('#c0392b');

        try {
            $this->branding()->saveAccent('red');
        } catch (InvalidArgumentException) {
        }

        $this->assertSame('#c0392b', $this->branding()->accent());
    }

    public function test_saving_nothing_goes_back_to_the_default_and_leaves_no_empty_file(): void
    {
        $this->branding()->saveAccent('#c0392b');
        $this->branding()->saveAccent(null);

        $this->assertNull($this->branding()->accent());
        $this->assertFileDoesNotExist($this->branding()->path());
    }

    public function test_saving_nothing_when_nothing_is_saved_is_fine(): void
    {
        $this->branding()->saveAccent(null);

        $this->assertFileDoesNotExist($this->branding()->path());
    }

    public function test_a_damaged_file_reads_as_nothing_saved(): void
    {
        foreach (['{ not json', '"just text"', '[]', '', '{"accent": 5}', '{"accent": "#12"}', '{"accent": ["#112233"]}'] as $text) {
            file_put_contents($this->branding()->path(), $text);

            $this->assertSame([], $this->branding()->read(), $text);
        }
    }

    public function test_a_file_far_larger_than_a_branding_file_is_not_read(): void
    {
        file_put_contents($this->branding()->path(), json_encode(['accent' => '#112233', 'padding' => str_repeat('x', 10000)]));

        $this->assertSame([], $this->branding()->read());
    }

    public function test_a_second_save_replaces_the_whole_file_and_leaves_no_temporary_file(): void
    {
        $this->branding()->saveAccent('#c0392b');
        $this->branding()->saveAccent('#2b6644');

        $this->assertSame('#2b6644', $this->branding()->accent());
        $this->assertSame([], glob($this->dataDirectory().DIRECTORY_SEPARATOR.'.*.tmp') ?: []);
        $this->assertSame(['branding.json', 'install.json'], array_values(array_diff(scandir($this->dataDirectory()) ?: [], ['.', '..'])));
    }

    public function test_the_data_folder_is_created_when_it_is_missing(): void
    {
        config(['anvil.data_dir' => $this->dataDirectory().$this->separator().'made'.$this->separator().'here']);

        $this->branding()->saveAccent('#c0392b');

        $this->assertFileExists($this->dataDirectory().$this->separator().'made'.$this->separator().'here'.$this->separator().'branding.json');
    }

    public function test_the_branding_file_is_private_to_its_owner_where_the_platform_supports_it(): void
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            $this->markTestSkipped('Windows does not have Unix file permissions, so mode 0600 cannot be checked here.');
        }

        $this->branding()->saveAccent('#c0392b');

        $this->assertSame('0600', substr(sprintf('%o', fileperms($this->branding()->path())), -4));
    }

    public function test_the_logo_file_and_its_folder_are_private_where_the_platform_supports_it(): void
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            $this->markTestSkipped('Windows does not have Unix file permissions, so modes 0600 and 0700 cannot be checked here.');
        }

        $this->branding()->saveLogo($this->pngImage());

        $this->assertSame('0600', substr(sprintf('%o', fileperms($this->branding()->logoPath())), -4));
        $this->assertSame('0700', substr(sprintf('%o', fileperms(dirname($this->branding()->logoPath()))), -4));
    }

    public function test_a_file_that_cannot_be_written_throws_a_plain_error_without_the_value(): void
    {
        $blocker = $this->dataDirectory().$this->separator().'a-file';
        file_put_contents($blocker, 'x');
        config(['anvil.data_dir' => $blocker.$this->separator().'data']);

        try {
            $this->branding()->saveAccent('#c0392b');
            $this->fail('The write should have failed.');
        } catch (StorageException $exception) {
            $this->assertStringNotContainsString('#c0392b', $exception->getMessage());
            $this->assertStringNotContainsString($blocker, $exception->getMessage());
        }
    }

    public function test_the_logo_is_stored_in_the_branding_folder_and_read_back(): void
    {
        $png = $this->pngImage();

        $this->branding()->saveLogo($png);

        $this->assertTrue($this->branding()->hasLogo());
        $this->assertSame($png, $this->branding()->logoContents());
        $this->assertSame($png, file_get_contents($this->dataDirectory().$this->separator().'branding'.$this->separator().'logo.png'));
        $this->assertEqualsWithDelta(time(), $this->branding()->logoModified(), 5);
    }

    public function test_the_logo_is_never_inside_the_public_folder(): void
    {
        $this->branding()->saveLogo($this->pngImage());

        $this->assertStringStartsNotWith(realpath(public_path()) ?: public_path(), (string) realpath($this->branding()->logoPath()));
        $this->assertFileDoesNotExist(public_path('branding'.$this->separator().'logo.png'));
    }

    public function test_the_logo_version_is_a_short_fingerprint_that_changes_with_the_logo(): void
    {
        $this->branding()->saveLogo($this->pngImage(64, 32));
        $first = $this->branding()->logoVersion();

        $this->branding()->saveLogo($this->pngImage(64, 32, transparent: true));
        $second = $this->branding()->logoVersion();

        $this->assertMatchesRegularExpression('/^[0-9a-f]{12}$/', (string) $first);
        $this->assertNotSame($first, $second);
        $this->assertSame($second, Branding::versionOf((string) $this->branding()->logoContents()));
    }

    public function test_only_a_png_can_be_stored_as_the_logo(): void
    {
        foreach ([$this->jpegImage(), '<svg xmlns="http://www.w3.org/2000/svg"></svg>', 'text', ''] as $notPng) {
            try {
                $this->branding()->saveLogo($notPng);
                $this->fail('A file that is not a PNG should have been refused.');
            } catch (InvalidArgumentException) {
                // Expected.
            }
        }

        $this->assertFalse($this->branding()->hasLogo());
        $this->assertFileDoesNotExist($this->branding()->logoPath());
    }

    public function test_a_file_in_the_logo_place_that_is_not_a_png_is_not_a_logo(): void
    {
        mkdir(dirname($this->branding()->logoPath()), 0700, true);

        foreach ([$this->jpegImage(), '<svg xmlns="http://www.w3.org/2000/svg"></svg>', 'x'] as $other) {
            file_put_contents($this->branding()->logoPath(), $other);

            $this->assertFalse($this->branding()->hasLogo());
            $this->assertNull($this->branding()->logoContents());
            $this->assertNull($this->branding()->logoVersion());
        }
    }

    public function test_a_logo_far_larger_than_a_stored_logo_can_be_is_not_a_logo(): void
    {
        mkdir(dirname($this->branding()->logoPath()), 0700, true);
        file_put_contents($this->branding()->logoPath(), $this->pngImage().str_repeat("\0", 9 * 1024 * 1024));

        $this->assertFalse($this->branding()->hasLogo());
    }

    public function test_replacing_the_logo_leaves_no_temporary_file(): void
    {
        $this->branding()->saveLogo($this->pngImage(10, 10));
        $this->branding()->saveLogo($this->pngImage(20, 20));

        $this->assertSame(['logo.png'], array_values(array_diff(scandir(dirname($this->branding()->logoPath())) ?: [], ['.', '..'])));
    }

    public function test_removing_the_logo_deletes_the_file_and_the_logo_is_gone(): void
    {
        $this->branding()->saveLogo($this->pngImage());

        $this->branding()->removeLogo();

        $this->assertFalse($this->branding()->hasLogo());
        $this->assertFileDoesNotExist($this->branding()->logoPath());
    }

    public function test_removing_a_logo_that_is_not_there_is_fine(): void
    {
        $this->branding()->removeLogo();

        $this->assertFalse($this->branding()->hasLogo());
    }

    public function test_the_logo_and_the_accent_are_independent(): void
    {
        $this->branding()->saveAccent('#c0392b');
        $this->branding()->saveLogo($this->pngImage());

        $this->branding()->removeLogo();
        $this->assertSame('#c0392b', $this->branding()->accent());

        $this->branding()->saveLogo($this->pngImage());
        $this->branding()->saveAccent(null);
        $this->assertTrue($this->branding()->hasLogo());
    }
}
