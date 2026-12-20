<?php

namespace App\Http\Sales;

use App\Http\Books\Problems;
use App\Ledger\Dates;
use Illuminate\Http\Request;

/**
 * The dates a reading page is asked for (Receivables, a statement, the sales
 * tax summary): each from the address, or its default when it is not given.
 * A date that cannot be read, or a "from" after a "to", is said in a plain
 * sentence on the page's own form, never an error page; the page then shows
 * its form with what was typed and no figures.
 */
final class ReadingDates
{
    /**
     * The date asked for under a name: the default when none is given, or
     * null (with the sentence on its field) when it is not a date.
     */
    public static function one(Request $request, string $name, string $default, string $label, string $field, Problems $problems): ?string
    {
        $typed = self::typed($request, $name);

        if ($typed === null) {
            return $default;
        }

        if (Dates::isDate($typed)) {
            return $typed;
        }

        $problems->add("{$label} isn't a date Anvil Books can read. Choose a date, such as ".Dates::words($default).'.', $field);

        return null;
    }

    /**
     * From and to: each read as one() reads it, then a "from" after the
     * "to" said on the "from" field.
     *
     * @return array{0: string|null, 1: string|null}
     */
    public static function between(Request $request, string $defaultFrom, string $defaultTo, string $fromField, string $toField, Problems $problems): array
    {
        $from = self::one($request, 'from', $defaultFrom, '"From"', $fromField, $problems);
        $to = self::one($request, 'to', $defaultTo, '"To"', $toField, $problems);

        if ($from !== null && $to !== null && $from > $to) {
            $problems->add('"From" is after "To": '.Dates::words($from).' comes after '.Dates::words($to).'. Choose a "from" on or before the "to".', $fromField);

            return [null, null];
        }

        return [$from, $to];
    }

    /** What was typed under the name, trimmed, or null when nothing was. */
    public static function typed(Request $request, string $name): ?string
    {
        $value = $request->query($name);

        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        return trim($value);
    }

    /** What to show back in a date field: what was typed, or the date used. */
    public static function shown(Request $request, string $name, ?string $used): string
    {
        return self::typed($request, $name) ?? (string) $used;
    }
}
