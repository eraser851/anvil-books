<?php

namespace Tests\Feature\Release;

use Anvil\Platform\Update\TrustedKeys;
use Anvil\Platform\Update\UpdateException;
use Anvil\Platform\Update\UpdatePackage;
use Anvil\Platform\Update\UpdateSignature;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\Process;
use Tests\Support\MakesUpdates;
use Tests\TestCase;

/**
 * scripts/sign-release.php, the maintainer's offline signing of a release (plan
 * decision P7). Each test builds a small release folder the way the release
 * workflow leaves it (update packages signed with a CI key, SHA256SUMS, other
 * files, the CI key's public half), with throwaway keys only, and runs the script
 * as a separate PHP process, as the maintainer does.
 */
class SignReleaseScriptTest extends TestCase
{
    use MakesUpdates;

    /** @var array{secret: string, public: string} */
    private array $releaseKey;

    private string $release;

    private string $secretFile;

    protected function setUp(): void
    {
        parent::setUp();

        $this->releaseKey = UpdateSignature::generate();
        $this->secretFile = $this->updateWork().DIRECTORY_SEPARATOR.'release-signing.key';
        file_put_contents($this->secretFile, $this->releaseKey['secret']."\n");
        $this->release = $this->updateWork().DIRECTORY_SEPARATOR.'release';
        mkdir($this->release);
    }

    /** @param  list<string>  $arguments */
    private function script(array $arguments): ProcessResult
    {
        return Process::path(base_path())->timeout(120)->run([PHP_BINARY, 'scripts/sign-release.php', ...$arguments]);
    }

    /** A release folder: two update packages that trust the given keys, signed with the CI key, and two other files. */
    private function makeRelease(?string $trusted = null, ?string $key = null): void
    {
        $trusted ??= "# The release's keys.\n".$this->releaseKey['public']." release\n";

        foreach (['linux', 'windows'] as $platform) {
            $package = $this->makePackage('0.4.0-preview.1', [
                'platform' => $platform,
                'extra' => ['app/resources/update/trusted-keys.txt' => $trusted],
                'key' => $key ?? $this->signingKey(),
            ]);
            rename($package, $this->release.DIRECTORY_SEPARATOR.basename($package));
        }

        file_put_contents($this->release.'/anvil-books-0.4.0-preview.1-linux-x86_64.tar.gz', "tarball stand-in\n");
        file_put_contents($this->release.'/anvil-books-0.4.0-preview.1-sbom.cdx.json', "{}\n");
        file_put_contents($this->release.'/ci-public-key.txt', UpdateSignature::publicKeyFor($this->signingKey())."\n");
        $this->writeSums();
    }

    private function writeSums(): void
    {
        $lines = '';

        foreach (['anvil-books-0.4.0-preview.1-linux-x86_64.tar.gz', 'anvil-books-0.4.0-preview.1-linux-x86_64.zip', 'anvil-books-0.4.0-preview.1-sbom.cdx.json', 'anvil-books-0.4.0-preview.1-windows-x86_64.zip'] as $name) {
            $lines .= hash_file('sha256', $this->release.'/'.$name).'  '.$name."\n";
        }

        file_put_contents($this->release.'/SHA256SUMS', $lines);
    }

    /** @return array<string, string> every file in the release folder => its SHA-256 */
    private function releaseFiles(): array
    {
        return $this->treeOf($this->release);
    }

    /** @return array<string, string> the one key of a public key text, as the updater takes trusted keys */
    private function trustedOnly(string $publicText): array
    {
        $public = (string) UpdateSignature::decodePublic($publicText);

        return [UpdateSignature::keyId($public) => $public];
    }

    private function opensWith(string $package, string $publicText): bool
    {
        try {
            UpdatePackage::open($package, $this->trustedOnly($publicText))->close();

            return true;
        } catch (UpdateException) {
            return false;
        }
    }

