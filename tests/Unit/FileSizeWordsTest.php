<?php

namespace Tests\Unit;

use App\Http\Books\Figures;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** A file's size as the pages say it. */
class FileSizeWordsTest extends TestCase
{
    #[DataProvider('sizes')]
    public function test_a_size_is_said_in_round_figures(int $bytes, string $words): void
    {
        $this->assertSame($words, Figures::fileSize($bytes));
    }

    /** @return array<string, array{int, string}> */
    public static function sizes(): array
    {
        return [
            'one byte' => [1, '1 byte'],
            'under a kilobyte' => [1023, '1,023 bytes'],
            'a kilobyte' => [1024, '1 KB'],
            'a receipt' => [48213, '47 KB'],
            'under a megabyte' => [1048575, '1,023 KB'],
            'a megabyte' => [1048576, '1 MB'],
            'a photo' => [1572864, '1.5 MB'],
        ];
    }
}
