<?php

namespace App\Search;

use Anvil\Core\AmountException;
use Anvil\Core\AmountParser;
use Anvil\Core\Money;

/**
 * What a person typed in the search box, as the search reads it: the words as
 * the page repeats them, the same words as they are compared (PlainText), and
 * the amount they are, when they are one.
 *
 * It takes anything a browser may send: a list instead of a text is nothing
 * typed, bytes that are not UTF-8 are replaced by the sign for an unknown
 * character, and so nothing is found by them. A text longer than LIMIT is not
 * searched for (isTooLong()).
 */
final readonly class SearchText
{
    /** The most characters searched for: as long as a contact's name may be. */
    public const LIMIT = 200;

    /** @param  Money|null  $amount  without its sign, and never zero */
    private function __construct(public string $typed, public string $plain, public ?Money $amount) {}

    public static function from(mixed $typed): self
    {
        $text = is_string($typed) ? $typed : '';
        // As JSON writes it: bytes that are no character become U+FFFD.
        $text = (string) json_decode((string) json_encode($text, JSON_INVALID_UTF8_SUBSTITUTE));
        $text = trim((string) preg_replace('/[\s\p{Cc}]+/u', ' ', $text));
        $plain = mb_strlen($text, 'UTF-8') > self::LIMIT ? '' : PlainText::of($text);

        return new self($text, $plain, $plain === '' ? null : self::amountIn($text));
    }

    /** Nothing to look for: an empty box, or only marks that stand on no letter. */
    public function isEmpty(): bool
    {
        return $this->plain === '';
    }

    public function isTooLong(): bool
    {
        return mb_strlen($this->typed, 'UTF-8') > self::LIMIT;
    }

    /** What a page writes back in its box. */
    public function shown(): string
    {
        return mb_substr($this->typed, 0, self::LIMIT, 'UTF-8');
    }

    /** Whether a text of the books holds what was typed. */
    public function isIn(?string $text): bool
    {
        return $text !== null && $text !== '' && str_contains(PlainText::of($text), $this->plain);
    }

    /** Whether a text of the books is what was typed, from end to end. */
    public function is(string $text): bool
    {
        return PlainText::of($text) === $this->plain;
    }

    private static function amountIn(string $text): ?Money
    {
        try {
            $amount = AmountParser::parse($text)->abs();
        } catch (AmountException) {
            return null;
        }

        return $amount->isZero() ? null : $amount;
    }
}
