<?php

namespace Tests\Unit;

use Anvil\Ui\CustomTheme;
use Anvil\Ui\ThemeDeriver;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class CustomThemeTest extends TestCase
{
    public function test_choices_are_normalized(): void
    {
        $theme = CustomTheme::make('#ABC', ' #0B2A4F ', 'warm', 'montserrat', 'round');

        $this->assertSame('#aabbcc', $theme->accent);
        $this->assertSame('#0b2a4f', $theme->sidebar);
        $this->assertSame('warm', $theme->tone);
    }

    public function test_an_empty_sidebar_becomes_null(): void
    {
        $this->assertNull(CustomTheme::make('#1d5fbf', '')->sidebar);
        $this->assertNull(CustomTheme::make('#1d5fbf', null)->sidebar);
        $this->assertNull(CustomTheme::make('#1d5fbf', '   ')->sidebar);
    }

    public function test_the_defaults_match_the_deriver(): void
    {
        $theme = CustomTheme::make('#1d5fbf');

        $this->assertSame('neutral', $theme->tone);
        $this->assertSame('inter', $theme->heading);
        $this->assertSame('soft', $theme->corners);
    }

    public function test_bad_choices_are_refused(): void
    {
        foreach ([
            ['red'],
            ['#1d5fbf', 'navy'],
            ['#1d5fbf', null, 'hot'],
            ['#1d5fbf', null, 'cool', 'papyrus'],
            ['#1d5fbf', null, 'cool', 'inter', 'sharp'],
        ] as $arguments) {
            try {
                CustomTheme::make(...$arguments);
                $this->fail('Expected '.json_encode($arguments).' to be refused.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_choices_survive_a_round_trip_through_json(): void
    {
        $theme = CustomTheme::make('#1d5fbf', '#0b2a4f', 'cool', 'source-serif-4', 'square');
        $again = CustomTheme::fromJson($theme->toJson());

        $this->assertEquals($theme, $again);
    }

    public function test_broken_json_gives_nothing(): void
    {
        foreach ([null, '', 'not json', '[]', '{}', '{"accent":"#1d5fbf"}', '{"accent":"red","tone":"cool","heading":"inter","corners":"soft"}', str_repeat('a', 5000)] as $text) {
            $this->assertNull(CustomTheme::fromJson($text), (string) json_encode($text));
        }

        $this->assertNull(CustomTheme::fromJson(['accent' => '#1d5fbf']));
        $this->assertNull(CustomTheme::fromJson(123));
    }

    public function test_the_hash_changes_with_every_choice(): void
    {
        $base = CustomTheme::make('#1d5fbf', '#0b2a4f', 'cool', 'inter', 'soft');

        $hashes = [
            $base->hash(),
            CustomTheme::make('#1d5fc0', '#0b2a4f', 'cool', 'inter', 'soft')->hash(),
            CustomTheme::make('#1d5fbf', '#0b2a50', 'cool', 'inter', 'soft')->hash(),
            CustomTheme::make('#1d5fbf', null, 'cool', 'inter', 'soft')->hash(),
            CustomTheme::make('#1d5fbf', '#0b2a4f', 'warm', 'inter', 'soft')->hash(),
            CustomTheme::make('#1d5fbf', '#0b2a4f', 'cool', 'montserrat', 'soft')->hash(),
            CustomTheme::make('#1d5fbf', '#0b2a4f', 'cool', 'inter', 'round')->hash(),
        ];

        $this->assertCount(7, array_unique($hashes));
    }

    public function test_the_same_choices_give_the_same_hash_however_they_are_written(): void
    {
        $this->assertSame(
            CustomTheme::make('#1D5FBF')->hash(),
            CustomTheme::make('1d5fbf', null, 'neutral', 'inter', 'soft')->hash(),
        );
        $this->assertMatchesRegularExpression('/^[0-9a-f]{12}$/', $base = CustomTheme::make('#1d5fbf')->hash());
        $this->assertNotSame('', $base);
    }

    public function test_deriving_from_the_choices_gives_a_theme_that_passes(): void
    {
        $theme = CustomTheme::make('#fff59d', '#808080', 'warm', 'jetbrains-mono', 'square')->derive();

        $this->assertSame([], $theme->failures());
        $this->assertSame(ThemeDeriver::HEADING_FONTS['jetbrains-mono'], $theme->light['font-heading']);
    }
}
