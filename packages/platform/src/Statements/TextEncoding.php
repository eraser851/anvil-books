<?php

namespace Anvil\Platform\Statements;

/**
 * Turns a statement file's bytes into UTF-8 text, from one of three encodings
 * and no other: UTF-8 with or without its mark, UTF-16 with its mark, and
 * Windows-1252.
 *
 * A mark at the start decides. Without one, the encoding an OFX or XML header
 * names decides, with one exception: a header that says Windows-1252 over
 * bytes that are valid UTF-8 is read as UTF-8, because banks write that, and
 * real Windows-1252 text is almost never valid UTF-8. A file that names none
 * is UTF-8 when its bytes are valid UTF-8, and Windows-1252 otherwise. Text
 * that does not fit is refused, never read with some letters wrong. A file that is all ASCII is the same in each
 * of them, and is called UTF-8.
 *
 * It is written with PHP's own string functions, so the package asks for no
 * further extension.
 */
final class TextEncoding
{
    public const UTF_8 = 'UTF-8';

    public const UTF_16 = 'UTF-16';

    public const WINDOWS_1252 = 'Windows-1252';

    /** What Windows-1252 has at 0x80 to 0x9F. It has nothing at 81, 8D, 8F, 90 and 9D. */
    private const WINDOWS_1252_80_TO_9F = [
        0x80 => 0x20AC, 0x82 => 0x201A, 0x83 => 0x0192, 0x84 => 0x201E, 0x85 => 0x2026, 0x86 => 0x2020,
        0x87 => 0x2021, 0x88 => 0x02C6, 0x89 => 0x2030, 0x8A => 0x0160, 0x8B => 0x2039, 0x8C => 0x0152,
        0x8E => 0x017D, 0x91 => 0x2018, 0x92 => 0x2019, 0x93 => 0x201C, 0x94 => 0x201D, 0x95 => 0x2022,
        0x96 => 0x2013, 0x97 => 0x2014, 0x98 => 0x02DC, 0x99 => 0x2122, 0x9A => 0x0161, 0x9B => 0x203A,
        0x9C => 0x0153, 0x9E => 0x017E, 0x9F => 0x0178,
    ];

    /**
     * @return array{0: string, 1: string} the text in UTF-8 without its mark, and the encoding it was in
     *
     * @throws StatementRefused ENCODING
     */
    public static function decode(string $bytes): array
    {
        if (str_starts_with($bytes, "\xFF\xFE\x00\x00") || str_starts_with($bytes, "\x00\x00\xFE\xFF")) {
            throw self::refused('UTF-32');
        }

        if (str_starts_with($bytes, "\xEF\xBB\xBF")) {
            return [self::utf8(substr($bytes, 3)), self::UTF_8];
        }

        if (str_starts_with($bytes, "\xFF\xFE") || str_starts_with($bytes, "\xFE\xFF")) {
            return [self::fromUtf16(substr($bytes, 2), $bytes[0] === "\xFF" ? 'v' : 'n'), self::UTF_16];
        }

        // Every other byte zero: UTF-16 whose mark is missing, so which way round it is would be a guess.
        $start = substr($bytes, 0, 200);

        if (strlen($start) >= 4 && substr_count($start, "\0") >= intdiv(strlen($start), 3) && preg_match('/^(?:[^\0]\0)+[^\0]?$|^(?:\0[^\0])+\0?$/s', $start) === 1) {
            throw self::refused('UTF-16 without its mark');
        }

        $named = self::namedByTheHeader($bytes);
        $ascii = preg_match('/[\x80-\xFF]/', $bytes) !== 1;

        if ($named !== null) {
            $family = self::family($named);

            return match (true) {
                $family === null => throw self::refused($named),
                // Every encoding with a family agrees on these bytes.
                $ascii => [$bytes, self::UTF_8],
                $family === self::UTF_8 => [self::utf8($bytes), self::UTF_8],
                // Banks write UTF-8 under a header that says 1252. Text in Windows-1252 that is also valid
                // UTF-8 would be accented capitals each followed by a sign, which no bank writes.
                $family === self::WINDOWS_1252 => preg_match('//u', $bytes) === 1 ? [$bytes, self::UTF_8] : [self::fromWindows1252($bytes), self::WINDOWS_1252],
                default => throw self::refused($named),
            };
        }

        return $ascii || preg_match('//u', $bytes) === 1
            ? [$bytes, self::UTF_8]
            : [self::fromWindows1252($bytes), self::WINDOWS_1252];
    }

