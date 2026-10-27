<?php

namespace Anvil\Ui;

use Closure;
use InvalidArgumentException;

/**
 * Works out a complete theme, light and dark, from a few choices.
 *
 * The choices are an accent color, an optional sidebar color, a page tone, a
 * heading font and the corner style. The result has every token in tokens.css
 * and is guaranteed to pass every check in {@see Contrast}.
 *
 * How it works:
 *
 * 1. The neutral colors (page, card, lines, text) come from the tone: a hue and
 *    a few lightness and chroma values for each mode.
 * 2. Colors the person chose (accent, sidebar) are kept exactly if they already
 *    pass. If one does not, its lightness is moved, one small step at a time,
 *    while hue and chroma stay as they are, until every pair it takes part in
 *    passes. Each such change is added to the list of adjustments.
 * 3. Every other color is derived from those, with the same step-until-it-passes
 *    rule against the colors it sits on.
 * 4. All of it is checked once more with {@see Contrast}. If anything still
 *    fails (it should not), the default theme's colors are returned instead,
 *    with the chosen corners and heading font.
 *
 * It is plain arithmetic on the input, so the same input always gives the same
 * output. It reads no clock, no random numbers and no settings.
 */
final class ThemeDeriver
{
    /** Bump when the derivation changes, so cached stylesheets are replaced. */
    public const VERSION = 2;

    /** @var list<string> */
    public const TONES = ['cool', 'neutral', 'warm'];

    /** Heading font choices and their font stacks. Body text is always Inter. */
    public const HEADING_FONTS = [
        'inter' => 'Inter, ui-sans-serif, system-ui, sans-serif',
        'montserrat' => 'Montserrat, Inter, ui-sans-serif, system-ui, sans-serif',
        'source-serif-4' => '"Source Serif 4", Georgia, ui-serif, serif',
        'jetbrains-mono' => '"JetBrains Mono", ui-monospace, "Cascadia Mono", Consolas, monospace',
    ];

    /** Corner styles: radius, radius-md and radius-sm in pixels. */
    public const CORNERS = [
        'square' => [2, 2, 2],
        'soft' => [12, 10, 6],
        'round' => [18, 14, 9],
    ];

    /** How far lightness moves in one step (OKLCH lightness runs 0 to 1). */
    private const STEP = 0.004;

    /** Extra contrast asked for when a color has to be moved, so it does not land on the edge. */
    public const MARGIN = 0.12;

    /**
     * Neutral colors per mode and tone, as [lightness, chroma]; the hue is per tone.
     * Dark pages sit between 0.16 and 0.22 lightness, light pages above 0.96.
     */
    private const NEUTRALS = [
        'light' => [
            'cool' => ['hue' => 255.0, 'surface' => [0.968, 0.007], 'paper' => [1.0, 0.0], 'line' => [0.910, 0.014], 'ink' => [0.250, 0.035], 'muted' => [0.510, 0.035]],
            'neutral' => ['hue' => 90.0, 'surface' => [0.968, 0.0], 'paper' => [1.0, 0.0], 'line' => [0.910, 0.0], 'ink' => [0.240, 0.0], 'muted' => [0.500, 0.0]],
            'warm' => ['hue' => 85.0, 'surface' => [0.962, 0.014], 'paper' => [0.993, 0.007], 'line' => [0.900, 0.022], 'ink' => [0.250, 0.025], 'muted' => [0.500, 0.030]],
        ],
        'dark' => [
            'cool' => ['hue' => 255.0, 'surface' => [0.170, 0.025], 'paper' => [0.215, 0.030], 'line' => [0.330, 0.035], 'ink' => [0.940, 0.010], 'muted' => [0.730, 0.030]],
            'neutral' => ['hue' => 90.0, 'surface' => [0.160, 0.0], 'paper' => [0.200, 0.0], 'line' => [0.320, 0.0], 'ink' => [0.940, 0.0], 'muted' => [0.730, 0.0]],
            'warm' => ['hue' => 70.0, 'surface' => [0.170, 0.012], 'paper' => [0.210, 0.014], 'line' => [0.320, 0.020], 'ink' => [0.940, 0.012], 'muted' => [0.730, 0.025]],
        ],
    ];

