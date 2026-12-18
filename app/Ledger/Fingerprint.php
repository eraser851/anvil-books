<?php

namespace App\Ledger;

/**
 * The tamper-evidence chain (the framework plan's F15): each posted entry
 * stores a SHA-256 over a canonical form of itself, its lines and the
 * previous entry's fingerprint. Changing any of them outside the app, or
 * taking an entry away, breaks the chain from there on, and
 * `php artisan anvil:ledger:check` names where. It is evidence, not a lock.
 *
 * The canonical form is built from the stored row by field name, so it reads
 * the same whatever order the columns come in and whatever engine returns
 * them:
 *  - every field of the entry except its id, its own fingerprint and the
 *    previous fingerprint (which is added under "previous"), and every field
 *    of each line except its id, its entry's id and the copied entry date;
 *  - a field that is NULL is left out, so a column added by a later version
 *    changes no fingerprint of an entry posted before it (the column is NULL
 *    there), while a value set in it is covered from then on;
 *  - every value is written as text (an engine may return a number as text),
 *    the fields sorted by name, the lines in line order, as compact JSON;
 *  - the form carries its format version ("format": "1").
 * The first entry's previous fingerprint is 64 zeros.
 */
final class Fingerprint
{
    public const FORMAT = '1';

    public const GENESIS = '0000000000000000000000000000000000000000000000000000000000000000';

    /** Entry fields that are not part of the canonical form. */
    private const ENTRY_LEFT_OUT = ['id', 'fingerprint'];

    /** Line fields that are not part of the canonical form. */
    private const LINE_LEFT_OUT = ['id', 'entry_id', 'entry_date'];

    /**
     * The fingerprint of an entry as stored.
     *
     * @param  array<string, mixed>  $entry  the entry's row (any extra or missing NULL field changes nothing)
     * @param  iterable<array<string, mixed>>  $lines  its lines' rows
     */
    public static function of(array $entry, iterable $lines, string $previous): string
    {
        return hash('sha256', self::canonical($entry, $lines, $previous));
    }

    /**
     * @param  array<string, mixed>  $entry
     * @param  iterable<array<string, mixed>>  $lines
     */
    public static function canonical(array $entry, iterable $lines, string $previous): string
    {
        $form = self::fields($entry, self::ENTRY_LEFT_OUT);

        $canonicalLines = [];

        foreach ($lines as $line) {
            $canonicalLines[] = self::fields($line, self::LINE_LEFT_OUT);
        }

        usort($canonicalLines, static fn (array $a, array $b): int => (int) ($a['line_no'] ?? 0) <=> (int) ($b['line_no'] ?? 0));

        $form['format'] = self::FORMAT;
        $form['lines'] = $canonicalLines;
        $form['previous'] = $previous;
        ksort($form);

        return json_encode($form, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  list<string>  $leftOut
     * @return array<string, string>
     */
    private static function fields(array $row, array $leftOut): array
    {
        $fields = [];

        foreach ($row as $name => $value) {
            if ($value === null || in_array($name, $leftOut, true)) {
                continue;
            }

            if (is_bool($value)) {
                $value = $value ? '1' : '0';
            } elseif ($value instanceof \DateTimeInterface) {
                $value = $value->format('Y-m-d H:i:s');
            } elseif (! is_scalar($value)) {
                throw new \InvalidArgumentException("The field {$name} cannot be fingerprinted: it is not a plain value.");
            }

            $fields[(string) $name] = (string) $value;
        }

        ksort($fields);

        return $fields;
    }
}
