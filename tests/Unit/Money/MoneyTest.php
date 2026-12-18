<?php

namespace Tests\Unit\Money;

use Anvil\Core\AmountException;
use Anvil\Core\Currency;
use Anvil\Core\Money;
use Brick\Math\BigDecimal;
use Brick\Math\BigInteger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The shared money type (Anvil\Core\Money): exact amounts in whole minor units,
 * held by brick/math, never a float, never rounded silently.
 */
class MoneyTest extends TestCase
{
    protected function tearDown(): void
    {
        Currency::currencyFrom(null);

        parent::tearDown();
    }

    public function test_amounts_are_exact_and_stored_as_whole_cents(): void
    {
        $sum = Money::of('0.10')->plus(Money::of('0.20'));

        $this->assertSame('0.30', $sum->toPlainString());
        $this->assertSame(30, $sum->minor());
        $this->assertSame('-1284.57', Money::ofMinor(-128457)->toPlainString());
        $this->assertSame('3046.32', Money::sum([Money::of('2500'), Money::of('546.32')])->toPlainString());
        $this->assertSame('12.00', Money::of(12)->toPlainString());
        $this->assertSame('12.50', Money::of('12.5')->toPlainString());
        $this->assertSame('12.50', Money::of(BigDecimal::of('12.5'))->toPlainString());
    }

    public function test_adding_a_tenth_ten_times_is_exactly_one(): void
    {
        $total = Money::sum(array_fill(0, 10, Money::of('0.10')));

        $this->assertTrue($total->equals(Money::of('1')));
        $this->assertSame(100, $total->minor());
    }

    public function test_an_amount_with_more_digits_than_the_currency_has_is_refused_not_rounded(): void
    {
        $this->expectException(AmountException::class);
        $this->expectExceptionMessage('"12.345" has more than 2 digits after the decimal point.');

        Money::of('12.345');
    }

    public function test_trailing_zeros_beyond_the_currency_are_not_a_fraction_of_a_cent(): void
    {
        $this->assertSame(1234, Money::of('12.3400')->minor());
    }

    /** @return array<string, array{int|string}> */
    public static function notAmounts(): array
    {
        return [
            'a word' => ['twelve'],
            'empty' => [''],
            'two points' => ['1.2.3'],
            'a comma' => ['1,234.00'],
            'exponent with a fraction of a cent' => ['1.23456e2'],
        ];
    }

    #[DataProvider('notAmounts')]
    public function test_what_is_not_a_plain_amount_is_refused(int|string $amount): void
    {
        $this->expectException(AmountException::class);

        Money::of($amount);
    }

    public function test_whole_minor_units_may_come_back_from_a_database_as_text(): void
    {
        // A SUM is an integer from SQLite and a decimal string from MySQL and MariaDB.
        $this->assertSame(128457, Money::ofMinor('128457')->minor());
        $this->assertSame(-128457, Money::ofMinor('-128457')->minor());
        $this->assertSame(128457, Money::ofMinor('128457.0000')->minor());
        $this->assertSame(5, Money::ofMinor(BigInteger::of(5))->minor());
    }

    public function test_a_fraction_of_a_minor_unit_is_refused(): void
    {
        $this->expectException(AmountException::class);
        $this->expectExceptionMessage('is not a whole number of the smallest unit');

        Money::ofMinor('128457.5');
    }

    public function test_what_does_not_fit_a_64_bit_column_is_refused(): void
    {
        $this->assertSame(PHP_INT_MAX, Money::ofMinor('9223372036854775807')->minor());
        $this->assertSame(PHP_INT_MIN, Money::ofMinor('-9223372036854775808')->minor());

        foreach (['9223372036854775808', '-9223372036854775809'] as $tooLarge) {
            try {
                Money::ofMinor($tooLarge);
                $this->fail("{$tooLarge} should have been refused.");
            } catch (AmountException $e) {
                $this->assertSame('The amount is too large to store.', $e->getMessage());
            }
        }

        $this->expectException(AmountException::class);
        Money::of('92233720368547758.08');
    }

    public function test_a_sum_that_outgrows_64_bits_says_so_when_it_is_stored(): void
    {
        $big = Money::ofMinor(PHP_INT_MAX);
        $sum = $big->plus(Money::ofMinor(1));

        $this->assertSame('9223372036854775808', (string) $sum->minorBig());

        $this->expectException(AmountException::class);
        $this->expectExceptionMessage('too large to store');
        $sum->minor();
    }

    public function test_negative_amounts(): void
    {
        $amount = Money::of('-86.43');

        $this->assertTrue($amount->isNegative());
        $this->assertFalse($amount->isPositive());
        $this->assertSame(-8643, $amount->minor());
        $this->assertSame('86.43', $amount->abs()->toPlainString());
        $this->assertSame('86.43', $amount->negated()->toPlainString());
        $this->assertTrue(Money::of('-0.00')->isZero());
        $this->assertSame('0.00', Money::of('-0')->toPlainString());
        $this->assertSame(-1, $amount->compareTo(Money::zero()));
        $this->assertSame('-86.43', Money::of('10')->minus(Money::of('96.43'))->toPlainString());
    }