    /** Status colors to start from. They are moved only if a tone's card color needs it. */
    private const STATUS = [
        'light' => ['success' => '#11704f', 'warning' => '#8a5a00', 'danger' => '#b0313d'],
        'dark' => ['success' => '#4cc79c', 'warning' => '#e2b04a', 'danger' => '#ff8a92'],
    ];

    /** @var list<string> */
    private array $notes = [];

    private string $accent;

    private ?string $sidebar;

    /** Lightness, chroma and hue of the chosen accent. */
    private float $accentL;

    private float $accentC;

    private float $accentH;

    private function __construct(
        string $accent,
        ?string $sidebar,
        private readonly string $tone,
        private readonly string $headingFont,
        private readonly string $corners,
    ) {
        $this->accent = Color::normalize($accent);
        $this->sidebar = $sidebar === null || trim($sidebar) === '' ? null : Color::normalize($sidebar);

        [$this->accentL, $this->accentC, $this->accentH] = Color::fromHex($this->accent)->toOklch();
    }

    /**
     * Work out the full theme.
     *
     * @param  string  $accent  hex color, required
     * @param  string|null  $sidebar  hex color, or null to match the accent
     * @param  string  $tone  cool, neutral or warm
     * @param  string  $headingFont  a key of {@see self::HEADING_FONTS}
     * @param  string  $corners  square, soft or round
     *
     * @throws InvalidArgumentException when a value is not allowed
     */
    public static function derive(
        string $accent,
        ?string $sidebar = null,
        string $tone = 'neutral',
        string $headingFont = 'inter',
        string $corners = 'soft',
    ): DerivedTheme {
        if (! Color::isHex($accent)) {
            throw new InvalidArgumentException('The accent must be a hex color.');
        }

        if ($sidebar !== null && trim($sidebar) !== '' && ! Color::isHex($sidebar)) {
            throw new InvalidArgumentException('The sidebar must be a hex color or empty.');
        }

        if (! in_array($tone, self::TONES, true)) {
            throw new InvalidArgumentException('The tone must be cool, neutral or warm.');
        }

        if (! isset(self::HEADING_FONTS[$headingFont])) {
            throw new InvalidArgumentException('Unknown heading font.');
        }

        if (! isset(self::CORNERS[$corners])) {
            throw new InvalidArgumentException('The corners must be square, soft or round.');
        }

        return (new self($accent, $sidebar, $tone, $headingFont, $corners))->run();
    }

    private function run(): DerivedTheme
    {
        $light = $this->mode(false);
        $dark = $this->mode(true);

        if (Contrast::allFailures($light) !== [] || Contrast::allFailures($dark) !== []) {
            return $this->fallback();
        }

        return new DerivedTheme($light, $dark, $this->notes);
    }

