<?php

namespace Anvil\Platform\Backup;

use SodiumException;

/**
 * The small cryptographic steps around a backup's data key. The payload itself
 * is handled by BackupSealer and BackupOpener.
 *
 *  - The data key is 32 random bytes, made for each backup and never reused.
 *  - It is wrapped (sealed) under the wrapping key made from the passphrase or
 *    key file, with XChaCha20-Poly1305 and a random 24-byte nonce. The
 *    associated data is a fixed context followed by the whole header block, so
 *    changing any byte of the header makes the wrap fail to open.
 *  - A key identifier is a short fingerprint of the wrapping key (a keyed
 *    BLAKE2b hash cut to 8 bytes). It lets a restore say "this is not the key"
 *    before it tries anything else, and it cannot be turned back into the key.
 */
final class BackupCrypto
{
    public static function newDataKey(): string
    {
        return random_bytes(SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_KEYBYTES);
    }

    /**
     * @param  string  $headerBlock  the bytes before the wrapped key: the magic, the length and the header
     * @return string nonce followed by the sealed key: BackupFormat::WRAP_BYTES bytes
     */
    public static function wrap(#[\SensitiveParameter] string $dataKey, #[\SensitiveParameter] string $wrapKey, string $headerBlock): string
    {
        $nonce = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);

        return $nonce.sodium_crypto_aead_xchacha20poly1305_ietf_encrypt(
            $dataKey,
            BackupFormat::WRAP_CONTEXT.$headerBlock,
            $nonce,
            $wrapKey,
        );
    }

    /**
     * The data key, or null when the wrapping key is wrong or the header block or the wrapped key was changed.
     */
    public static function unwrap(string $wrapped, #[\SensitiveParameter] string $wrapKey, string $headerBlock): ?string
    {
        if (strlen($wrapped) !== BackupFormat::WRAP_BYTES) {
            return null;
        }

        $nonceBytes = SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES;

        try {
            $key = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(
                substr($wrapped, $nonceBytes),
                BackupFormat::WRAP_CONTEXT.$headerBlock,
                substr($wrapped, 0, $nonceBytes),
                $wrapKey,
            );
        } catch (SodiumException) {
            return null;
        }

        return $key === false ? null : $key;
    }

    /** 16 hexadecimal digits that identify a wrapping key without revealing it. */
    public static function keyId(#[\SensitiveParameter] string $wrapKey): string
    {
        // BLAKE2b makes at least 16 bytes; the identifier is the first 8 of them.
        return bin2hex(substr(sodium_crypto_generichash(BackupFormat::KEY_ID_CONTEXT, $wrapKey, 16), 0, 8));
    }
}
