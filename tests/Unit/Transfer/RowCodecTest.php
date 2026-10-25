<?php

namespace Tests\Unit\Transfer;

use Anvil\Platform\Transfer\RowCodec;
use Anvil\Platform\Transfer\TransferException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * One row as one line of a .jsonl file, and back.
 */
class RowCodecTest extends TestCase
{
    private function codec(): RowCodec
    {
        return new RowCodec('items', ['id', 'code', 'amount', 'note']);
    }

    public function test_every_value_is_written_as_text_exactly_as_the_database_returned_it(): void
    {
        $line = $this->codec()->encode(['id' => 12, 'code' => '0012', 'amount' => '1.50', 'note' => null]);

        $this->assertSame('{"id":"12","code":"0012","amount":"1.50","note":null}', $line);
        $this->assertSame(['id' => '12', 'code' => '0012', 'amount' => '1.50', 'note' => null], $this->codec()->decode($line, 1));
    }

    public function test_columns_are_written_in_the_order_of_the_manifest_whatever_the_order_of_the_row(): void
    {
        $line = $this->codec()->encode(['note' => 'n', 'amount' => '2', 'code' => 'c', 'id' => 1]);

        $this->assertSame('{"id":"1","code":"c","amount":"2","note":"n"}', $line);
    }

    public function test_a_float_is_written_with_enough_digits_to_read_back_as_the_same_float(): void
    {
        $line = $this->codec()->encode(['id' => 1, 'code' => 'c', 'amount' => 0.1 + 0.2, 'note' => 1.0E+20]);
        $row = $this->codec()->decode($line, 1);

        $this->assertSame(0.1 + 0.2, (float) $row['amount']);
        $this->assertSame(1.0E+20, (float) $row['note']);
    }

    public function test_a_boolean_becomes_one_or_zero(): void
    {
        $this->assertSame('{"id":"1","code":"0","amount":null,"note":null}', $this->codec()->encode(['id' => true, 'code' => false, 'amount' => null, 'note' => null]));
    }

    public function test_a_line_never_contains_a_line_break_whatever_the_text_holds(): void
    {
        $text = "one\ntwo\r\nthree\u{2028}four\u{2029}five\x0b\x0c";
        $line = $this->codec()->encode(['id' => 1, 'code' => $text, 'amount' => '1', 'note' => null]);

        $this->assertStringNotContainsString("\n", $line);
        $this->assertStringNotContainsString("\r", $line);
        $this->assertSame($text, $this->codec()->decode($line, 1)['code']);
    }

    public function test_slashes_and_unicode_are_left_readable(): void
    {
        $line = $this->codec()->encode(['id' => 1, 'code' => 'a/b', 'amount' => '1', 'note' => 'Zoë 日本語 😀']);

        $this->assertStringContainsString('"a/b"', $line);
        $this->assertStringContainsString('Zoë 日本語 😀', $line);
    }

    public function test_columns_named_like_numbers_still_make_an_object(): void
    {
        $codec = new RowCodec('odd', ['0', '1']);
        $line = $codec->encode(['0' => 'a', '1' => 'b']);

        $this->assertSame('{"0":"a","1":"b"}', $line);
        $this->assertSame(['0' => 'a', '1' => 'b'], $codec->decode($line, 1));
    }

    public function test_bytes_in_a_binary_column_are_written_as_base64_and_come_back_as_bytes(): void
    {
        $codec = new RowCodec('files', ['id', 'data'], ['data']);
        $bytes = "\xff\xfe\x00\x80\xc3";

        $line = $codec->encode(['id' => 1, 'data' => $bytes]);

        $this->assertSame('{"id":"1","data":"'.base64_encode($bytes).'"}', $line);
        $this->assertSame(bin2hex($bytes), bin2hex((string) $codec->decode($line, 1)['data']));
    }

    public function test_a_null_in_a_binary_column_stays_null(): void
    {
        $codec = new RowCodec('files', ['id', 'data'], ['data']);

        $this->assertSame(['id' => '1', 'data' => null], $codec->decode($codec->encode(['id' => 1, 'data' => null]), 1));
    }

    public function test_text_that_is_not_valid_utf8_is_refused_by_name_and_never_changed(): void
    {
        try {
            $this->codec()->encode(['id' => 1, 'code' => "bad \xff bytes", 'amount' => '1', 'note' => null]);
            $this->fail('The text was accepted.');
        } catch (TransferException $exception) {
            $this->assertStringContainsString('The column "code" in the table "items"', $exception->getMessage());
            $this->assertStringNotContainsString('bad', $exception->getMessage());
        }
    }

    /** @return array<string, array{0: string}> */
    public static function linesThatAreNotRows(): array
    {
        return [
            'not JSON' => ['not json'],
            'a list' => ['["1","c","1",null]'],
            'a number' => ['12'],
            'a column missing' => ['{"id":"1","code":"c","amount":"1"}'],
            'an extra column' => ['{"id":"1","code":"c","amount":"1","note":null,"more":"x"}'],
            'columns in another order' => ['{"code":"c","id":"1","amount":"1","note":null}'],
            'a JSON number as a value' => ['{"id":1,"code":"c","amount":"1","note":null}'],
            'a boolean as a value' => ['{"id":"1","code":true,"amount":"1","note":null}'],
            'a nested value' => ['{"id":"1","code":["x"],"amount":"1","note":null}'],
            'an empty line' => [''],
        ];
    }

    #[DataProvider('linesThatAreNotRows')]
    public function test_a_line_that_is_not_a_row_of_the_table_is_refused_with_its_number(string $line): void
    {
        try {
            $this->codec()->decode($line, 7);
            $this->fail('The line was accepted.');
        } catch (TransferException $exception) {
            $this->assertStringContainsString('Row 7 of the table "items"', $exception->getMessage());
            $this->assertStringContainsString('Nothing was imported.', $exception->getMessage());
        }
    }

    public function test_base64_that_is_not_base64_is_refused(): void
    {
        $codec = new RowCodec('files', ['id', 'data'], ['data']);

        $this->expectException(TransferException::class);
        $this->expectExceptionMessage('not valid base64');

        $codec->decode('{"id":"1","data":"!!! not base64 !!!"}', 3);
    }

    public function test_text_turns_what_a_driver_returns_into_a_string_or_null(): void
    {
        $this->assertNull(RowCodec::text(null));
        $this->assertSame('abc', RowCodec::text('abc'));
        $this->assertSame('', RowCodec::text(''));
        $this->assertSame('-5', RowCodec::text(-5));
        $this->assertSame('9223372036854775807', RowCodec::text(PHP_INT_MAX));
        $this->assertSame('1', RowCodec::text(true));
        $this->assertSame('0', RowCodec::text(false));
    }

    public function test_a_value_of_a_kind_a_database_never_returns_is_refused(): void
    {
        $this->expectException(TransferException::class);

        RowCodec::text(['not', 'a', 'scalar']);
    }
}
