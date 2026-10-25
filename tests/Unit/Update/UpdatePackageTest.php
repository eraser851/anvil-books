<?php

namespace Tests\Unit\Update;

use Anvil\Platform\Update\PackageBuilder;
use Anvil\Platform\Update\TrustedKeys;
use Anvil\Platform\Update\UpdateException;
use Anvil\Platform\Update\UpdateFormat;
use Anvil\Platform\Update\UpdatePackage;
use Anvil\Platform\Update\UpdateSignature;
use Tests\Support\MakesUpdates;
use Tests\TestCase;
use ZipArchive;

/**
 * The package itself: building one the way the package build does, opening it,
 * and each way a package can be wrong. Every refusal happens before anything is
 * unpacked, except a file whose bytes differ from the signed list, which is found
 * while unpacking and removes everything unpacked so far.
 */
class UpdatePackageTest extends TestCase
{
    use MakesUpdates;

    private function trusted(): array
    {
        return app(TrustedKeys::class)->all();
    }

    private function open(string $package): UpdatePackage
    {
        return UpdatePackage::open($package, $this->trusted());
    }

    private function assertRefused(string $package, string $expected): void
    {
        try {
            $this->open($package)->close();
            $this->fail('The package was accepted; expected: '.$expected);
        } catch (UpdateException $exception) {
            $this->assertStringContainsString($expected, $exception->getMessage());
        }
    }

    private function target(): string
    {
        return $this->updateWork().DIRECTORY_SEPARATOR.'unpacked';
    }

    public function test_a_package_is_opened_and_unpacked_exactly(): void
    {
        $package = $this->makePackage('0.3.1');
        $opened = $this->open($package);

        $this->assertSame('0.3.1', $opened->manifest->version);
        $this->assertSame(UpdateSignature::keyId((string) UpdateSignature::decodePublic(UpdateSignature::publicKeyFor($this->signingKey()))), $opened->keyId);

        $opened->extractTo($this->target());
        $opened->close();

        $tree = $this->treeOf($this->target());

        // Every listed file with its signed checksum, and the manifest and signature beside them. Nothing else.
        $expected = [];

        foreach ($opened->manifest->files as $file) {
            $expected[$file['path']] = $file['sha256'];
        }

        $this->assertSame([UpdateFormat::MANIFEST, UpdateFormat::SIGNATURE], array_values(array_diff(array_keys($tree), array_keys($expected))));
        $this->assertSame($expected, array_intersect_key($tree, $expected));
        $this->assertSame($opened->manifestBytes, file_get_contents($this->target().DIRECTORY_SEPARATOR.UpdateFormat::MANIFEST));
        $this->assertSame('{"version":"0.3.1"}'."\n", file_get_contents($this->target().DIRECTORY_SEPARATOR.'app'.DIRECTORY_SEPARATOR.'RELEASE.json'));
    }

    public function test_programs_are_made_runnable_on_linux(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('Windows has no file modes.');
        }

        $opened = $this->open($this->makePackage('0.3.1'));
        $opened->extractTo($this->target());
        $opened->close();

