<?php

namespace Anvil\Platform\Backup;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Throwable;

/**
 * Seals an export archive into a backup file: see BackupFormat for the layout.
 *
 * In this order:
 *
 *  1. the wrapping key is made from the passphrase (Argon2id, with a new random
 *     salt) or from the key file's key, before any file is touched, so a
 *     computer that cannot give the memory fails at once;
 *  2. a space the size of the header block is reserved at the start of the file;
 *  3. the archive is read in blocks of 64 KiB and sealed block by block with a
 *     libsodium secretstream (XChaCha20-Poly1305) under a new random data key.
 *     Each block is authenticated, their order is authenticated, and the last
 *     one is marked final, so a cut-short file cannot be passed off as whole.
 *     The SHA-256 of the sealed bytes is worked out as they are written;
 *  4. the header (which now knows that SHA-256 and the length) is written into
 *     the reserved space, followed by the data key wrapped under the wrapping key,
 *     with the header as its associated data.
 *
 * The file is created with mode 0600 and never replaces an existing file.
 * Nothing secret is written anywhere but into the wrapped key and the sealed
 * blocks: the passphrase and both keys stay in memory and are overwritten.
 */
final class BackupSealer
{
    /**
     * @param  string  $archivePath  the export archive (a ZIP) to seal
     * @param  string  $destination  a file that does not exist yet
     *
     * @throws BackupException
     */
    public function seal(
        string $archivePath,
        string $destination,
        BackupSecret $secret,
        KdfParams $kdf,
        string $product,
        ?string $appVersion,
        CarbonInterface $now,
    ): BackupHeader {
        $dataKey = BackupCrypto::newDataKey();
        $wrapKey = '';
        $in = null;
        $out = null;
        $created = false;

        try {
            $salt = null;
            $kdfInput = null;

            if ($secret->kind() === BackupSecret::PASSPHRASE) {
                $salt = random_bytes(BackupFormat::SALT_BYTES);
                $kdfInput = ['salt' => $salt, 'opslimit' => $kdf->opslimit, 'memlimit' => $kdf->memlimit];
            }

            $wrapKey = $secret->wrapKey($kdfInput);

            $in = @fopen($archivePath, 'rb');

            if ($in === false) {
                throw new BackupException('The archive to seal could not be read. Check that this site may read and write in the backups folder.');
            }

            // Private to the owner from the first byte, so the file is never readable by others even for a moment.
            $previous = umask(0077);

            try {
                $out = @fopen($destination, 'xb');
            } finally {
                umask($previous);
            }

            if ($out === false) {
                throw new BackupException('The backup file could not be created. Check that this site may write to the backups folder.');
            }

            $created = true;
            @chmod($destination, 0600);

            $prefix = BackupFormat::MAGIC.pack('N', BackupFormat::HEADER_BYTES);

            // The space for the header block and the wrapped key, filled in at the end.
            self::write($out, $prefix.str_repeat(' ', BackupFormat::HEADER_BYTES).str_repeat("\0", BackupFormat::WRAP_BYTES));

            [$bytes, $sha] = $this->sealPayload($in, $out, $dataKey);

            $header = new BackupHeader(
                $product,
                $appVersion,
                CarbonImmutable::instance($now)->setTimezone('UTC')->format('Y-m-d\TH:i:s\Z'),
                $secret->kind(),
                BackupCrypto::keyId($wrapKey),
                $salt,
                $kdfInput['opslimit'] ?? null,
                $kdfInput['memlimit'] ?? null,
                $bytes,
                $sha,
            );

            $json = $header->toJson();

            if (strlen($json) > BackupFormat::HEADER_BYTES) {
                throw new BackupException('The header of the backup is longer than the format allows.');
            }

            $headerBlock = $prefix.str_pad($json, BackupFormat::HEADER_BYTES, ' ');
            $wrapped = BackupCrypto::wrap($dataKey, $wrapKey, $headerBlock);

            if (fseek($out, 0) !== 0) {
                throw new BackupException('The backup file could not be finished. Check that this site may write to the backups folder.');
            }

            self::write($out, $headerBlock.$wrapped);

            if (! fflush($out) || (function_exists('fsync') && ! @fsync($out))) {
                throw new BackupException('The backup file could not be saved to disk. Check that there is free space.');
            }

            return $header;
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
            if (is_resource($in)) {
                fclose($in);
            }

            if (is_resource($out)) {
                fclose($out);
            }

            sodium_memzero($dataKey);
            sodium_memzero($wrapKey);
        }
    }

    /**
     * Seal the archive block by block into $out, from where the payload starts.
     *
     * @param  resource  $in
     * @param  resource  $out
     * @return array{0: int, 1: string} the bytes written and their SHA-256
     */
    private function sealPayload($in, $out, #[\SensitiveParameter] string $dataKey): array
    {
        [$state, $streamHeader] = sodium_crypto_secretstream_xchacha20poly1305_init_push($dataKey);

        $hash = hash_init('sha256');
        $bytes = 0;

        $emit = function (string $data) use ($out, $hash, &$bytes): void {
            self::write($out, $data);
            hash_update($hash, $data);
            $bytes += strlen($data);
        };

        $emit($streamHeader);

        // One block is read ahead, so the last one can be marked final.
        $current = self::readBlock($in);
        $first = true;

        while (true) {
            $next = $current === '' ? '' : self::readBlock($in);
            $final = $next === '';

            $emit(sodium_crypto_secretstream_xchacha20poly1305_push(
                $state,
                $current,
                $first ? BackupFormat::PAYLOAD_CONTEXT : '',
                $final ? SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL : SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_MESSAGE,
            ));

            if ($final) {
                break;
            }

            $current = $next;
            $first = false;
        }

        return [$bytes, hash_final($hash)];
    }

    /**
     * Up to one block of the archive: fewer bytes only at the end of the file.
     *
     * @param  resource  $in
     */
    private static function readBlock($in): string
    {
        $block = '';

        while (strlen($block) < BackupFormat::CHUNK_BYTES && ! feof($in)) {
            $piece = fread($in, BackupFormat::CHUNK_BYTES - strlen($block));

            if ($piece === false) {
                throw new BackupException('The archive to seal could not be read to its end.');
            }

            if ($piece === '') {
                break;
            }

            $block .= $piece;
        }

        return $block;
    }

    /**
     * @param  resource  $handle
     */
    private static function write($handle, string $data): void
    {
        $length = strlen($data);
        $written = 0;

        while ($written < $length) {
            $count = @fwrite($handle, $written === 0 ? $data : substr($data, $written));

            if ($count === false || $count === 0) {
                throw new BackupException('The backup could not be written. Check that there is free space.');
            }

            $written += $count;
        }
    }
}
