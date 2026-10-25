<?php

namespace Tests\Unit\Backup;

use Anvil\Platform\Backup\BackupException;
use Anvil\Platform\Backup\BackupHeader;
use Anvil\Platform\Backup\BackupSecret;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The checks made on a header before a single field of it is used. A header is
 * read from a file that is not yet trusted.
 */
class BackupHeaderTest extends TestCase
{
    /** @return array<string, mixed> */
    private function passphraseHeader(): array
    {
        return [
            'format' => 'anvil-backup',
            'format_version' => 1,
            'product' => 'books',
            'app_version' => '0.2.0',
            'created_at' => '2026-10-22T02:30:00Z',
            'cipher' => 'xchacha20poly1305-secretstream',
            'chunk_bytes' => 65536,
            'key' => [
                'type' => 'passphrase',
                'id' => '0123456789abcdef',
                'kdf' => 'argon2id13',
                'salt' => base64_encode(str_repeat('s', 16)),
                'opslimit' => 3,
                'memlimit' => 268435456,
            ],
            'payload_bytes' => 5000,
            'payload_sha256' => str_repeat('a', 64),
        ];
    }

    /** @return array<string, mixed> */
    private function keyFileHeader(): array
    {
        $header = $this->passphraseHeader();
        $header['key'] = ['type' => 'keyfile', 'id' => 'fedcba9876543210'];

        return $header;
    }

    private function parse(array $header): BackupHeader
    {
        return BackupHeader::fromJson(json_encode($header, JSON_THROW_ON_ERROR));
    }

    /** @param  array<string, mixed>  $header */
    private function refused(array $header): string
    {
        try {
            $this->parse($header);
        } catch (BackupException $exception) {
            return $exception->getMessage();
        }

        $this->fail('The header was accepted.');
    }

    public function test_a_good_header_is_read_and_written_back_the_same(): void
    {
        foreach ([$this->passphraseHeader(), $this->keyFileHeader()] as $data) {
            $header = $this->parse($data);

            $this->assertSame($data, json_decode($header->toJson(), true, 8, JSON_THROW_ON_ERROR));
        }

        $header = $this->parse($this->passphraseHeader());
        $this->assertSame('books', $header->product);
        $this->assertSame('0.2.0', $header->appVersion);
        $this->assertSame(BackupSecret::PASSPHRASE, $header->keyType);
        $this->assertSame(str_repeat('s', 16), $header->salt);
        $this->assertSame(3, $header->opslimit);
    }

    public function test_the_app_version_may_be_null(): void
    {
        $data = $this->keyFileHeader();
        $data['app_version'] = null;

        $this->assertNull($this->parse($data)->appVersion);
    }

    public function test_a_header_has_no_secret_in_it(): void
    {
        $json = $this->parse($this->passphraseHeader())->toJson();

        // "passphrase" is there as the key's type; the passphrase, a key and the wrapped data key never are.
        foreach (['password', 'wrapped', 'data_key', 'private', 'the_key'] as $word) {
            $this->assertStringNotContainsStringIgnoringCase($word, $json);
        }

        $this->assertSame(
            ['format', 'format_version', 'product', 'app_version', 'created_at', 'cipher', 'chunk_bytes', 'key', 'payload_bytes', 'payload_sha256'],
            array_keys(json_decode($json, true, 8, JSON_THROW_ON_ERROR))
        );
    }

    public function test_text_that_is_not_json_is_refused(): void
    {
        foreach (['', 'not json', '{', '[1,2]x'] as $text) {
            try {
                BackupHeader::fromJson($text);
                $this->fail('accepted: '.$text);
            } catch (BackupException $exception) {
                $this->assertStringContainsString('damaged', $exception->getMessage());
            }
        }
    }

    public function test_something_that_is_not_a_backup_header_is_refused(): void
    {
        foreach ([[], ['format' => 'anvil-export'], ['format' => 'something'], [1, 2, 3]] as $data) {
            $this->assertSame('This file is not an Anvil backup.', $this->refused($data));
        }
    }

    public function test_another_format_version_is_named_as_a_version_and_not_as_damage(): void
    {
        $data = $this->passphraseHeader();
        $data['format_version'] = 2;

        $message = $this->refused($data);

        $this->assertStringContainsString('format version 2', $message);
        $this->assertStringContainsString('only version 1', $message);
        $this->assertStringNotContainsString('damaged', $message);

        $data['format_version'] = '1';
        $this->assertStringContainsString('damaged', $this->refused($data));
    }