    /** A character by its number, in UTF-8; null for a number that is no character. */
    public static function character(int $code): ?string
    {
        return match (true) {
            $code < 0, $code > 0x10FFFF, $code >= 0xD800 && $code <= 0xDFFF => null,
            $code < 0x80 => chr($code),
            $code < 0x800 => chr(0xC0 | $code >> 6).chr(0x80 | $code & 0x3F),
            $code < 0x10000 => chr(0xE0 | $code >> 12).chr(0x80 | $code >> 6 & 0x3F).chr(0x80 | $code & 0x3F),
            default => chr(0xF0 | $code >> 18).chr(0x80 | $code >> 12 & 0x3F).chr(0x80 | $code >> 6 & 0x3F).chr(0x80 | $code & 0x3F),
        };
    }

    /** The encoding an XML declaration or an OFX 1.x header names, or null when it leaves the question open. */
    private static function namedByTheHeader(string $bytes): ?string
    {
        $start = substr($bytes, 0, 2048);

        if (preg_match('/^\s*<\?xml\s[^>]{0,200}?\bencoding\s*=\s*["\']([^"\'<>]{1,40})["\']/i', $start, $match) === 1) {
            return trim($match[1]);
        }

        $body = stripos($start, '<OFX');
        $header = $body === false ? $start : substr($start, 0, $body);

        if (stripos($header, 'OFXHEADER') === false) {
            return null;
        }

        $encoding = preg_match('/\bENCODING\s*:\s*([A-Za-z0-9_\-]{1,40})/i', $header, $match) === 1 ? strtoupper($match[1]) : 'USASCII';
        $charset = preg_match('/\bCHARSET\s*:\s*([A-Za-z0-9_\-]{1,40})/i', $header, $match) === 1 ? strtoupper($match[1]) : 'NONE';

        return match (true) {
            // OFX's own word for Unicode; with no mark, UTF-8 is the only reading left.
            $encoding === 'UNICODE' => self::UTF_8,
            ! in_array($encoding, ['USASCII', 'US-ASCII', 'ASCII', 'NONE'], true) => $encoding,
            $charset === 'NONE' => null,
            default => $charset,
        };
    }

    /** Which of the encodings a name means, 'ascii' for another one that agrees with ASCII, or null. */
    private static function family(string $name): ?string
    {
        $name = str_replace(['_', ' '], '-', strtoupper($name));

        return match (true) {
            in_array($name, ['UTF-8', 'UTF8'], true) => self::UTF_8,
            in_array($name, ['1252', 'WINDOWS-1252', 'CP1252', 'CP-1252'], true) => self::WINDOWS_1252,
            preg_match('/^(?:(?:US-?)?ASCII|(?:ISO-?)?8859-?\d{1,2}|(?:WINDOWS-|CP-?)?125\d)$/', $name) === 1 => 'ascii',
            default => null,
        };
    }

    private static function utf8(string $bytes): string
    {
        return preg_match('//u', $bytes) === 1 ? $bytes : throw self::refused(null);
    }

    private static function fromWindows1252(string $bytes): string
    {
        if (preg_match('/[\x81\x8D\x8F\x90\x9D]/', $bytes) === 1) {
            throw self::refused(null);
        }

        $map = [];

        for ($byte = 0x80; $byte <= 0xFF; $byte++) {
            $code = $byte >= 0xA0 ? $byte : (self::WINDOWS_1252_80_TO_9F[$byte] ?? null);

            if ($code !== null) {
                $map[chr($byte)] = (string) self::character($code);
            }
        }

        return strtr($bytes, $map);
    }

    /** @param  string  $unit  unpack()'s letter for a 16-bit number: v, low byte first, or n, high byte first */
    private static function fromUtf16(string $bytes, string $unit): string
    {
        if (strlen($bytes) % 2 !== 0) {
            throw self::refused(null);
        }

        $text = '';
        $high = null;

        // In pieces, so the numbers of a large file are never all held at once.
        for ($at = 0, $length = strlen($bytes); $at < $length; $at += 8192) {
            foreach ((array) unpack($unit.'*', substr($bytes, $at, 8192)) as $code) {
                if ($high !== null) {
                    if ($code < 0xDC00 || $code > 0xDFFF) {
                        throw self::refused(null);
                    }

                    $code = 0x10000 + (($high - 0xD800) << 10) + ($code - 0xDC00);
                    $high = null;
                } elseif ($code >= 0xD800 && $code <= 0xDBFF) {
                    $high = $code;

                    continue;
                }

                $text .= $code < 0x80 ? chr($code) : (self::character($code) ?? throw self::refused(null));
            }
        }

        return $high === null ? $text : throw self::refused(null);
    }

    private static function refused(?string $name): StatementRefused
    {
        // A name with other bytes in it is a damaged one, and no name to show.
        $name = $name !== null && preg_match('/^[\x20-\x7E]+$/D', $name) === 1 ? $name : null;

        return StatementRefused::because(StatementRefusal::ENCODING, text: $name);
    }
}
