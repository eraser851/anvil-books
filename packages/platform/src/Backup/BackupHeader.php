<?php

namespace Anvil\Platform\Backup;

use JsonException;

/**
 * The header of a backup: a small JSON object that anyone can read without the
 * key. It says what the file is and which key opens it. It holds no secret.
 *
 *     format          "anvil-backup"
 *     format_version  1
 *     product         the product key of the install that made it, such as "books"
 *     app_version     that install's version, or null when it has none yet
 *     created_at      UTC, like 2026-10-22T02:30:00Z
 *     cipher          "xchacha20poly1305-secretstream"
 *     chunk_bytes     65536: the bytes of the archive in each sealed block
 *     key             type: "passphrase" or "keyfile"
 *                     id: 16 hexadecimal digits that identify the key (a check, see BackupCrypto)
 *                     for a passphrase also: kdf "argon2id13", salt (base64, 16 bytes),
 *                     opslimit and memlimit (the cost)
 *     payload_bytes   how many bytes follow the header block
 *     payload_sha256  the SHA-256 of those bytes (of the sealed data, not of the archive,
 *                     so the header tells nothing about what is inside)
 *
 * A header read from a file is not trusted: every field is checked for its
 * kind and limits before it is used, and a field that is not on this list is
 * refused. Messages never repeat what the file said.
 */
final class BackupHeader
{
    public function __construct(
        public readonly string $product,
        public readonly ?string $appVersion,
        public readonly string $createdAt,
        public readonly string $keyType,
        public readonly string $keyId,
        public readonly ?string $salt,
        public readonly ?int $opslimit,
        public readonly ?int $memlimit,
        public readonly int $payloadBytes,
        public readonly string $payloadSha256,
    ) {}

