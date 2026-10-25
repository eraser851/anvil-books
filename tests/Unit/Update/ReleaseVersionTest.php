<?php

namespace Tests\Unit\Update;

use Anvil\Core\ReleaseFile;
use Anvil\Platform\Update\ReleaseVersion;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Version numbers: what counts as one, and their order, which the updater uses to
 * refuse a downgrade or the same version. The order is Semantic Versioning's.
 */
class ReleaseVersionTest extends TestCase
{
    /** @return array<string, array{string}> */
    public static function versions(): array
    {
        return [
            'a release' => ['0.3.0'],
            'a big one' => ['10.20.30'],
            'a pre-release' => ['0.3.1-beta.2'],
            'a trial label' => ['0.3.0-trial.1'],
            'a hyphen in a label' => ['1.0.0-x-y-z.1'],
            'build details' => ['1.0.0-rc.1+build.7'],
            'build details alone' => ['1.0.0+20261023'],
        ];
    }

    /** @return array<string, array{string}> */
    public static function notVersions(): array
    {
        return [
            'a leading v' => ['v0.3.0'],
            'two parts' => ['0.3'],
            'a leading zero' => ['01.2.3'],
            'a leading zero in a number label' => ['1.0.0-01'],
            'an empty label part' => ['1.0.0-alpha..1'],
            'an empty label' => ['1.0.0-'],
            'the trial label of the desktop trial' => ['trial-abc1234'],
            'spaces' => [' 0.3.0'],
            'a line break after it' => ["0.3.0\n"],
            'nothing' => [''],
            'far too long' => ['1.0.0-'.str_repeat('a', 80)],
        ];
    }

    #[DataProvider('versions')]
    public function test_a_version_is_read(string $text): void
    {
        $this->assertNotNull(ReleaseVersion::parse($text));
        $this->assertTrue(ReleaseVersion::isValid($text));
    }

    #[DataProvider('notVersions')]
    public function test_text_that_is_not_a_version_is_refused(string $text): void
    {
        $this->assertNull(ReleaseVersion::parse($text));
    }

    public function test_the_order_is_semantic_versionings(): void
    {
        // The example from the specification, plus numbers that would sort wrongly as text.
        $ordered = ['0.9.9', '1.0.0-alpha', '1.0.0-alpha.1', '1.0.0-alpha.beta', '1.0.0-beta', '1.0.0-beta.2', '1.0.0-beta.11', '1.0.0-rc.1', '1.0.0', '1.0.1', '1.2.0', '1.10.0', '2.0.0'];

        for ($i = 0; $i < count($ordered) - 1; $i++) {
            $lower = ReleaseVersion::parse($ordered[$i]);
            $higher = ReleaseVersion::parse($ordered[$i + 1]);

            $this->assertTrue($higher->isNewerThan($lower), $ordered[$i + 1].' should be newer than '.$ordered[$i]);
            $this->assertFalse($lower->isNewerThan($higher), $ordered[$i].' should not be newer than '.$ordered[$i + 1]);
            $this->assertLessThan(0, $lower->compare($higher));
        }
    }

    public function test_trial_labels_count_up(): void
    {
        $this->assertTrue(ReleaseVersion::parse('0.3.0-trial.2')->isNewerThan(ReleaseVersion::parse('0.3.0-trial.1')));
        $this->assertTrue(ReleaseVersion::parse('0.3.0-trial.10')->isNewerThan(ReleaseVersion::parse('0.3.0-trial.9')));
        $this->assertTrue(ReleaseVersion::parse('0.3.0')->isNewerThan(ReleaseVersion::parse('0.3.0-trial.10')));
    }

    public function test_build_details_do_not_change_the_order(): void
    {
        $this->assertSame(0, ReleaseVersion::parse('1.0.0+a')->compare(ReleaseVersion::parse('1.0.0+b')));
        $this->assertSame(0, ReleaseVersion::parse('1.0.0')->compare(ReleaseVersion::parse('1.0.0')));
        $this->assertFalse(ReleaseVersion::parse('1.0.0+b')->isNewerThan(ReleaseVersion::parse('1.0.0')));
    }

    public function test_the_parts_are_kept(): void
    {
        $version = ReleaseVersion::parse('1.20.3-rc.1');

        $this->assertSame([1, 20, 3], [$version->major, $version->minor, $version->patch]);
        $this->assertSame(['rc', '1'], $version->preRelease);
        $this->assertTrue($version->isPreRelease());
        $this->assertFalse(ReleaseVersion::parse('1.20.3')->isPreRelease());
    }

    public function test_release_json_is_read_strictly(): void
    {
        $folder = sys_get_temp_dir().DIRECTORY_SEPARATOR.'anvil-release-'.bin2hex(random_bytes(4));
        mkdir($folder);
        $file = $folder.DIRECTORY_SEPARATOR.'RELEASE.json';

        try {
            $this->assertNull(ReleaseFile::version($file), 'no file');

            file_put_contents($file, '{ "version": " 0.3.0 " }');
            $this->assertSame('0.3.0', ReleaseFile::version($file));

            file_put_contents($file, '{ "version": 3 }');
            $this->assertNull(ReleaseFile::version($file), 'not text');

            file_put_contents($file, 'not json');
            $this->assertNull(ReleaseFile::version($file));

            file_put_contents($file, '{ "version": "'.str_repeat('1', 5000).'" }');
            $this->assertNull(ReleaseFile::version($file), 'too big');
        } finally {
            @unlink($file);
            @rmdir($folder);
        }
    }
}
