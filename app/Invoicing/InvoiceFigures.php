<?php

namespace App\Invoicing;

/**
 * An invoice's figures as InvoiceArithmetic works them out, in whole cents.
 * lineAmounts follows the lines' order (null for a line with no quantity or
 * no unit price yet); byAccount is each account's lines added up, by account
 * id. taxableLinesMinor is what the taxable lines add up to before an
 * exemption (it is exemptMinor for an exempt customer, taxableMinor for any
 * other). When tooLarge is true an amount is beyond what is kept and every
 * figure reads as 0.
 */
final readonly class InvoiceFigures
{
    /**
     * @param  list<int|null>  $lineAmounts
     * @param  array<int, int>  $byAccount
     */
    public function __construct(
        public array $lineAmounts,
        public int $subtotalMinor,
        public int $taxableMinor,
        public int $exemptMinor,
        public int $nonTaxableMinor,
        public int $taxableLinesMinor,
        public int $taxMinor,
        public int $totalMinor,
        public array $byAccount,
        public ?int $rateMillionths,
        public bool $complete,
        public bool $rateMissing,
        public bool $tooLarge,
    ) {}
}