    /** The header as the JSON that goes into the file (before it is padded). */
    public function toJson(): string
    {
        $key = ['type' => $this->keyType, 'id' => $this->keyId];

        if ($this->keyType === BackupSecret::PASSPHRASE) {
            $key += [
                'kdf' => BackupFormat::KDF,
                'salt' => base64_encode((string) $this->salt),
                'opslimit' => $this->opslimit,
                'memlimit' => $this->memlimit,
            ];
        }

        return json_encode([
            'format' => BackupFormat::NAME,
            'format_version' => BackupFormat::VERSION,
            'product' => $this->product,
            'app_version' => $this->appVersion,
            'created_at' => $this->createdAt,
            'cipher' => BackupFormat::CIPHER,
            'chunk_bytes' => BackupFormat::CHUNK_BYTES,
            'key' => $key,
            'payload_bytes' => $this->payloadBytes,
            'payload_sha256' => $this->payloadSha256,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    /**
     * @throws BackupException the text is not a header this version can use
     */
    public static function fromJson(string $json): self
    {
        try {
            $data = json_decode($json, true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw self::damaged('it is not valid JSON');
        }

        if (! is_array($data) || ($data['format'] ?? null) !== BackupFormat::NAME) {
            throw new BackupException('This file is not an Anvil backup.');
        }

        // The version comes before everything else, so a newer layout is reported
        // as a newer layout and not as a damaged file.
        $version = $data['format_version'] ?? null;

        if (! is_int($version)) {
            throw self::damaged('the field "format_version" is missing or is not a number');
        }

        if ($version !== BackupFormat::VERSION) {
            throw new BackupException(sprintf(
                'This backup uses format version %d. This version of the application reads only version %d, so it cannot open it. Restore it with the version that made it.',
                $version,
                BackupFormat::VERSION
            ));
        }

        self::onlyKeys($data, ['format', 'format_version', 'product', 'app_version', 'created_at', 'cipher', 'chunk_bytes', 'key', 'payload_bytes', 'payload_sha256'], 'the header');

        $product = self::label($data['product'] ?? null, 'product');

        $appVersion = $data['app_version'] ?? null;

        if ($appVersion !== null && (! is_string($appVersion) || $appVersion === '' || strlen($appVersion) > 64)) {
            throw self::damaged('the field "app_version" is not text or null');
        }

        $createdAt = $data['created_at'] ?? null;

        if (! is_string($createdAt) || preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/D', $createdAt) !== 1) {
            throw self::damaged('the field "created_at" is not a time');
        }

        if (($data['cipher'] ?? null) !== BackupFormat::CIPHER) {
            throw self::damaged('the field "cipher" is not one this version knows');
        }

        if (($data['chunk_bytes'] ?? null) !== BackupFormat::CHUNK_BYTES) {
            throw self::damaged('the field "chunk_bytes" is not one this version knows');
        }

        [$type, $id, $salt, $ops, $mem] = self::key($data['key'] ?? null);

        $bytes = $data['payload_bytes'] ?? null;

        // At least the stream header and the one block that every payload ends with.
        if (! is_int($bytes) || $bytes < SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES + SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES) {
            throw self::damaged('the field "payload_bytes" is not a size');
        }

        $sha = $data['payload_sha256'] ?? null;

        if (! is_string($sha) || preg_match('/^[0-9a-f]{64}$/D', $sha) !== 1) {
            throw self::damaged('the field "payload_sha256" is not 64 hexadecimal digits');
        }

        return new self($product, $appVersion, $createdAt, $type, $id, $salt, $ops, $mem, $bytes, $sha);
    }

    /**
     * A text from the header, for a message, or null if it is not a plain
     * label (letters, digits and . + _ -). The header is not trusted until the
     * key has opened the backup, so nothing else is repeated in a message.
     */
    public static function safeLabel(?string $text): ?string
    {
        return $text !== null && preg_match('/^[A-Za-z0-9._+-]{1,64}$/D', $text) === 1 ? $text : null;
    }

    /**
     * @return array{0: string, 1: string, 2: string|null, 3: int|null, 4: int|null}
     */
    private static function key(mixed $key): array
    {
        if (! is_array($key)) {
            throw self::damaged('the field "key" is missing');
        }

        $type = $key['type'] ?? null;

        if (! in_array($type, [BackupSecret::PASSPHRASE, BackupSecret::KEY_FILE], true)) {
            throw self::damaged('the key type is not one this version knows');
        }

        $id = $key['id'] ?? null;

        if (! is_string($id) || preg_match('/^[0-9a-f]{16}$/D', $id) !== 1) {
            throw self::damaged('the key identifier is not 16 hexadecimal digits');
        }

        if ($type === BackupSecret::KEY_FILE) {
            self::onlyKeys($key, ['type', 'id'], 'the key');

            return [$type, $id, null, null, null];
        }

        self::onlyKeys($key, ['type', 'id', 'kdf', 'salt', 'opslimit', 'memlimit'], 'the key');

        if (($key['kdf'] ?? null) !== BackupFormat::KDF) {
            throw self::damaged('the key derivation is not one this version knows');
        }

        $salt = is_string($key['salt'] ?? null) ? base64_decode($key['salt'], true) : false;

        if ($salt === false || strlen($salt) !== BackupFormat::SALT_BYTES) {
            throw self::damaged('the salt is not 16 bytes');
        }

        $ops = $key['opslimit'] ?? null;
        $mem = $key['memlimit'] ?? null;

        if (! is_int($ops) || ! is_int($mem) || ! KdfParams::acceptable($ops, $mem)) {
            throw self::damaged('the cost of the key derivation is outside what this version accepts');
        }

        return [$type, $id, $salt, $ops, $mem];
    }

    private static function label(mixed $value, string $field): string
    {
        if (! is_string($value) || self::safeLabel($value) === null) {
            throw self::damaged('the field "'.$field.'" is missing or is not a plain label');
        }

        return $value;
    }

    /**
     * @param  array<array-key, mixed>  $values
     * @param  list<string>  $allowed
     */
    private static function onlyKeys(array $values, array $allowed, string $where): void
    {
        foreach (array_keys($values) as $name) {
            if (! in_array($name, $allowed, true)) {
                throw self::damaged($where.' has a field this version does not know');
            }
        }
    }

    private static function damaged(string $what): BackupException
    {
        return new BackupException('The header of this backup is damaged ('.$what.'), so it cannot be used.');
    }
}
