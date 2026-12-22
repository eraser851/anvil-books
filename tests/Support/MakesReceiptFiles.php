<?php

namespace Tests\Support;

/**
 * Files to keep as receipts, made on the spot: a small PDF with its own words,
 * and a phone photo that says where it was taken (drawn with gd; see
 * MakesPhonePhotos). Nothing here starts another program, and no file that
 * does may hold these bytes: a test of two processes asks for them here.
 */
trait MakesReceiptFiles
{
    use MakesPhonePhotos;

    /** What the photo's hidden data says, to look for in what is stored. */
    protected const PLACE = 'taken at 41.88 north, 87.63 west';

    /** A PDF by its first bytes, as long as asked (the words and its frame at least). */
    protected function receiptPdf(string $words = 'Parts receipt', int $size = 0): string
    {
        return str_pad("%PDF-1.4\n% {$words}\n", max(0, $size - 6))."%%EOF\n";
    }

    /** A photo held sideways, with the camera's name and the place it was taken in it. */
    protected function receiptPhoto(int $size = 0): string
    {
        $photo = $this->withJpegSegment($this->withOrientation($this->quarteredJpeg(), 6), 0xFE, self::PLACE);

        return str_pad($photo, $size, self::PLACE);
    }
}
