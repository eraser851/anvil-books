<?php

namespace Anvil\Platform\Backup;

use SodiumException;
use Throwable;

/**
 * Reads backups: the header without a key, and the sealed archive with one.
 * Nothing here changes a backup file. Every refusal is a BackupException whose
 * message is safe to show.
 *
 * Opening a backup is done in steps, and each step refuses before the next
 * costs anything:
 *
 *  1. inspect(): the magic, the header (every field checked) and the file's
 *     size, which must be exactly what the header says. No key is needed.
 *  2. checkPayloadHash(): the SHA-256 of the sealed bytes must match the
 *     header. No key is needed. A copy damaged on the way to a safe place is
 *     found here.
 *  3. unlock(): the key made from the passphrase or key file must have the
 *     header's identifier and must open the wrapped data key. A wrong
 *     passphrase and a changed header look the same, and say so.
 *  4. decryptTo(): every block is opened and authenticated, in order, and the
 *     last must be marked final. A changed, moved, repeated, missing or
 *     cut-short block, or bytes after the end, is refused, and the half-made
 *     output is deleted.
 */
final class BackupOpener
{
    /**
     * Read and check the header and the size of a backup. No key is needed.
     *
     * @throws BackupException
     */
    public function inspect(string $path): BackupBlock
    {
        if (! is_file($path) || ! is_readable($path)) {
            throw new BackupException('The backup file could not be found or read.');
        }

        $handle = @fopen($path, 'rb');

        if ($handle === false) {
            throw new BackupException('The backup file could not be found or read.');
        }

        try {
            $size = (int) filesize($path);
            $prefix = self::readExactly($handle, BackupFormat::PREFIX_BYTES);

            if (strlen($prefix) < BackupFormat::PREFIX_BYTES || ! hash_equals(BackupFormat::MAGIC, substr($prefix, 0, 8))) {
                throw new BackupException('This file is not an Anvil backup.');
            }

            /** @var array{1: int} $length */
            $length = unpack('N', substr($prefix, 8, 4));
            $headerBytes = $length[1];

            if ($headerBytes < BackupFormat::MIN_HEADER_BYTES || $headerBytes > BackupFormat::MAX_HEADER_BYTES) {
                throw new BackupException('The header of this backup is damaged (its length is not one this version accepts), so it cannot be used.');
            }

            $payloadOffset = BackupFormat::PREFIX_BYTES + $headerBytes + BackupFormat::WRAP_BYTES;
            $shortest = $payloadOffset + SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES + SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES;

            if ($size < $shortest) {
                throw new BackupException('This backup file is cut short, so it cannot be used.');
            }

            $region = self::readExactly($handle, $headerBytes);
            $wrapped = self::readExactly($handle, BackupFormat::WRAP_BYTES);

            if (strlen($region) !== $headerBytes || strlen($wrapped) !== BackupFormat::WRAP_BYTES) {
                throw new BackupException('This backup file is cut short, so it cannot be used.');
            }

            $header = BackupHeader::fromJson(rtrim($region, ' '));

            if ($size - $payloadOffset !== $header->payloadBytes) {
                throw new BackupException('This backup file is cut short or has extra bytes at its end, so it cannot be used.');
            }

            return new BackupBlock($path, $header, $prefix.$region, $wrapped, $payloadOffset);
        } finally {
            fclose($handle);
        }
    }

    /**
     * The sealed bytes must hash to the SHA-256 in the header.
     *
     * @throws BackupException
     */
    public function checkPayloadHash(BackupBlock $block): void
    {
        $handle = @fopen($block->path, 'rb');

        if ($handle === false || fseek($handle, $block->payloadOffset) !== 0) {
            throw new BackupException('The backup file could not be read.');
        }

        try {
            $hash = hash_init('sha256');
            $left = $block->header->payloadBytes;

            while ($left > 0) {
                $chunk = fread($handle, min(1048576, $left));

                if ($chunk === false || $chunk === '') {
                    break;
                }

                hash_update($hash, $chunk);
                $left -= strlen($chunk);
            }
        } finally {
            fclose($handle);
        }

        if ($left !== 0 || ! hash_equals($block->header->payloadSha256, hash_final($hash))) {
            throw new BackupException('This backup is damaged: its contents do not match the checksum in its header. Nothing was restored. If you copied it, copy it again from the original.');
        }
    }

