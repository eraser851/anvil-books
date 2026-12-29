<?php

namespace Tests\Unit\Estimates;

use App\Invoicing\InvoiceArithmetic;
use App\Invoicing\InvoiceFigures;
use PHPUnit\Framework\TestCase;

/**
 * The figures of an estimate (section P of the plan for 0.13) are an invoice's,
 * by the same arithmetic. Here are the three that go wrong most easily, with the
 * estimates fixture's numbers: a tax of exactly half a cent, a tax-exempt
 * contact, and tax worked once on the taxable lines together. That the rate is
 * the one in force on the estimate's own date is
 * Tests\Feature\Estimates\EstimateIssuingTest's.
 */
class EstimateFiguresTest extends TestCase
{
    /** @param list<array{string, int, bool}> $lines quantity, unit price, taxable */
    private static function figures(array $lines, bool $exempt, ?int $rate): InvoiceFigures
    {
        return InvoiceArithmetic::figures(array_map(static fn (array $line): array => ['quantity' => $line[0], 'unit_price_minor' => $line[1], 'taxable' => $line[2], 'account_id' => 1], $lines), $exempt, $rate);
    }

    public function test_a_tax_of_exactly_half_a_cent_rounds_up(): void
    {
        // EST-0006: 8.25% of 62.00 is 5.115.
        $figures = self::figures([['1.5000', 8667, false], ['1.0000', 6200, true]], false, 82500);
        $this->assertSame([13001, 6200], $figures->lineAmounts, '1.5 hours at 86.67 are 130.005, and a line is rounded the same way');
        $this->assertSame([19201, 6200, 512, 19713], [$figures->subtotalMinor, $figures->taxableMinor, $figures->taxMinor, $figures->totalMinor]);
        $this->assertSame(527, self::figures([['1.0000', 6200, true]], false, 85000)->taxMinor, 'at the 8.5% of the day it was issued it would be another figure');
    }

    public function test_an_exempt_contact_is_charged_nothing_whatever_the_rate(): void
    {
        // EST-0004.
        $figures = self::figures([['2.0000', 16500, false], ['1.0000', 4000, true]], true, 82500);
        $this->assertSame([37000, 0, 4000, 33000, 0, 37000], [$figures->subtotalMinor, $figures->taxableMinor, $figures->exemptMinor, $figures->nonTaxableMinor, $figures->taxMinor, $figures->totalMinor]);
        $this->assertFalse(self::figures([['1.0000', 4000, true]], true, null)->rateMissing, 'and needs no rate');
    }

    public function test_tax_is_worked_once_on_the_taxable_lines_together(): void
    {
        // EST-0007: two lines of 15.00 at 8.5% are 1.275 each, 1.28 and 1.28 on their own, and 2.55 together.
        $figures = self::figures([['1.0000', 24000, false], ['1.0000', 1500, true], ['1.0000', 1500, true]], false, 85000);
        $this->assertSame([27000, 3000, 255, 27255], [$figures->subtotalMinor, $figures->taxableMinor, $figures->taxMinor, $figures->totalMinor]);
        $this->assertSame(128, self::figures([['1.0000', 1500, true]], false, 85000)->taxMinor);
    }
}