    /**
     * A theme from six colors read elsewhere (Follow Omarchy, BM10): a background
     * and a foreground, which seed the page, card, line, text and secondary text
     * instead of a tone; a blue, which is the accent; and a green, a yellow and a
     * red, which start the status colors. Every color then goes through the same
     * rule as a Custom theme (kept if it passes, else its lightness moves), so the
     * result passes every check in Contrast. Light or dark is the background's own:
     * the theme has that one mode, written for both.
     *
     * Each change is in the adjustments, as "The accent (blue) lightened from
     * #5f7fcf to #7c9ef1 so it stays readable.".
     *
     * @param  array{background: string, foreground: string, blue: string, green: string, yellow: string, red: string}  $seeds  hex colors
     * @return DerivedTheme|null null when a seed is not a hex color, or (it should not happen) the result cannot pass
     */
    public static function fromSeeds(array $seeds): ?DerivedTheme
    {
        foreach (['background', 'foreground', 'blue', 'green', 'yellow', 'red'] as $key) {
            if (! isset($seeds[$key]) || ! Color::isHex($seeds[$key])) {
                return null;
            }
        }

        $make = static fn (float $l, float $c, float $h): string => Color::fromOklch($l, $c, $h)->hex();
        $notes = [];

        $background = Color::normalize($seeds['background']);
        [$bl, $bc, $bh] = Color::fromHex($background)->toOklch();
        $dark = Color::fromHex($background)->luminance() < 0.179;

        // Away from the page, toward the text.
        $direction = $dark ? 1 : -1;

        $note = static function (string $name, string $from, string $to) use (&$notes, $dark): void {
            if (Color::normalize($from) !== $to) {
                $notes[] = $name.' '.($dark ? 'lightened' : 'darkened').' from '.Color::normalize($from).' to '.$to.' so it stays readable.';
            }
        };

        $surface = $background;
        $paper = $make($bl + $direction * 0.035, $bc, $bh);
        $line = $make($bl + $direction * 0.13, $bc * 0.9, $bh);

        [, $blueC, $blueH] = Color::fromHex($seeds['blue'])->toOklch();

        $soft = $make(
            $dark ? max(0.28, $bl + 0.1) : min(0.955, $bl - 0.03),
            min($dark ? 0.06 : 0.03, $blueC * 0.35),
            $blueH,
        );

        $ink = self::seekColor(
            Color::normalize($seeds['foreground']),
            $direction,
            static fn (string $c, float $m): bool => Contrast::meets($c, $paper, 7.0 + $m)
                && Contrast::meets($c, $surface, 7.0 + $m)
                && Contrast::meets($c, $soft, 4.5 + $m),
        );
        $note('Text', $seeds['foreground'], $ink);

        [$il, $ic, $ih] = Color::fromHex($ink)->toOklch();

        $muted = self::seekColor(
            $make($bl + 0.62 * ($il - $bl), max($bc, $ic), $ih),
            $direction,
            static fn (string $c, float $m): bool => Contrast::meets($c, $paper, 4.5 + $m)
                && Contrast::meets($c, $surface, 4.5 + $m),
        );

        $heading = self::seekColor(
            $make($dark ? 0.86 : 0.32, min(0.07, $blueC * 0.5), $blueH),
            $direction,
            static fn (string $c, float $m): bool => Contrast::meets($c, $paper, 4.5 + $m),
        );

        $accent = self::seekColor(
            Color::normalize($seeds['blue']),
            $direction,
            static fn (string $c, float $m): bool => Contrast::meets($c, $paper, 4.5 + $m)
                && Contrast::meets($c, $surface, 4.5 + $m)
                && Contrast::meets($c, $soft, 4.5 + $m)
                && ($dark || Contrast::meets('#ffffff', $c, 4.5 + $m)),
        );
        $note('The accent (blue)', $seeds['blue'], $accent);

        $accentInk = $dark
            ? self::seekColor(
                $make(0.2, min(0.06, $blueC), $blueH),
                -1,
                static fn (string $c, float $m): bool => Contrast::meets($c, $accent, 4.5 + $m),
            )
            : '#ffffff';

        $status = [];

        foreach (['success' => 'green', 'warning' => 'yellow', 'danger' => 'red'] as $key => $name) {
            $status[$key] = self::seekColor(
                Color::normalize($seeds[$name]),
                $direction,
                static fn (string $c, float $m): bool => Contrast::meets($c, $paper, 4.5 + $m),
            );
            $note(ucfirst($name), $seeds[$name], $status[$key]);
        }

        // The sidebar sits a little further from the text than the page does.
        $sidebar = $make($bl - $direction * 0.025, $bc, $bh);
        $sidebarInk = self::seekColor($ink, $direction, static fn (string $c, float $m): bool => Contrast::meets($c, $sidebar, 7.0 + $m));

        [$sl, $sc, $sh] = Color::fromHex($sidebar)->toOklch();
        [$sil] = Color::fromHex($sidebarInk)->toOklch();

        $sidebarMuted = self::seekColor(
            $make($sl + 0.62 * ($sil - $sl), $sc, $sh),
            $direction,
            static fn (string $c, float $m): bool => Contrast::meets($c, $sidebar, 4.5 + $m),
        );

        $sidebarActive = $sidebar;

        foreach ([0.06, 0.05, 0.04, 0.03, 0.02] as $step) {
            $candidate = $make($sl + $direction * $step, $sc, $sh);

            if (Contrast::meets($sidebarInk, $candidate, 4.5 + self::MARGIN)) {
                $sidebarActive = $candidate;
                break;
            }
        }

        $mode = $dark ? 'dark' : 'light';

        $tokens = [
            'surface' => $surface,
            'paper' => $paper,
            'line' => $line,
            'ink' => $ink,
            'muted' => $muted,
            'heading' => $heading,
            'accent' => $accent,
            'accent-ink' => $accentInk,
            'accent-soft' => $soft,
            'sidebar' => $sidebar,
            'sidebar-ink' => $sidebarInk,
            'sidebar-muted' => $sidebarMuted,
            'sidebar-active' => $sidebarActive,
            'success' => $status['success'],
            'warning' => $status['warning'],
            'danger' => $status['danger'],
            'focus-ring' => Color::fromHex($accent)->rgba(0.35),
            'radius' => '10px',
            'radius-md' => '8px',
            'radius-sm' => '5px',
            'font-heading' => self::HEADING_FONTS['inter'],
        ];

        $tokens += Ramp::tokens($tokens, $mode);

        if (Contrast::allFailures($tokens) !== []) {
            return null;
        }

        return new DerivedTheme($tokens, $tokens, $notes, false, $mode);
    }

