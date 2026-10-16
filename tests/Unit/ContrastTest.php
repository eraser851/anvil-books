<?php

namespace Tests\Unit;

use Anvil\Ui\Contrast;
use Anvil\Ui\TokensCss;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class ContrastTest extends TestCase
{
    public function test_black_on_white_is_twenty_one_to_one_in_both_directions(): void
    {
        $this->assertEqualsWithDelta(21.0, Contrast::ratio('#000000', '#ffffff'), 1e-9);
        $this->assertEqualsWithDelta(21.0, Contrast::ratio('#ffffff', '#000000'), 1e-9);
    }

    public function test_identical_colors_are_one_to_one(): void
    {
        $this->assertEqualsWithDelta(1.0, Contrast::ratio('#1d5fbf', '#1d5fbf'), 1e-9);
    }

    public function test_known_ratios_match_published_values(): void
    {
        // #767676 is the lightest gray that passes 4.5:1 on white.
        $this->assertEqualsWithDelta(4.54, Contrast::ratio('#767676', '#ffffff'), 0.01);
        $this->assertTrue(Contrast::meets('#767676', '#ffffff', 4.5));
        $this->assertFalse(Contrast::meets('#777777', '#ffffff', 4.5));
    }

    public function test_the_check_list_has_the_sixteen_required_pairs(): void
    {
        $this->assertCount(16, Contrast::CHECKS);

        $expected = [
            'ink on paper 7', 'ink on surface 7', 'muted on paper 4.5', 'muted on surface 4.5',
            'heading on paper 4.5', 'accent on paper 4.5', 'accent on surface 4.5',
            'accent-ink on accent 4.5', 'ink on accent-soft 4.5', 'accent on accent-soft 4.5',
            'sidebar-ink on sidebar 7', 'sidebar-muted on sidebar 4.5', 'sidebar-ink on sidebar-active 4.5',
            'success on paper 4.5', 'warning on paper 4.5', 'danger on paper 4.5',
        ];

        $actual = array_map(
            static fn (array $check): string => $check[0].' on '.$check[1].' '.rtrim(rtrim(number_format($check[2], 1), '0'), '.'),
            Contrast::CHECKS,
        );

        $this->assertSame($expected, $actual);
    }

    public function test_a_passing_palette_has_no_failures(): void
    {
        $harbor = TokensCss::palettes()['harbor']['light'];

        $this->assertSame([], Contrast::failures($harbor));
        $this->assertTrue(Contrast::passes($harbor));
    }

    public function test_a_failing_pair_is_reported_by_name_with_its_ratio(): void
    {
        $tokens = TokensCss::palettes()['harbor']['light'];
        $tokens['muted'] = '#cccccc';

        $failures = Contrast::failures($tokens);
        $labels = array_map(static fn ($result): string => $result->label(), $failures);

        $this->assertSame(['muted on paper', 'muted on surface'], $labels);
        $this->assertLessThan(4.5, $failures[0]->ratio);
        $this->assertSame(4.5, $failures[0]->minimum);
        $this->assertFalse($failures[0]->passed());
    }

    public function test_the_lowest_pair_is_the_one_with_the_smallest_ratio(): void
    {
        $harbor = TokensCss::palettes()['harbor']['light'];
        $lowest = Contrast::lowest(Contrast::check($harbor));

        $this->assertSame('accent on accent-soft', $lowest->label());
    }

    public function test_body_text_is_ink_on_paper(): void
    {
        $this->assertEqualsWithDelta(16.4, Contrast::bodyText(TokensCss::palettes()['harbor']['light']), 0.05);
    }

    public function test_a_missing_token_is_an_error_not_a_pass(): void
    {
        $tokens = TokensCss::palettes()['harbor']['light'];
        unset($tokens['danger']);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('danger');

        Contrast::check($tokens);
    }

    public function test_a_token_that_is_not_a_hex_color_is_an_error(): void
    {
        $tokens = TokensCss::palettes()['harbor']['light'];
        $tokens['ink'] = 'rgba(0, 0, 0, 0.9)';

        $this->expectException(InvalidArgumentException::class);

        Contrast::check($tokens);
    }
}