    public function test_it_signs_the_packages_and_the_checksums_with_the_release_key(): void
    {
        $this->makeRelease();
        $zip = $this->release.'/anvil-books-0.4.0-preview.1-linux-x86_64.zip';
        $before = UpdatePackage::open($zip, $this->trustedOnly(UpdateSignature::publicKeyFor($this->signingKey())));
        $bytesBefore = $before->manifestBytes;
        $before->close();
        $tarball = hash_file('sha256', $this->release.'/anvil-books-0.4.0-preview.1-linux-x86_64.tar.gz');

        $result = $this->script(['sign', $this->release, $this->secretFile]);

        $this->assertSame(0, $result->exitCode(), $result->output().$result->errorOutput());
        $this->assertStringNotContainsString(substr($this->releaseKey['secret'], 30, 40), $result->output().$result->errorOutput());

        foreach (['linux', 'windows'] as $platform) {
            $package = $this->release.'/anvil-books-0.4.0-preview.1-'.$platform.'-x86_64.zip';
            $this->assertTrue($this->opensWith($package, $this->releaseKey['public']), $platform.' opens with the release key');
            $this->assertFalse($this->opensWith($package, UpdateSignature::publicKeyFor($this->signingKey())), $platform.' no longer opens with the CI key');
        }

        $after = UpdatePackage::open($zip, $this->trustedOnly($this->releaseKey['public']));
        $this->assertSame($bytesBefore, $after->manifestBytes, 'the manifest is the same, byte for byte');
        $after->close();

        $this->assertSame($tarball, hash_file('sha256', $this->release.'/anvil-books-0.4.0-preview.1-linux-x86_64.tar.gz'));
        $this->assertFileExists($this->release.'/SHA256SUMS.sig');
        $this->assertStringStartsWith('anvil-release-signature:1:', (string) file_get_contents($this->release.'/SHA256SUMS.sig'));
        $this->assertSame($this->releaseKey['public'].' release key', trim((string) file_get_contents($this->release.'/release-public-key.txt')));

        foreach (file($this->release.'/SHA256SUMS', FILE_IGNORE_NEW_LINES) as $line) {
            [$sum, $name] = explode('  ', $line, 2);
            $this->assertSame($sum, hash_file('sha256', $this->release.'/'.$name), $name.' matches SHA256SUMS');
        }

        $verified = $this->script(['verify', $this->release, 'release-public-key.txt']);
        $this->assertSame(0, $verified->exitCode(), $verified->output().$verified->errorOutput());
        $this->assertStringContainsString('PASS: SHA256SUMS is signed with key', $verified->output());
    }

    public function test_it_refuses_packages_that_do_not_trust_the_release_key_and_changes_nothing(): void
    {
        $this->makeRelease(trusted: UpdateSignature::publicKeyFor($this->signingKey())."\n");
        $before = $this->releaseFiles();

        $result = $this->script(['sign', $this->release, $this->secretFile]);

        $this->assertSame(1, $result->exitCode());
        $this->assertStringContainsString('not the key you are signing with', $result->errorOutput());
        $this->assertSame($before, $this->releaseFiles());
    }

    public function test_it_prints_every_key_a_package_trusts(): void
    {
        $this->makeRelease();

        $result = $this->script(['sign', $this->release, $this->secretFile]);

        $this->assertSame(0, $result->exitCode(), $result->output().$result->errorOutput());
        $id = array_key_first($this->trustedOnly($this->releaseKey['public']));
        $this->assertSame(2, substr_count($result->output(), 'KEY: '.$id.' '.$this->releaseKey['public'].' (release)'), 'the list of each package is printed');
        $this->assertStringContainsString('anvil-books-0.4.0-preview.1-linux-x86_64.zip trusts 1 key:', $result->output());
    }

    public function test_it_refuses_a_package_that_trusts_a_key_nobody_named_and_changes_nothing(): void
    {
        // The release key is there, and so is one more: a key slipped into the build.
        $extra = UpdateSignature::generate()['public'];
        $this->makeRelease(trusted: $this->releaseKey['public']." release\n".$extra." slipped-in\n");
        $before = $this->releaseFiles();

        $result = $this->script(['sign', $this->release, $this->secretFile]);

        $this->assertSame(1, $result->exitCode(), $result->output().$result->errorOutput());

        $extraId = array_key_first($this->trustedOnly($extra));
        $releaseId = array_key_first($this->trustedOnly($this->releaseKey['public']));

        // Both keys are shown, the unexpected one is named, and nothing was signed.
        $this->assertStringContainsString('KEY: '.$releaseId.' ', $result->output());
        $this->assertStringContainsString('KEY: '.$extraId.' '.$extra.' (slipped-in)', $result->output());
        $this->assertStringContainsString('REFUSED:', $result->errorOutput());
        $this->assertStringContainsString('trusts a key that was not expected ('.$extraId.')', $result->errorOutput());
        $this->assertSame($before, $this->releaseFiles());
        $this->assertFileDoesNotExist($this->release.'/SHA256SUMS.sig');
    }

    public function test_a_second_key_is_accepted_only_when_it_is_named_with_also_trust(): void
    {
        $backup = UpdateSignature::generate()['public'];
        $backupFile = $this->updateWork().DIRECTORY_SEPARATOR.'backup-public.txt';
        file_put_contents($backupFile, $backup." backup key\n");
        $this->makeRelease(trusted: $this->releaseKey['public']." release\n".$backup." backup\n");

        $result = $this->script(['sign', $this->release, $this->secretFile, '--also-trust', $backupFile]);

        $this->assertSame(0, $result->exitCode(), $result->output().$result->errorOutput());
        $this->assertStringContainsString('trusts 2 keys:', $result->output());
        $this->assertStringContainsString('exactly the expected keys', $result->output());
    }