    /**
     * Keep a color if it passes. Otherwise move its lightness, in small steps
     * in the given direction (1 lighter, -1 darker) with hue and chroma kept,
     * and return the first color that passes with a little to spare
     * ({@see self::MARGIN}). The one rule every derived color follows.
     *
     * @param  Closure(string, float): bool  $passes  takes a hex color and a contrast margin
     */
    public static function seekColor(string $start, int $direction, Closure $passes): string
    {
        if ($passes($start, 0.0)) {
            return $start;
        }

        [$lightness, $chroma, $hue] = Color::fromHex($start)->toOklch();

        $candidate = $start;

        for ($i = 1; $i <= 260; $i++) {
            $candidate = Color::fromOklch($lightness + $direction * $i * self::STEP, $chroma, $hue)->hex();

            if ($passes($candidate, self::MARGIN)) {
                return $candidate;
            }
        }

        // By now the lightness has reached pure black or white, the strongest
        // choice there is.
        return $candidate;
    }

    /**
     * All tokens for one mode.
     *
     * @return array<string, string>
     */
    private function mode(bool $dark): array
    {
        $name = $dark ? 'dark' : 'light';
        $neutral = self::NEUTRALS[$name][$this->tone];
        $hue = $neutral['hue'];

        $surface = $this->make($neutral['surface'][0], $neutral['surface'][1], $hue);
        $paper = $this->make($neutral['paper'][0], $neutral['paper'][1], $hue);
        $line = $this->make($neutral['line'][0], $neutral['line'][1], $hue);

        // The tinted background behind selected rows and info notices. It takes
        // its hue (and a little of its chroma) from the chosen accent.
        $soft = $dark
            ? $this->make(0.28, min(0.06, $this->accentC * 0.35), $this->accentH)
            : $this->make(0.955, min(0.03, $this->accentC * 0.30), $this->accentH);

        $direction = $dark ? 1 : -1;

        $ink = $this->seek(
            $this->make($neutral['ink'][0], $neutral['ink'][1], $hue),
            $direction,
            static fn (string $c, float $m): bool => Contrast::meets($c, $paper, 7.0 + $m)
                && Contrast::meets($c, $surface, 7.0 + $m)
                && Contrast::meets($c, $soft, 4.5 + $m),
        );

        $muted = $this->seek(
            $this->make($neutral['muted'][0], $neutral['muted'][1], $hue),
            $direction,
            static fn (string $c, float $m): bool => Contrast::meets($c, $paper, 4.5 + $m)
                && Contrast::meets($c, $surface, 4.5 + $m),
        );

        $heading = $this->seek(
            $dark
                ? $this->make(0.86, min(0.07, $this->accentC * 0.5), $this->accentH)
                : $this->make(0.32, min(0.09, $this->accentC), $this->accentH),
            $direction,
            static fn (string $c, float $m): bool => Contrast::meets($c, $paper, 4.5 + $m),
        );

        [$accent, $accentInk] = $dark
            ? $this->darkAccent($paper, $surface, $soft)
            : $this->lightAccent($paper, $surface, $soft);

        [$sidebar, $sidebarInk, $sidebarMuted, $sidebarActive] = $this->sidebarColors($dark);

        $status = [];

        foreach (self::STATUS[$name] as $key => $start) {
            $status[$key] = $this->seek(
                $start,
                $direction,
                static fn (string $c, float $m): bool => Contrast::meets($c, $paper, 4.5 + $m),
            );
        }

        [$radius, $radiusMd, $radiusSm] = self::CORNERS[$this->corners];

        $tokens = [
            'surface' => $surface,
            'paper' => $paper,
            'line' => $line,
            'ink' => $ink,
            'muted' => $muted,
            'heading' => $heading,
            'accent' => $accent,
            'accent-ink' => $accentInk,
            'accent-soft' => $soft,
            'sidebar' => $sidebar,
            'sidebar-ink' => $sidebarInk,
            'sidebar-muted' => $sidebarMuted,
            'sidebar-active' => $sidebarActive,
            'success' => $status['success'],
            'warning' => $status['warning'],
            'danger' => $status['danger'],
            'focus-ring' => Color::fromHex($accent)->rgba(0.35),
            'radius' => $radius.'px',
            'radius-md' => $radiusMd.'px',
            'radius-sm' => $radiusSm.'px',
            'font-heading' => self::HEADING_FONTS[$this->headingFont],
        ];

        // The accent ramp, the focus color and the sidebar's status colors.
        return $tokens + Ramp::tokens($tokens, $name);
    }

