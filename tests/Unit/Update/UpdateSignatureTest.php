<?php

namespace Tests\Unit\Update;

use Anvil\Platform\Update\TrustedKeys;
use Anvil\Platform\Update\UpdateException;
use Anvil\Platform\Update\UpdateSignature;
use PHPUnit\Framework\TestCase;

/**
 * The signature on a package's manifest, and the list of keys an install trusts.
 * Every key here is made for the test.
 */
class UpdateSignatureTest extends TestCase
{
    private const MANIFEST = "{\n    \"format\": \"anvil-update\"\n}\n";

    /** @return array<string, string> */
    private static function trust(string ...$publicTexts): array
    {
        return TrustedKeys::parse(implode("\n", $publicTexts));
    }

    public function test_a_signature_by_a_trusted_key_is_accepted_and_names_the_key(): void
    {
        $keys = UpdateSignature::generate();
        $signature = UpdateSignature::sign(self::MANIFEST, $keys['secret']);

        $id = UpdateSignature::verify(self::MANIFEST, $signature, self::trust($keys['public']));

        $this->assertMatchesRegularExpression('/^[0-9a-f]{16}$/', $id);
        $this->assertSame($id, UpdateSignature::keyId((string) UpdateSignature::decodePublic($keys['public'])));
        $this->assertStringStartsWith('anvil-update-signature:1:'.$id.':', $signature);
    }

    public function test_a_changed_manifest_is_refused(): void
    {
        $keys = UpdateSignature::generate();
        $signature = UpdateSignature::sign(self::MANIFEST, $keys['secret']);

        $this->expectException(UpdateException::class);
        $this->expectExceptionMessage('does not match its contents');

        UpdateSignature::verify(self::MANIFEST.' ', $signature, self::trust($keys['public']));
    }

    public function test_a_signature_by_a_key_that_is_not_trusted_is_refused_and_named(): void
    {
        $trusted = UpdateSignature::generate();
        $other = UpdateSignature::generate();
        $signature = UpdateSignature::sign(self::MANIFEST, $other['secret']);
        $otherId = UpdateSignature::keyId((string) UpdateSignature::decodePublic($other['public']));

        $this->expectException(UpdateException::class);
        $this->expectExceptionMessage('not trust (key '.$otherId.')');

        UpdateSignature::verify(self::MANIFEST, $signature, self::trust($trusted['public']));
    }

    public function test_a_signature_that_claims_a_trusted_key_id_but_was_made_by_another_key_is_refused(): void
    {
        $trusted = UpdateSignature::generate();
        $other = UpdateSignature::generate();
        $trustedId = UpdateSignature::keyId((string) UpdateSignature::decodePublic($trusted['public']));

        // The other key's signature, relabelled with the trusted key's id.
        $forged = preg_replace('/^(anvil-update-signature:1:)[0-9a-f]{16}:/', '${1}'.$trustedId.':', UpdateSignature::sign(self::MANIFEST, $other['secret']));

        $this->expectException(UpdateException::class);
        $this->expectExceptionMessage('does not match its contents');

        UpdateSignature::verify(self::MANIFEST, (string) $forged, self::trust($trusted['public']));
    }

    public function test_with_no_trusted_key_nothing_is_accepted(): void
    {
        $keys = UpdateSignature::generate();

        $this->expectException(UpdateException::class);
        $this->expectExceptionMessage('holds no key to check an update with');

        UpdateSignature::verify(self::MANIFEST, UpdateSignature::sign(self::MANIFEST, $keys['secret']), []);
    }

    public function test_a_malformed_signature_is_refused(): void
    {
        $keys = UpdateSignature::generate();
        $trusted = self::trust($keys['public']);
        $good = trim(UpdateSignature::sign(self::MANIFEST, $keys['secret']));

        foreach (['', 'nonsense', substr($good, 0, -4), str_replace('signature:1:', 'signature:2:', $good), $good.'AA'] as $bad) {
            try {
                UpdateSignature::verify(self::MANIFEST, $bad, $trusted);
                $this->fail('A malformed signature was accepted: '.$bad);
            } catch (UpdateException $exception) {
                $this->assertStringContainsString('signature', $exception->getMessage());
            }
        }
    }

    public function test_a_signature_of_the_bare_manifest_without_the_context_is_refused(): void
    {
        // Signed by the right key, but over the manifest alone: a signature made for something else never passes.
        $keys = UpdateSignature::generate();
        $public = (string) UpdateSignature::decodePublic($keys['public']);
        $secret = base64_decode(substr($keys['secret'], strlen(UpdateSignature::SECRET_PREFIX)), true);
        $bare = UpdateSignature::SIGNATURE_PREFIX.UpdateSignature::keyId($public).':'.base64_encode(sodium_crypto_sign_detached(self::MANIFEST, $secret));

        $this->expectException(UpdateException::class);

        UpdateSignature::verify(self::MANIFEST, $bare, self::trust($keys['public']));
    }

    public function test_the_public_key_can_be_worked_out_from_the_secret_one(): void
    {
        $keys = UpdateSignature::generate();

        $this->assertSame($keys['public'], UpdateSignature::publicKeyFor($keys['secret']));
    }

    public function test_a_secret_key_in_another_form_is_refused(): void
    {
        $this->expectException(UpdateException::class);

        UpdateSignature::sign(self::MANIFEST, 'anvil-update-secret-key:1:'.base64_encode('short'));
    }

    public function test_the_trusted_list_reads_keys_labels_and_comments(): void
    {
        $one = UpdateSignature::generate();
        $two = UpdateSignature::generate();

        $keys = TrustedKeys::parse("# the project's keys\r\n\r\n".$one['public']." release key 2026\n  ".$two['public']."\n");

        $this->assertCount(2, $keys);
        $this->assertSame((string) UpdateSignature::decodePublic($one['public']), $keys[UpdateSignature::keyId((string) UpdateSignature::decodePublic($one['public']))]);
    }

    public function test_one_line_that_is_not_a_key_makes_the_whole_list_trust_nothing(): void
    {
        $one = UpdateSignature::generate();

        $this->assertSame([], TrustedKeys::parse($one['public']."\nnot a key\n"));
        $this->assertSame([], TrustedKeys::parse('anvil-update-public-key:1:'.base64_encode(str_repeat('x', 31))));
        $this->assertSame([], TrustedKeys::parse(''));
    }

    public function test_the_list_in_the_repository_trusts_no_key(): void
    {
        $file = dirname(__DIR__, 3).DIRECTORY_SEPARATOR.'resources'.DIRECTORY_SEPARATOR.'update'.DIRECTORY_SEPARATOR.'trusted-keys.txt';

        $this->assertFileExists($file);
        $this->assertSame([], TrustedKeys::parse((string) file_get_contents($file)), 'A key in the repository would be trusted by every checkout. Only a build writes one.');
    }
}
