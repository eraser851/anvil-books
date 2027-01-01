<?php

namespace Anvil\Platform;

use Illuminate\Support\Str;

/**
 * The rules for the business's phone and email, in one place: for Settings ›
 * Branding, for settings.json (SettingsStore, so an import and a restore too),
 * and for the columns a product copies them to, which are as long as the limits
 * here. Only a product that prints documents has them (see Product::printedOn()).
 *
 * Both are optional, and each is one line of plain text. The phone is free text,
 * because people write extensions and country codes. The email only has to look
 * like an address: nothing is ever sent to it from here.
 */
final class BusinessContact
{
    public const FIELDS = ['phone', 'email'];

    public const PHONE_LIMIT = 40;

    public const EMAIL_LIMIT = 255;

    /**
     * Without the spaces and unseen marks around it (a phone number copied from
     * another program often has a pair of those), or null when nothing is left.
     */
    public static function clean(?string $text): ?string
    {
        if ($text === null) {
            return null;
        }

        $text = Str::trim($text);
        $text = preg_replace('/^[\s\p{Z}\p{Cf}]+|[\s\p{Z}\p{Cf}]+$/u', '', $text) ?? $text;

        return $text === '' ? null : $text;
    }

    /** What is wrong with a cleaned phone, and what to do about it, or null when it can be kept. */
    public static function phoneProblem(string $phone): ?string
    {
        return match (true) {
            ! self::isOneLine($phone) => 'Type the phone on one line, with no tabs or hidden characters in it.',
            mb_strlen($phone) > self::PHONE_LIMIT => 'Use a phone of '.self::PHONE_LIMIT.' characters or fewer.',
            default => null,
        };
    }

    /** What is wrong with a cleaned email, and what to do about it, or null when it can be kept. */
    public static function emailProblem(string $email): ?string
    {
        return match (true) {
            ! self::isOneLine($email) => 'Type the email on one line, with no tabs or hidden characters in it.',
            mb_strlen($email) > self::EMAIL_LIMIT => 'Use an email of '.self::EMAIL_LIMIT.' characters or fewer.',
            ! self::looksLikeAnAddress($email) => 'Type the email as one address, such as office@example.com, or leave it empty.',
            default => null,
        };
    }

    /** The problem with one of FIELDS. */
    public static function problem(string $field, string $value): ?string
    {
        return $field === 'phone' ? self::phoneProblem($value) : self::emailProblem($value);
    }

    /** No line break, control character or unseen mark (and readable as UTF-8 at all). */
    private static function isOneLine(string $text): bool
    {
        return preg_match('/^[^\p{Cc}\p{Cf}\p{Zl}\p{Zp}]*$/Du', $text) === 1;
    }

    /** Something, one @, and a host name with a dot in it, in the letters of any language. */
    private static function looksLikeAnAddress(string $email): bool
    {
        $parts = explode('@', $email);

        if (count($parts) !== 2 || preg_match('/^[^\s\p{Z}<>()\[\],;:"\\\\]+$/Du', $parts[0]) !== 1) {
            return false;
        }

        $labels = explode('.', $parts[1]);

        foreach ($labels as $label) {
            if (preg_match('/^[\p{L}\p{N}](?:[\p{L}\p{M}\p{N}-]*[\p{L}\p{M}\p{N}])?$/Du', $label) !== 1) {
                return false;
            }
        }

        return count($labels) > 1;
    }
}