    /**
     * The accent and the text color on it, for light mode.
     *
     * @return array{0: string, 1: string}
     */
    private function lightAccent(string $paper, string $surface, string $soft): array
    {
        $white = '#ffffff';

        $accent = $this->seek(
            $this->accent,
            -1,
            static fn (string $c, float $m): bool => Contrast::meets($c, $paper, 4.5 + $m)
                && Contrast::meets($c, $surface, 4.5 + $m)
                && Contrast::meets($c, $soft, 4.5 + $m)
                && Contrast::meets($white, $c, 4.5 + $m),
        );

        if ($accent !== $this->accent) {
            $this->notes[] = 'Accent darkened for light mode so links and buttons stay readable.';
        }

        return [$accent, $white];
    }

    /**
     * The accent and the text color on it, for dark mode.
     *
     * @return array{0: string, 1: string}
     */
    private function darkAccent(string $paper, string $surface, string $soft): array
    {
        $accent = $this->seek(
            $this->accent,
            1,
            static fn (string $c, float $m): bool => Contrast::meets($c, $paper, 4.5 + $m)
                && Contrast::meets($c, $surface, 4.5 + $m)
                && Contrast::meets($c, $soft, 4.5 + $m),
        );

        if ($accent !== $this->accent) {
            $this->notes[] = 'Accent lightened for dark mode so links and buttons stay readable.';
        }

        $ink = $this->seek(
            $this->make(0.2, min(0.06, $this->accentC), $this->accentH),
            -1,
            static fn (string $c, float $m): bool => Contrast::meets($c, $accent, 4.5 + $m),
        );

        return [$accent, $ink];
    }

    /**
     * The sidebar background, its text, its secondary text and its current-item color.
     *
     * @return array{0: string, 1: string, 2: string, 3: string}
     */
    private function sidebarColors(bool $dark): array
    {
        if ($dark) {
            // Dark mode always has a dark sidebar, darker than the page. It keeps
            // the chosen sidebar's hue, or the accent's.
            [, $c, $h] = $this->sidebar !== null
                ? Color::fromHex($this->sidebar)->toOklch()
                : [0.0, $this->accentC * 0.5, $this->accentH];

            return $this->sidebarGroup($this->make(0.14, min(0.035, $c), $h), true);
        }

        if ($this->sidebar === null) {
            return $this->sidebarGroup($this->make(0.29, min(0.07, $this->accentC), $this->accentH), true);
        }

        // A chosen sidebar can be dark or light. If its text cannot reach the
        // required contrast, lightness moves to whichever side is closer.
        $chosen = $this->sidebar;
        $naturalDark = Color::fromHex($chosen)->luminance() < 0.179;

        $darker = $this->seek($chosen, -1, fn (string $c, float $m): bool => Contrast::meets($this->sidebarInk($c, true), $c, 7.0 + $m));
        $lighter = $this->seek($chosen, 1, fn (string $c, float $m): bool => Contrast::meets($this->sidebarInk($c, false), $c, 7.0 + $m));

        $darkerMove = abs(Color::fromHex($darker)->toOklch()[0] - Color::fromHex($chosen)->toOklch()[0]);
        $lighterMove = abs(Color::fromHex($lighter)->toOklch()[0] - Color::fromHex($chosen)->toOklch()[0]);

        $useDark = $darkerMove < $lighterMove || ($darkerMove === $lighterMove && $naturalDark);
        $final = $useDark ? $darker : $lighter;

        if ($final !== $chosen) {
            $this->notes[] = $useDark
                ? 'Sidebar darkened so its text stays readable.'
                : 'Sidebar lightened so its text stays readable.';
        }

        return $this->sidebarGroup($final, $useDark);
    }

