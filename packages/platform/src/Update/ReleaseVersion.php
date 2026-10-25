<?php

namespace Anvil\Platform\Update;

/**
 * A release version, as Semantic Versioning 2.0.0 writes it: MAJOR.MINOR.PATCH,
 * then optionally "-" and a pre-release label of dot-separated parts, then
 * optionally "+" and build details. "0.3.0", "0.3.1-beta.2" and
 * "1.0.0-rc.1+build.7" are versions; "v0.3.0", "0.3", "01.2.3" and "trial-abc"
 * are not.
 *
 * The updater compares versions to refuse a downgrade or the same version again,
 * so the order has to be exact and predictable. PHP's version_compare() is not
 * that: it treats some words ("alpha", "beta", "RC", "pl", "dev") specially and
 * others not at all. This follows the specification's precedence rules:
 *
 *  - MAJOR, MINOR and PATCH compare as numbers;
 *  - a version with a pre-release label comes before the same version without
 *    one (1.0.0-rc.1 < 1.0.0);
 *  - pre-release labels compare part by part: numbers as numbers, words in
 *    ASCII order, a number before a word, and a shorter label before a longer
 *    one that it starts (1.0.0-alpha < 1.0.0-alpha.1);
 *  - build details are ignored (1.0.0+a equals 1.0.0+b in order).
 */
final class ReleaseVersion
{
    private const PATTERN = '/^(0|[1-9]\d{0,8})\.(0|[1-9]\d{0,8})\.(0|[1-9]\d{0,8})(?:-((?:0|[1-9]\d{0,8}|\d*[A-Za-z-][0-9A-Za-z-]*)(?:\.(?:0|[1-9]\d{0,8}|\d*[A-Za-z-][0-9A-Za-z-]*))*))?(?:\+([0-9A-Za-z-]+(?:\.[0-9A-Za-z-]+)*))?$/D';

    /**
     * @param  list<string>  $preRelease  the parts of the pre-release label, empty for a release
     */
    private function __construct(
        public readonly string $text,
        public readonly int $major,
        public readonly int $minor,
        public readonly int $patch,
        public readonly array $preRelease,
    ) {}

    /** The version, or null when the text is not a version (or is longer than 64 characters). */
    public static function parse(string $text): ?self
    {
        if (strlen($text) > 64 || preg_match(self::PATTERN, $text, $match) !== 1) {
            return null;
        }

        $label = $match[4] ?? '';

        return new self(
            $text,
            (int) $match[1],
            (int) $match[2],
            (int) $match[3],
            $label === '' ? [] : explode('.', $label),
        );
    }

    /** Whether the text is a version. */
    public static function isValid(string $text): bool
    {
        return self::parse($text) !== null;
    }

    /** Whether this is a pre-release (it has a label after "-"). */
    public function isPreRelease(): bool
    {
        return $this->preRelease !== [];
    }

    /** Less than zero when this comes before $other, zero when they are equal in order, more than zero after. */
    public function compare(self $other): int
    {
        $numbers = [$this->major, $this->minor, $this->patch] <=> [$other->major, $other->minor, $other->patch];

        if ($numbers !== 0) {
            return $numbers;
        }

        // A release comes after its own pre-releases.
        if ($this->preRelease === [] || $other->preRelease === []) {
            return ($this->preRelease === []) <=> ($other->preRelease === []);
        }

        $count = min(count($this->preRelease), count($other->preRelease));

        for ($i = 0; $i < $count; $i++) {
            $order = self::compareParts($this->preRelease[$i], $other->preRelease[$i]);

            if ($order !== 0) {
                return $order;
            }
        }

        return count($this->preRelease) <=> count($other->preRelease);
    }

    public function isNewerThan(self $other): bool
    {
        return $this->compare($other) > 0;
    }

    private static function compareParts(string $a, string $b): int
    {
        $aNumber = ctype_digit($a);
        $bNumber = ctype_digit($b);

        if ($aNumber && $bNumber) {
            return (int) $a <=> (int) $b;
        }

        // A number comes before a word.
        if ($aNumber !== $bNumber) {
            return $aNumber ? -1 : 1;
        }

        return strcmp($a, $b) <=> 0;
    }
}
