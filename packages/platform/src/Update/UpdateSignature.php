<?php

namespace Anvil\Platform\Update;

/**
 * Signing and checking an update package's manifest with Ed25519 (libsodium's
 * crypto_sign, which PHP has whenever backups work).
 *
 * The three texts, each one line:
 *
 *   anvil-update-public-key:1:<32 bytes, base64>       the public key, shipped in the app
 *   anvil-update-secret-key:1:<64 bytes, base64>       the signing key, never in the app or the repository
 *   anvil-update-signature:1:<key id>:<64 bytes, base64>   anvil-update.sig in a package
 *
 * The key id is the first 8 bytes of the SHA-256 of the public key, in hex. It
 * names the key a package says it was signed with, so the updater can say which
 * key that was, and so that several trusted keys can be told apart; it is only a
 * label, never a reason to trust anything. Trust comes from the signature
 * checking out against a key in the trusted list (TrustedKeys).
 *
 * What is signed is SIGNATURE_CONTEXT, a line break, and the manifest's bytes,
 * so a signature made for something else with the same key can never pass as a
 * package signature.
 */
final class UpdateSignature
{
    public const PUBLIC_PREFIX = 'anvil-update-public-key:1:';

    public const SECRET_PREFIX = 'anvil-update-secret-key:1:';

    public const SIGNATURE_PREFIX = 'anvil-update-signature:1:';

    /**
     * A new key pair, as the two texts (secret, public). For the build scripts and
     * the tests; the application itself never makes or holds a signing key.
     *
     * @return array{secret: string, public: string}
     */
    public static function generate(): array
    {
        $pair = sodium_crypto_sign_keypair();

        try {
            return [
                'secret' => self::SECRET_PREFIX.base64_encode(sodium_crypto_sign_secretkey($pair)),
                'public' => self::PUBLIC_PREFIX.base64_encode(sodium_crypto_sign_publickey($pair)),
            ];
        } finally {
            sodium_memzero($pair);
        }
    }

    /** The public key text that belongs to a secret key text. */
    public static function publicKeyFor(string $secretText): string
    {
        $secret = self::decodeSecret($secretText);

        try {
            return self::PUBLIC_PREFIX.base64_encode(sodium_crypto_sign_publickey_from_secretkey($secret));
        } finally {
            sodium_memzero($secret);
        }
    }

    /**
     * The signature text (the contents of anvil-update.sig) for a manifest.
     *
     * @throws UpdateException
     */
    public static function sign(string $manifest, string $secretText): string
    {
        $secret = self::decodeSecret($secretText);

        try {
            $public = sodium_crypto_sign_publickey_from_secretkey($secret);
            $signature = sodium_crypto_sign_detached(self::message($manifest), $secret);
        } finally {
            sodium_memzero($secret);
        }

        return self::SIGNATURE_PREFIX.self::keyId($public).':'.base64_encode($signature)."\n";
    }

    /**
     * Check a signature text against the trusted keys. Returns the id of the key
     * that made it.
     *
     * @param  array<string, string>  $trusted  key id => 32-byte public key (TrustedKeys::all())
     *
     * @throws UpdateException the signature is malformed, names a key that is not trusted, or does not match
     */
    public static function verify(string $manifest, string $signatureText, array $trusted): string
    {
        if ($trusted === []) {
            throw new UpdateException('This copy of the app holds no key to check an update with, so it cannot install any update. Install the new version by hand: unpack it into a new folder and restore a backup into it.');
        }

        $line = trim($signatureText);

        if (preg_match('/^'.preg_quote(self::SIGNATURE_PREFIX, '/').'([0-9a-f]{16}):([A-Za-z0-9+\/]{86}==)$/D', $line, $match) !== 1) {
            throw new UpdateException('The package\'s signature is not in the form this version reads, so the package was not installed.');
        }

        $signature = base64_decode($match[2], true);

        if ($signature === false || strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES) {
            throw new UpdateException('The package\'s signature is not in the form this version reads, so the package was not installed.');
        }

        $id = $match[1];
        $key = $trusted[$id] ?? null;

        if ($key === null) {
            throw new UpdateException(sprintf('The package is signed with a key this install does not trust (key %s), so it was not installed. Use a package from the project\'s own releases.', $id));
        }

        if (! sodium_crypto_sign_verify_detached($signature, self::message($manifest), $key)) {
            throw new UpdateException('The package\'s signature does not match its contents: it was changed after it was signed, or it is damaged. It was not installed.');
        }

        return $id;
    }

    /** The short id of a 32-byte public key. */
    public static function keyId(string $publicKey): string
    {
        return substr(hash('sha256', $publicKey), 0, 16);
    }

    /**
     * The 32-byte key in a public key text, or null when the text is not one.
     */
    public static function decodePublic(string $text): ?string
    {
        $text = trim($text);

        if (! str_starts_with($text, self::PUBLIC_PREFIX)) {
            return null;
        }

        $key = base64_decode(substr($text, strlen(self::PUBLIC_PREFIX)), true);

        return $key !== false && strlen($key) === SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES ? $key : null;
    }

    /**
     * @throws UpdateException
     */
    private static function decodeSecret(string $text): string
    {
        $text = trim($text);
        $key = str_starts_with($text, self::SECRET_PREFIX) ? base64_decode(substr($text, strlen(self::SECRET_PREFIX)), true) : false;

        if ($key === false || strlen($key) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
            throw new UpdateException('That is not a signing key in the form this version reads.');
        }

        return $key;
    }

    private static function message(string $manifest): string
    {
        return UpdateFormat::SIGNATURE_CONTEXT."\n".$manifest;
    }
}
