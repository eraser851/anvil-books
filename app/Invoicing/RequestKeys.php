<?php

namespace App\Invoicing;

use InvalidArgumentException;

/**
 * The key a one-step form carries (the invoicing plan's section D, "One
 * submission, one document"): 32 lower-case hex characters, made when the
 * form is shown and stored under a unique key with what the form wrote, so
 * the same form sent again returns the first result instead of a second
 * document. Never compared case-insensitively.
 */
final class RequestKeys
{
    /** A new key, for a form. */
    public static function make(): string
    {
        return bin2hex(random_bytes(16));
    }

    /** The key, or an exception when it is not 32 lower-case hex characters. */
    public static function require(string $key): string
    {
        if (preg_match('/\A[0-9a-f]{32}\z/', $key) !== 1) {
            throw new InvalidArgumentException('A request key is 32 lower-case hex characters.');
        }

        return $key;
    }

    /**
     * The same key in the form an invoice draft's form key takes (a UUID's
     * 8-4-4-4-12 shape), so a form that makes a draft as well, "Void and copy
     * to a new draft", makes that draft once.
     *
     * The version digit is set to 4 and the variant digit to 8, 9, a or b, as
     * a random UUID has them, and the other 122 bits are the key's. MariaDB's
     * uuid column refuses a value whose version digit is 8 or above with a
     * variant digit below 8, which about one key in four would have been.
     */
    public static function asFormKey(string $key): string
    {
        self::require($key);
        $key[12] = '4';
        $key[16] = '89ab'[hexdec($key[16]) & 3];

        return implode('-', [substr($key, 0, 8), substr($key, 8, 4), substr($key, 12, 4), substr($key, 16, 4), substr($key, 20)]);
    }
}
