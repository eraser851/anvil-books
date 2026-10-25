<?php

namespace Anvil\Platform\Update;

/**
 * The public keys an update package's signature must come from. They are read
 * from a text file that ships inside the application (config
 * anvil.update.trusted_keys_file, resources/update/trusted-keys.txt), so the
 * keys an install trusts come with its program files, and a new release can
 * bring a new key, signed with a key the install already trusts.
 *
 * The file holds one public key text per line (see UpdateSignature), optionally
 * followed by a space and a label. Blank lines and lines that start with "#" are
 * ignored. A line that is not a key makes the whole file count as holding no key,
 * so a mistake in it can only ever stop updates, never let one through.
 *
 * The file in the repository holds no key: a checkout cannot install an update.
 * The package build writes the key it signs with into its copy of the app.
 */
final class TrustedKeys
{
    /**
     * The trusted keys, key id => 32-byte public key. Empty when the file is
     * missing, unreadable, too big, or holds a line that is not a key.
     *
     * @return array<string, string>
     */
    public function all(): array
    {
        $path = (string) config('anvil.update.trusted_keys_file');

        if ($path === '' || ! is_file($path) || filesize($path) > 65536) {
            return [];
        }

        $text = @file_get_contents($path);

        return $text === false ? [] : self::parse($text);
    }

    /**
     * @return array<string, string>
     */
    public static function parse(string $text): array
    {
        $keys = [];

        foreach (preg_split('/\r\n|\r|\n/', $text) ?: [] as $line) {
            $line = trim($line);

            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }

            $key = UpdateSignature::decodePublic(explode(' ', $line, 2)[0]);

            if ($key === null) {
                return [];
            }

            $keys[UpdateSignature::keyId($key)] = $key;
        }

        return $keys;
    }
}