    /**
     * The backup's data key, opened with the secret.
     *
     * @throws BackupException the secret is of the wrong kind, or is not the one that sealed the backup, or the header was changed
     */
    public function unlock(BackupBlock $block, BackupSecret $secret): string
    {
        $header = $block->header;

        if ($header->keyType !== $secret->kind()) {
            throw new BackupException($header->keyType === BackupSecret::PASSPHRASE
                ? 'This backup was sealed with a passphrase, but a key file was given. Give the passphrase it was made with.'
                : 'This backup was sealed with a key file, but a passphrase was given. Give the key file it was made with.');
        }

        $kdf = $header->keyType === BackupSecret::PASSPHRASE
            ? ['salt' => (string) $header->salt, 'opslimit' => (int) $header->opslimit, 'memlimit' => (int) $header->memlimit]
            : null;

        $wrapKey = $secret->wrapKey($kdf);

        try {
            $dataKey = hash_equals($header->keyId, BackupCrypto::keyId($wrapKey))
                ? BackupCrypto::unwrap($block->wrapped, $wrapKey, $block->headerBlock)
                : null;
        } finally {
            sodium_memzero($wrapKey);
        }

        if ($dataKey === null) {
            throw new BackupException('The passphrase or key file does not open this backup, or the header of the backup has been changed. Nothing was restored.');
        }

        return $dataKey;
    }

    /**
     * Open every block and write the archive to $destination, which must not exist yet.
     *
     * @throws BackupException
     */
    public function decryptTo(BackupBlock $block, #[\SensitiveParameter] string $dataKey, string $destination): void
    {
        $in = @fopen($block->path, 'rb');

        if ($in === false || fseek($in, $block->payloadOffset) !== 0) {
            throw new BackupException('The backup file could not be read.');
        }

        $out = null;
        $created = false;

        try {
            $streamHeader = self::readExactly($in, SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES);

            try {
                $state = sodium_crypto_secretstream_xchacha20poly1305_init_pull($streamHeader, $dataKey);
            } catch (SodiumException) {
                throw self::changed();
            }

            // Private to the owner from the first byte: this is the whole archive, decrypted.
            $previous = umask(0077);

            try {
                $out = @fopen($destination, 'xb');
            } finally {
                umask($previous);
            }

            if ($out === false) {
                throw new BackupException('A temporary file for the backup could not be created. Check that this site may write to the backups folder.');
            }

            $created = true;
            @chmod($destination, 0600);

            $blockBytes = BackupFormat::CHUNK_BYTES + SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES;
            $first = true;

            while (true) {
                $cipher = self::readExactly($in, $blockBytes);

                // The stream must end with a block marked final. Running out of bytes before that means it was cut.
                if ($cipher === '') {
                    throw new BackupException('This backup is cut short: its sealed data ends before it should. Nothing was restored.');
                }

                try {
                    $opened = sodium_crypto_secretstream_xchacha20poly1305_pull($state, $cipher, $first ? BackupFormat::PAYLOAD_CONTEXT : '');
                } catch (SodiumException) {
                    throw self::changed();
                }

                if ($opened === false) {
                    throw self::changed();
                }

                [$plain, $tag] = $opened;
                $first = false;

                if ($plain !== '' && @fwrite($out, $plain) !== strlen($plain)) {
                    throw new BackupException('The backup could not be unpacked. Check that there is free space.');
                }

                if ($tag === SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL) {
                    if (self::readExactly($in, 1) !== '') {
                        throw self::changed();
                    }

                    break;
                }

                if (strlen($cipher) < $blockBytes) {
                    throw new BackupException('This backup is cut short: its sealed data ends before it should. Nothing was restored.');
                }
            }

            if (! fflush($out)) {
                throw new BackupException('The backup could not be unpacked. Check that there is free space.');
            }
        } catch (Throwable $exception) {
            if (is_resource($out)) {
                fclose($out);
                $out = null;
            }

            if ($created) {
                @unlink($destination);
            }

            throw $exception;
        } finally {
            fclose($in);

            if (is_resource($out)) {
                fclose($out);
            }
        }
    }

    private static function changed(): BackupException
    {
        return new BackupException('This backup is damaged or has been changed: part of its sealed data failed its check. Nothing was restored.');
    }

    /**
     * Up to $length bytes: fewer only at the end of the file.
     *
     * @param  resource  $handle
     */
    private static function readExactly($handle, int $length): string
    {
        $data = '';

        while (strlen($data) < $length && ! feof($handle)) {
            $piece = fread($handle, $length - strlen($data));

            if ($piece === false || $piece === '') {
                break;
            }

            $data .= $piece;
        }

        return $data;
    }
}