    /** @return array<string, array{callable(array<string, mixed>): array<string, mixed>}> */
    public static function badHeaders(): array
    {
        return [
            'a product that is not a plain label' => [function (array $h): array {
                $h['product'] = '<b>books</b>';

                return $h;
            }],
            'no product' => [function (array $h): array {
                unset($h['product']);

                return $h;
            }],
            'an app version that is a number' => [function (array $h): array {
                $h['app_version'] = 2;

                return $h;
            }],
            'an app version that is too long' => [function (array $h): array {
                $h['app_version'] = str_repeat('1', 65);

                return $h;
            }],
            'a time that is not a time' => [function (array $h): array {
                $h['created_at'] = 'yesterday';

                return $h;
            }],
            'another cipher' => [function (array $h): array {
                $h['cipher'] = 'rot13';

                return $h;
            }],
            'another block size' => [function (array $h): array {
                $h['chunk_bytes'] = 1024;

                return $h;
            }],
            'a field this version does not know' => [function (array $h): array {
                $h['extra'] = 'x';

                return $h;
            }],
            'no key' => [function (array $h): array {
                unset($h['key']);

                return $h;
            }],
            'another key type' => [function (array $h): array {
                $h['key']['type'] = 'magic';

                return $h;
            }],
            'a key identifier that is not hex' => [function (array $h): array {
                $h['key']['id'] = 'not hex not hex!';

                return $h;
            }],
            'a key identifier of the wrong length' => [function (array $h): array {
                $h['key']['id'] = 'abcd';

                return $h;
            }],
            'another key derivation' => [function (array $h): array {
                $h['key']['kdf'] = 'md5';

                return $h;
            }],
            'a salt of the wrong length' => [function (array $h): array {
                $h['key']['salt'] = base64_encode('short');

                return $h;
            }],
            'a salt that is not base64' => [function (array $h): array {
                $h['key']['salt'] = '!!!!';

                return $h;
            }],
            'a memory cost that would exhaust a computer' => [function (array $h): array {
                $h['key']['memlimit'] = 1099511627776;

                return $h;
            }],
            'a memory cost that is too small to mean anything' => [function (array $h): array {
                $h['key']['memlimit'] = 1024;

                return $h;
            }],
            'a time cost that would run for hours' => [function (array $h): array {
                $h['key']['opslimit'] = 5000;

                return $h;
            }],
            'a cost that is text' => [function (array $h): array {
                $h['key']['opslimit'] = '3';

                return $h;
            }],
            'a field in the key this version does not know' => [function (array $h): array {
                $h['key']['note'] = 'x';

                return $h;
            }],
            'a payload too small to hold anything' => [function (array $h): array {
                $h['payload_bytes'] = 10;

                return $h;
            }],
            'a payload size that is text' => [function (array $h): array {
                $h['payload_bytes'] = '5000';

                return $h;
            }],
            'a checksum that is not a checksum' => [function (array $h): array {
                $h['payload_sha256'] = 'xyz';

                return $h;
            }],
            'a checksum in capitals' => [function (array $h): array {
                $h['payload_sha256'] = str_repeat('A', 64);

                return $h;
            }],
        ];
    }

    /** @param  callable(array<string, mixed>): array<string, mixed>  $change */
    #[DataProvider('badHeaders')]
    public function test_a_header_with_a_bad_field_is_refused_without_repeating_it(callable $change): void
    {
        $message = $this->refused($change($this->passphraseHeader()));

        $this->assertStringContainsString('header of this backup is damaged', $message);
        $this->assertStringNotContainsString('<b>', $message);
        $this->assertStringNotContainsString('1099511627776', $message);
    }

    public function test_a_key_file_header_may_not_carry_key_derivation_fields(): void
    {
        $data = $this->keyFileHeader();
        $data['key']['salt'] = base64_encode(str_repeat('s', 16));

        $this->assertStringContainsString('damaged', $this->refused($data));
    }

    public function test_a_label_is_repeated_only_when_it_is_plain(): void
    {
        $this->assertSame('0.2.0', BackupHeader::safeLabel('0.2.0'));
        $this->assertSame('books', BackupHeader::safeLabel('books'));
        $this->assertNull(BackupHeader::safeLabel('<script>'));
        $this->assertNull(BackupHeader::safeLabel(str_repeat('a', 65)));
        $this->assertNull(BackupHeader::safeLabel(''));
        $this->assertNull(BackupHeader::safeLabel(null));
    }
}