        $this->assertSame('755', decoct(fileperms($this->target().'/anvil-books-run') & 0777));
        $this->assertSame('644', decoct(fileperms($this->target().'/Caddyfile') & 0777));
    }

    public function test_the_zip_records_unix_modes_for_a_person_who_unpacks_it_by_hand(): void
    {
        $zip = new ZipArchive;
        $zip->open($this->makePackage('0.3.1'));
        $opsys = 0;
        $attributes = 0;

        $zip->getExternalAttributesName('anvil-books/anvil-books-run', $opsys, $attributes);
        $this->assertSame(ZipArchive::OPSYS_UNIX, $opsys);
        $this->assertSame(0100755, $attributes >> 16);

        $zip->getExternalAttributesName('anvil-books/Caddyfile', $opsys, $attributes);
        $this->assertSame(0100644, $attributes >> 16);
        $zip->close();
    }

    public function test_the_same_folder_gives_the_same_package_byte_for_byte(): void
    {
        $folder = $this->updateWork().DIRECTORY_SEPARATOR.'same';
        mkdir($folder.DIRECTORY_SEPARATOR.'app', 0755, true);
        file_put_contents($folder.DIRECTORY_SEPARATOR.'app'.DIRECTORY_SEPARATOR.'x.txt', 'x');
        file_put_contents($folder.DIRECTORY_SEPARATOR.'Caddyfile', 'c');

        $manifest = PackageBuilder::manifestFor($folder, '0.3.1', 'linux', 'x86_64', [], '2026-10-23T12:00:00Z');
        PackageBuilder::write($folder, $one = $this->updateWork().DIRECTORY_SEPARATOR.'one.zip', $manifest, $this->signingKey());
        PackageBuilder::write($folder, $two = $this->updateWork().DIRECTORY_SEPARATOR.'two.zip', $manifest, $this->signingKey());

        $this->assertSame(hash_file('sha256', $one), hash_file('sha256', $two));
    }

    public function test_a_file_that_is_not_a_zip_is_refused(): void
    {
        $file = $this->updateWork().DIRECTORY_SEPARATOR.'not.zip';
        file_put_contents($file, 'this is not a zip file at all');

        $this->assertRefused($file, 'not a ZIP file');
        $this->assertRefused($this->updateWork().DIRECTORY_SEPARATOR.'missing.zip', 'cannot be found');
    }

    public function test_a_zip_with_no_signed_list_is_refused(): void
    {
        $package = $this->alteredPackage($this->makePackage('0.3.1'), 'anvil-books/anvil-update.sig', null);

        $this->assertRefused($package, 'no signed list of files');
    }

    public function test_an_unsigned_or_wrongly_signed_package_is_refused(): void
    {
        $this->assertRefused($this->makePackage('0.3.1', ['key' => null, 'signature' => 'nothing']), 'not in the form');
        $this->assertRefused($this->makePackage('0.3.1', ['key' => UpdateSignature::generate()['secret']]), 'does not trust');
    }

    public function test_a_changed_manifest_is_refused_by_the_signature(): void
    {
        $package = $this->makePackage('0.3.1');
        $zip = new ZipArchive;
        $zip->open($package);
        $manifest = (string) $zip->getFromName('anvil-books/anvil-update.json');
        $zip->close();

        // Raise the version in the list: the signature no longer matches.
        $changed = $this->alteredPackage($package, 'anvil-books/anvil-update.json', str_replace('"0.3.1"', '"9.9.9"', $manifest));

        $this->assertRefused($changed, 'does not match its contents');
    }

    public function test_a_file_the_list_does_not_name_is_refused(): void
    {
        $package = $this->alteredPackage($this->makePackage('0.3.1'), 'anvil-books/app/evil.php', '<?php // not signed');

        $this->assertRefused($package, 'which its signed list does not name');
    }

    public function test_a_file_the_list_names_but_the_zip_lacks_is_refused(): void
    {
        $package = $this->alteredPackage($this->makePackage('0.3.1'), 'anvil-books/app/artisan.php', null);

        $this->assertRefused($package, 'which is not in the package');
    }

    public function test_a_file_of_another_size_is_refused_before_anything_is_unpacked(): void
    {
        $package = $this->alteredPackage($this->makePackage('0.3.1'), 'anvil-books/Caddyfile', "# a different, longer server file\n");

        $this->assertRefused($package, 'not the size its list says');
    }

    public function test_a_file_with_the_same_size_but_other_bytes_is_refused_and_nothing_is_left_unpacked(): void
    {
        $original = "# server settings\n";
        $package = $this->alteredPackage($this->makePackage('0.3.1'), 'anvil-books/Caddyfile', strtoupper($original));

        $opened = $this->open($package);

        try {
            $opened->extractTo($this->target());
            $this->fail('A changed file was unpacked.');
        } catch (UpdateException $exception) {
            $this->assertStringContainsString('"Caddyfile" in the package does not match its signed checksum', $exception->getMessage());
        } finally {
            $opened->close();
        }

        $this->assertDirectoryDoesNotExist($this->target());
    }

    public function test_a_small_file_is_read_against_its_checksum(): void
    {
        $opened = $this->open($this->makePackage('0.3.1'));
        $this->assertSame('{"version":"0.3.1"}'."\n", $opened->readListed('app/RELEASE.json'));
        $opened->close();

        $tampered = $this->open($this->alteredPackage($this->makePackage('0.3.1'), 'anvil-books/app/RELEASE.json', '{"version":"0.9.1"}'."\n"));

        try {
            $this->expectException(UpdateException::class);
            $this->expectExceptionMessage('does not match its signed checksum');
            $tampered->readListed('app/RELEASE.json');
        } finally {
            $tampered->close();
        }
    }

    /** @return array<string, array{string, string}> */
    public static function badEntries(): array
    {
        return [
            'outside the top folder' => ['elsewhere.txt', 'not inside its "anvil-books" folder'],
            'a path that climbs out' => ['anvil-books/../evil.txt', 'not acceptable'],
            'a backslash' => ['anvil-books/app\\evil.txt', 'not acceptable'],
            'a reserved device name' => ['anvil-books/app/aux.php', 'not acceptable'],
            'the same name in other letter case' => ['anvil-books/CADDYFILE', 'twice'],
        ];
    }

    /** One package, built once, with each forbidden entry added to a copy of it. */
    public function test_entries_with_names_the_format_forbids_are_refused(): void
    {
        $package = $this->makePackage('0.3.1');

        foreach (self::badEntries() as [$entry, $expected]) {
            $this->assertRefused($this->alteredPackage($package, $entry, 'x'), $expected);
        }
    }

    public function test_a_link_inside_the_zip_is_refused(): void
    {
        $package = $this->alteredPackage($this->makePackage('0.3.1'), 'anvil-books/app/link', '/etc/passwd');
        $zip = new ZipArchive;
        $zip->open($package);
        $zip->setExternalAttributesName('anvil-books/app/link', ZipArchive::OPSYS_UNIX, (0120777) << 16);
        $zip->close();

        $this->assertRefused($package, 'holds a link');
    }

    public function test_a_folder_entry_the_list_does_not_account_for_is_refused(): void
    {
        $package = $this->makePackage('0.3.1');
        $zip = new ZipArchive;
        $zip->open($package);
        $zip->addEmptyDir('anvil-books/surprise');
        $zip->close();

        $this->assertRefused($package, 'folder "surprise"');

        // A folder entry above a listed file is fine.
        $fine = $this->makePackage('0.3.2');
        $zip->open($fine);
        $zip->addEmptyDir('anvil-books/app/public');
        $zip->close();

        $this->open($fine)->close();
        $this->addToAssertionCount(1);
    }

    public function test_unpacking_into_a_folder_that_exists_is_refused(): void
    {
        mkdir($this->target());
        $opened = $this->open($this->makePackage('0.3.1'));

        try {
            $this->expectException(UpdateException::class);
            $this->expectExceptionMessage('already there');
            $opened->extractTo($this->target());
        } finally {
            $opened->close();
        }
    }

    public function test_the_builder_refuses_a_folder_that_already_holds_a_manifest(): void
    {
        $folder = $this->updateWork().DIRECTORY_SEPARATOR.'has-manifest';
        mkdir($folder);
        file_put_contents($folder.DIRECTORY_SEPARATOR.'anvil-update.json', '{}');

        $this->expectException(UpdateException::class);
        $this->expectExceptionMessage('already holds');

        PackageBuilder::manifestFor($folder, '0.3.1', 'linux', 'x86_64');
    }

    public function test_the_builder_refuses_a_link(): void
    {
        $folder = $this->updateWork().DIRECTORY_SEPARATOR.'has-link';
        mkdir($folder);
        file_put_contents($folder.DIRECTORY_SEPARATOR.'real.txt', 'x');

        if (! @symlink($folder.DIRECTORY_SEPARATOR.'real.txt', $folder.DIRECTORY_SEPARATOR.'link.txt')) {
            $this->markTestSkipped('This computer does not let the tests make a link.');
        }

        $this->expectException(UpdateException::class);
        $this->expectExceptionMessage('is a link');

        PackageBuilder::manifestFor($folder, '0.3.1', 'linux', 'x86_64');
    }

    public function test_the_builder_refuses_a_version_that_is_not_one(): void
    {
        $this->expectException(UpdateException::class);
        $this->expectExceptionMessage('is not a version number');

        PackageBuilder::manifestFor($this->updateWork(), 'trial-abc', 'linux', 'x86_64');
    }
}