    public function test_it_refuses_a_package_that_lacks_a_key_named_with_also_trust(): void
    {
        $backupFile = $this->updateWork().DIRECTORY_SEPARATOR.'backup-public.txt';
        file_put_contents($backupFile, UpdateSignature::generate()['public']." backup key\n");
        $this->makeRelease();
        $before = $this->releaseFiles();

        $result = $this->script(['sign', $this->release, $this->secretFile, '--also-trust', $backupFile]);

        $this->assertSame(1, $result->exitCode(), $result->output().$result->errorOutput());
        $this->assertStringContainsString('does not trust a key that was expected', $result->errorOutput());
        $this->assertSame($before, $this->releaseFiles());
    }

    public function test_a_trusted_list_with_a_line_that_is_not_a_key_is_refused(): void
    {
        $this->makeRelease(trusted: $this->releaseKey['public']." release\nnot-a-key\n");
        $before = $this->releaseFiles();

        $result = $this->script(['sign', $this->release, $this->secretFile]);

        $this->assertSame(1, $result->exitCode(), $result->output().$result->errorOutput());
        $this->assertStringContainsString('a line that is not a key', $result->errorOutput());
        $this->assertSame($before, $this->releaseFiles());
    }

    public function test_it_refuses_a_release_whose_files_do_not_match_their_checksums(): void
    {
        $this->makeRelease();
        file_put_contents($this->release.'/anvil-books-0.4.0-preview.1-sbom.cdx.json', "{\"changed\": true}\n");
        $before = $this->releaseFiles();

        $result = $this->script(['sign', $this->release, $this->secretFile]);

        $this->assertSame(1, $result->exitCode());
        $this->assertStringContainsString('does not match its line in SHA256SUMS', $result->errorOutput());
        $this->assertSame($before, $this->releaseFiles());
    }

    public function test_it_refuses_packages_signed_with_a_key_that_is_neither_the_ci_key_nor_the_release_key(): void
    {
        $this->makeRelease(key: UpdateSignature::generate()['secret']);
        $before = $this->releaseFiles();

        $result = $this->script(['sign', $this->release, $this->secretFile]);

        $this->assertSame(1, $result->exitCode());
        $this->assertStringContainsString('does not trust', $result->errorOutput());
        $this->assertSame($before, $this->releaseFiles());
    }

    public function test_verify_refuses_changed_checksums_and_another_key(): void
    {
        $this->makeRelease();
        $this->assertSame(0, $this->script(['sign', $this->release, $this->secretFile])->exitCode());

        $other = $this->updateWork().DIRECTORY_SEPARATOR.'other-public.txt';
        file_put_contents($other, UpdateSignature::generate()['public']."\n");
        $wrongKey = $this->script(['verify', $this->release, $other]);
        $this->assertSame(1, $wrongKey->exitCode());
        $this->assertStringContainsString('not with the key given', $wrongKey->errorOutput());

        file_put_contents($this->release.'/SHA256SUMS', str_replace('sbom', 'sbom-renamed', (string) file_get_contents($this->release.'/SHA256SUMS')));
        $changed = $this->script(['verify', $this->release, 'release-public-key.txt']);
        $this->assertSame(1, $changed->exitCode());
        $this->assertStringContainsString('does not match SHA256SUMS', $changed->errorOutput());
    }

    public function test_a_key_whose_id_is_only_digits_signs_and_verifies(): void
    {
        // About one key in 1,800 has an id with no letter in it. PHP keeps such an id as a number when it is an
        // array's key, and verify once refused its own signature for it ("signed with key N, not with the key
        // given (N)").
        do {
            $this->releaseKey = UpdateSignature::generate();
        } while (! is_int(array_key_first(TrustedKeys::parse($this->releaseKey['public']))));

        file_put_contents($this->secretFile, $this->releaseKey['secret']."\n");
        $this->makeRelease();

        $signed = $this->script(['sign', $this->release, $this->secretFile]);
        $this->assertSame(0, $signed->exitCode(), $signed->errorOutput());

        $verified = $this->script(['verify', $this->release, 'release-public-key.txt']);
        $this->assertSame(0, $verified->exitCode(), $verified->errorOutput());
        $this->assertStringContainsString('PASS: SHA256SUMS is signed with key', $verified->output());
    }
}
