<?php

namespace Tests\Unit\Ledger;

use App\Ledger\Fingerprint;
use PHPUnit\Framework\TestCase;

/**
 * The fingerprint's canonical form (F15): by field name, NULL fields left
 * out, every value as text, with its format version, chained to the previous
 * fingerprint.
 */
class FingerprintTest extends TestCase
{
    /** @return array<string, mixed> */
    private static function entry(): array
    {
        return [
            'id' => 5,
            'number' => 'J-0004',
            'entry_date' => '2026-01-09',
            'kind' => 'journal',
            'source_type' => 'journal_draft',
            'source_id' => 4,
            'source_event' => 'posted',
            'memo' => 'Westbrook Community Choir: three pianos tuned',
            'reverses_entry_id' => null,
            'posted_at' => '2026-01-09 12:00:00',
            'posted_by' => 1,
            'fingerprint' => 'not part of the form',
        ];
    }

    /** @return list<array<string, mixed>> */
    private static function lines(): array
    {
        return [
            ['id' => 20, 'entry_id' => 5, 'line_no' => 1, 'account_id' => 5, 'amount_minor' => 82680, 'contact_id' => 1, 'memo' => null, 'entry_date' => '2026-01-09'],
            ['id' => 21, 'entry_id' => 5, 'line_no' => 2, 'account_id' => 18, 'amount_minor' => -82680, 'contact_id' => null, 'memo' => null, 'entry_date' => '2026-01-09'],
        ];
    }

    public function test_the_canonical_form_carries_its_format_and_leaves_out_nulls_ids_and_the_fingerprint(): void
    {
        $form = json_decode(Fingerprint::canonical(self::entry(), self::lines(), Fingerprint::GENESIS), true);

        $this->assertSame('1', $form['format']);
        $this->assertSame(Fingerprint::GENESIS, $form['previous']);
        $this->assertArrayNotHasKey('id', $form);
        $this->assertArrayNotHasKey('fingerprint', $form);
        $this->assertArrayNotHasKey('reverses_entry_id', $form);
        $this->assertSame(['account_id' => '5', 'amount_minor' => '82680', 'contact_id' => '1', 'line_no' => '1'], $form['lines'][0]);
        $this->assertSame(['account_id' => '18', 'amount_minor' => '-82680', 'line_no' => '2'], $form['lines'][1]);
        $sorted = array_keys($form);
        sort($sorted);
        $this->assertSame($sorted, array_keys($form), 'fields in name order');
    }

    public function test_an_extra_null_field_leaves_the_fingerprint_unchanged_and_a_value_in_it_does_not(): void
    {
        $fingerprint = Fingerprint::of(self::entry(), self::lines(), Fingerprint::GENESIS);

        // A column a later version adds is NULL on every entry posted before it.
        $entry = self::entry() + ['tax_reference' => null];
        $lines = array_map(static fn (array $line): array => $line + ['project_id' => null], self::lines());
        $this->assertSame($fingerprint, Fingerprint::of($entry, $lines, Fingerprint::GENESIS));

        // A value set in it is covered.
        $lines[0]['project_id'] = 7;
        $this->assertNotSame($fingerprint, Fingerprint::of($entry, $lines, Fingerprint::GENESIS));
    }

    public function test_field_order_and_numbers_read_back_as_text_change_nothing(): void
    {
        $fingerprint = Fingerprint::of(self::entry(), self::lines(), Fingerprint::GENESIS);

        // As MySQL or MariaDB may return a row: numbers as strings, columns in another order, lines in another order.
        $text = static fn (mixed $value): mixed => is_int($value) ? (string) $value : $value;
        $entry = array_map($text, array_reverse(self::entry(), true));
        $lines = array_reverse(array_map(static fn (array $line): array => array_reverse(array_map($text, $line), true), self::lines()));

        $this->assertSame($fingerprint, Fingerprint::of($entry, $lines, Fingerprint::GENESIS));
    }

    public function test_every_part_of_the_entry_and_the_previous_fingerprint_counts(): void
    {
        $fingerprint = Fingerprint::of(self::entry(), self::lines(), Fingerprint::GENESIS);

        foreach (['number' => 'J-0005', 'entry_date' => '2026-01-10', 'memo' => 'changed', 'source_id' => 9, 'posted_at' => '2026-01-09 12:00:01', 'kind' => 'opening'] as $field => $value) {
            $entry = self::entry();
            $entry[$field] = $value;
            $this->assertNotSame($fingerprint, Fingerprint::of($entry, self::lines(), Fingerprint::GENESIS), $field);
        }

        $lines = self::lines();
        $lines[1]['amount_minor'] = -82681;
        $this->assertNotSame($fingerprint, Fingerprint::of(self::entry(), $lines, Fingerprint::GENESIS), 'a line\'s amount');
        $this->assertNotSame($fingerprint, Fingerprint::of(self::entry(), array_slice(self::lines(), 0, 1), Fingerprint::GENESIS), 'a line taken away');
        $this->assertNotSame($fingerprint, Fingerprint::of(self::entry(), self::lines(), str_repeat('f', 64)), 'the previous fingerprint');

        // The id and the copied line date are not part of it: an export and import keeps ids, and the check compares the dates itself.
        $entry = self::entry();
        $entry['id'] = 99;
        $this->assertSame($fingerprint, Fingerprint::of($entry, self::lines(), Fingerprint::GENESIS));
        $this->assertSame(64, strlen($fingerprint));
    }
}