    public function test_formats(): void
    {
        $this->assertSame('$1,234.56', Money::of('1234.56')->format());
        $this->assertSame("\u{2212}\$1,234.56", Money::of('-1234.56')->format());
        $this->assertSame('+$3,184.22', Money::of('3184.22')->formatSigned());
        $this->assertSame("\u{2212}\$86.43", Money::of('-86.43')->formatSigned());
        $this->assertSame('$0.00', Money::zero()->formatSigned());
        $this->assertSame('$500.00', Money::of('-500')->formatUnsigned());
        $this->assertSame('($1,284.37)', Money::of('-1284.37')->formatBracketed());
        $this->assertSame('$1,284.37', Money::of('1284.37')->formatBracketed());
        $this->assertSame('1,234,567.89', Money::of('-1234567.89')->plain());
        $this->assertSame('999.00', Money::of('999')->plain());
        $this->assertSame('"-12.50"', json_encode(Money::of('-12.5')));
        $this->assertSame('-12.50', (string) Money::of('-12.5'));
    }

    public function test_currencies_with_no_digits_or_three_digits_after_the_point(): void
    {
        $yen = Currency::of('JPY');
        $dinar = Currency::of('KWD');

        $this->assertSame(1234, Money::of('1234', $yen)->minor());
        $this->assertSame('¥1,234', Money::ofMinor(1234, $yen)->format());
        $this->assertSame(1234567, Money::of('1234.567', $dinar)->minor());
        $this->assertSame('KWD 1,234.567', Money::ofMinor(1234567, $dinar)->format());
        $this->assertSame('1.500', Money::of('1.5', $dinar)->toPlainString());

        try {
            Money::of('12.5', $yen);
            $this->fail('A fraction of a yen should be refused.');
        } catch (AmountException $e) {
            $this->assertSame('"12.5" has more than 0 digits after the decimal point.', $e->getMessage());
        }

        $this->expectException(AmountException::class);
        $this->expectExceptionMessage('more than 3 digits');
        Money::of('1.2345', $dinar);
    }

    public function test_amounts_in_different_currencies_are_never_added_or_compared(): void
    {
        $dollars = Money::of('1');
        $euros = Money::of('1', Currency::of('EUR'));

        $this->assertFalse($dollars->equals($euros));

        foreach ([fn () => $dollars->plus($euros), fn () => $dollars->minus($euros), fn () => $dollars->compareTo($euros), fn () => Money::sum([$dollars, $euros])] as $call) {
            try {
                $call();
                $this->fail('Different currencies should be refused.');
            } catch (AmountException $e) {
                $this->assertStringContainsString('USD and one in EUR', $e->getMessage());
            }
        }
    }

    public function test_the_install_currency_comes_from_its_source_and_is_us_dollars_without_one(): void
    {
        $this->assertSame('USD', Money::zero()->currency()->code);

        Currency::currencyFrom(static fn (): ?string => 'jpy');
        $this->assertSame('JPY', Money::of('5')->currency()->code);
        $this->assertSame(5, Money::of('5')->minor());

        Currency::currencyFrom(static fn (): ?string => 'not a code');
        $this->assertSame('USD', Currency::current()->code);

        Currency::currencyFrom(static fn (): ?string => throw new \RuntimeException('unreadable'));
        $this->assertSame('USD', Currency::current()->code);
    }

    public function test_an_empty_sum_is_zero_in_the_named_currency(): void
    {
        $this->assertSame('0.00', Money::sum([])->toPlainString());
        $this->assertSame('KWD', Money::sum([], Currency::of('KWD'))->currency()->code);
        $this->assertSame('0.000', Money::sum([], Currency::of('KWD'))->toPlainString());
    }

    /**
     * The written rule for splitting an amount (largest remainder, ties to the
     * earlier share).
     *
     * @return array<string, array{string, list<int|string>, list<string>}>
     */
    public static function allocations(): array
    {
        return [
            'three equal shares of a dollar: the extra cent to the first' => ['1.00', [1, 1, 1], ['0.34', '0.33', '0.33']],
            'two cents over three: the earlier shares first' => ['0.02', [1, 1, 1], ['0.01', '0.01', '0.00']],
            'by weight, the largest remainder wins' => ['10.00', [1, 2, 4], ['1.43', '2.86', '5.71']],
            'exact shares need no rounding' => ['90.00', [1, 2], ['30.00', '60.00']],
            'a zero weight gets nothing' => ['5.00', [0, 1, 1], ['0.00', '2.50', '2.50']],
            'a tax over three parts lines' => ['3.20', [1500, 2000, 500], ['1.20', '1.60', '0.40']],
            'a minus amount: the same shares, minus' => ['-1.00', [1, 1, 1], ['-0.34', '-0.33', '-0.33']],
            'zero' => ['0.00', [3, 1], ['0.00', '0.00']],
            'one share takes it all' => ['7.77', [5], ['7.77']],
            'weights as text' => ['1.00', ['1', '2'], ['0.33', '0.67']],
        ];
    }

    /**
     * @param  list<int|string>  $weights
     * @param  list<string>  $shares
     */
    #[DataProvider('allocations')]
    public function test_an_amount_is_split_into_whole_cents_that_add_up_exactly(string $amount, array $weights, array $shares): void
    {
        $result = Money::of($amount)->allocate($weights);

        $this->assertSame($shares, array_map(static fn (Money $share): string => $share->toPlainString(), $result));
        $this->assertTrue(Money::sum($result)->equals(Money::of($amount)));
    }

    public function test_allocation_in_yen_works_in_whole_yen(): void
    {
        $yen = Currency::of('JPY');
        $shares = Money::of('100', $yen)->allocate([1, 1, 1]);

        $this->assertSame(['34', '33', '33'], array_map('strval', $shares));
    }

    public function test_allocation_refuses_weights_it_cannot_use(): void
    {
        foreach ([[], [0, 0], [1, -1], ['half']] as $weights) {
            try {
                Money::of('1')->allocate($weights);
                $this->fail('These weights should be refused: '.json_encode($weights));
            } catch (AmountException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