    /**
     * Given a sidebar background that already works with its text, the text,
     * secondary text and current-item colors.
     *
     * @return array{0: string, 1: string, 2: string, 3: string}
     */
    private function sidebarGroup(string $sidebar, bool $darkSidebar): array
    {
        $ink = $this->seek(
            $this->sidebarInk($sidebar, $darkSidebar),
            $darkSidebar ? 1 : -1,
            static fn (string $c, float $m): bool => Contrast::meets($c, $sidebar, 7.0 + $m),
        );

        [$sl, $sc, $sh] = Color::fromHex($sidebar)->toOklch();
        [$il] = Color::fromHex($ink)->toOklch();

        $muted = $this->seek(
            $this->make($sl + 0.72 * ($il - $sl), $sc, $sh),
            $darkSidebar ? 1 : -1,
            static fn (string $c, float $m): bool => Contrast::meets($c, $sidebar, 4.5 + $m),
        );

        // The current item sits a little further toward the text color than the
        // sidebar does. A smaller step is used if the larger one hurts readability.
        $active = $sidebar;

        foreach ([0.06, 0.05, 0.04, 0.03, 0.02] as $step) {
            $candidate = $this->make($sl + ($darkSidebar ? $step : -$step), $sc, $sh);

            if (Contrast::meets($ink, $candidate, 4.5 + self::MARGIN)) {
                $active = $candidate;
                break;
            }
        }

        return [$sidebar, $ink, $muted, $active];
    }

    /** The starting text color for a sidebar: near-white on dark, near-black on light. */
    private function sidebarInk(string $sidebar, bool $darkSidebar): string
    {
        [, $c, $h] = Color::fromHex($sidebar)->toOklch();

        return $darkSidebar
            ? $this->make(0.955, min(0.012, $c), $h)
            : $this->make(0.24, min(0.03, $c), $h);
    }

    /**
     * Keep a color if it passes. Otherwise move its lightness, in small steps
     * in the given direction (1 lighter, -1 darker) with hue and chroma kept,
     * and return the first color that passes with a little to spare.
     *
     * @param  Closure(string, float): bool  $passes  takes a hex color and a contrast margin
     */
    private function seek(string $start, int $direction, Closure $passes): string
    {
        return self::seekColor($start, $direction, $passes);
    }

    private function make(float $lightness, float $chroma, float $hue): string
    {
        return Color::fromOklch($lightness, $chroma, $hue)->hex();
    }

    /**
     * The default theme's colors with the chosen corners and heading font.
     * Used only if the derivation could not pass, which the tests rule out.
     */
    private function fallback(): DerivedTheme
    {
        $default = TokensCss::palettes()['harbor'];
        [$radius, $radiusMd, $radiusSm] = self::CORNERS[$this->corners];

        $modes = [];

        foreach (['light', 'dark'] as $name) {
            $tokens = $default[$name];
            $tokens['radius'] = $radius.'px';
            $tokens['radius-md'] = $radiusMd.'px';
            $tokens['radius-sm'] = $radiusSm.'px';
            $tokens['font-heading'] = self::HEADING_FONTS[$this->headingFont];

            $ordered = [];

            foreach (DerivedTheme::TOKEN_ORDER as $token) {
                $ordered[$token] = $tokens[$token];
            }

            $modes[$name] = $ordered;
        }

        return new DerivedTheme(
            $modes['light'],
            $modes['dark'],
            ['These colors could not be made readable, so the default colors are used.'],
            true,
        );
    }
}
