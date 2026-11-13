<?php

namespace Anvil\Ui\Console;

use Anvil\Ui\Contrast;
use Anvil\Ui\ContrastResult;
use Anvil\Ui\Palettes;
use Anvil\Ui\TokensCss;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use InvalidArgumentException;
use RuntimeException;

/**
 * Checks every palette in tokens.css, light and dark, against the WCAG 2.2 AA
 * contrast lists in {@see Contrast}: the 16 pairs of Contrast::CHECKS, the focus
 * indicator's pairs, the accent ramp's and the sidebar's. It prints one row per
 * palette and mode, with the lowest of the 16, the lowest focus pair and the
 * lowest ramp pair. Exits with a non-zero code if any pair fails.
 *
 * It also checks that each accent is clearly apart from its theme's danger,
 * warning and success colors: at least Contrast::MIN_HUE_GAP degrees of hue from
 * each (see Contrast::hueGaps()), so a link or a main button is never read as a
 * warning. No pair can see that, which is how four themes once shipped with an
 * accent beside their red, amber or green. The few themes allowed to be nearer are
 * in ACCENT_ALLOWED, each with its reason, and each is printed as a NOTE.
 */
#[Signature('anvil:contrast {--file= : Check this stylesheet instead of the shipped tokens.css} {--details : Print every pair, not only the lowest}')]
#[Description('Check every theme palette, light and dark, against the contrast rules')]
class ContrastCommand extends Command
{
    /**
     * The accents that may be nearer than Contrast::MIN_HUE_GAP to one status color:
     * "palette mode status" => why. Every one is printed when the command runs, and
     * one that is no longer needed fails, so the list cannot outlive its reasons.
     *
     * @var array<string, string>
     */
    public const ACCENT_ALLOWED = [
        'fern light success' => 'Fern is a green theme, so its accent is a green as its success color is; never reviewed, and not one of the four themes of the theme sheet. To decide.',
        'fern dark success' => 'Fern is a green theme, so its accent is a green as its success color is; never reviewed, and not one of the four themes of the theme sheet. To decide.',
        'volt dark success' => 'Volt keeps its electric lime in dark mode: it is the theme\'s whole character, and the theme sheet left it as it is (question PM15).',
    ];

    public function handle(): int
    {
        $path = $this->option('file');
        $path = is_string($path) && $path !== '' ? $path : TokensCss::path();

        try {
            $palettes = TokensCss::palettes($path);
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        // The shipped palettes come first, in display order. Anything else in
        // the file is checked too.
        $order = [...Palettes::shipped(), ...array_diff(array_keys($palettes), Palettes::shipped())];

        $rows = [];
        $problems = [];
        $notes = [];
        $details = [];
        $checks = 0;
        $lowest = null;
        $closest = null;

        foreach ($order as $key) {
            foreach (['light', 'dark'] as $mode) {
                $name = Palettes::label($key).' '.$mode;
                $tokens = $palettes[$key][$mode] ?? [];

                if ($tokens === []) {
                    $rows[] = [Palettes::label($key), $mode, '-', '-', '-', '-', '-', 'FAIL (not found)'];
                    $problems[] = "{$name}: no tokens found in the stylesheet.";

                    continue;
                }

                try {
                    $results = Contrast::check($tokens);
                    $focus = Contrast::check($tokens, Contrast::FOCUS_CHECKS);
                    $ramp = Contrast::check($tokens, [...Contrast::RAMP_CHECKS, ...Contrast::SIDEBAR_CHECKS]);
                    $gaps = Contrast::hueGaps($tokens);
                } catch (InvalidArgumentException $e) {
                    $rows[] = [Palettes::label($key), $mode, '-', '-', '-', '-', '-', 'FAIL (bad token)'];
                    $problems[] = "{$name}: {$e->getMessage()}";

                    continue;
                }

                $all = [...$results, ...$focus, ...$ramp];
                $checks += count($all);
                $low = Contrast::lowest($results);
                $failed = array_filter($all, static fn ($result): bool => ! $result->passed());

                foreach ($failed as $result) {
                    $problems[] = sprintf('%s: %s is %s:1, needs %s:1.', $name, $result->label(), $this->ratio($result->ratio), $this->ratio($result->minimum));
                }

                foreach ($all as $result) {
                    $details[] = [Palettes::label($key), $mode, $result->label(), $this->ratio($result->ratio).':1', $this->ratio($result->minimum).':1', $result->passed() ? 'pass' : 'FAIL'];
                }

                if ($lowest === null || $low->ratio < $lowest[0]->ratio) {
                    $lowest = [$low, $name];
                }

                // The accent, apart from the theme's danger, warning and success colors.
                $near = 0;

                foreach ($gaps as $status => $gap) {
                    $allowed = self::ACCENT_ALLOWED["{$key} {$mode} {$status}"] ?? null;
                    $tooClose = $gap !== null && $gap < Contrast::MIN_HUE_GAP;

                    if ($tooClose && $allowed === null) {
                        $near++;
                        $problems[] = sprintf(
                            '%s: the accent (%s) is %d degrees of hue from %s (%s); it needs %d or more. A link or a main button could be read as %s.',
                            $name,
                            Contrast::resolve($tokens, 'accent'),
                            round($gap),
                            $status,
                            Contrast::resolve($tokens, $status),
                            Contrast::MIN_HUE_GAP,
                            $status,
                        );
                    } elseif ($tooClose) {
                        $notes[] = sprintf('NOTE: %s: the accent is %d degrees of hue from %s; allowed: %s', $name, round($gap), $status, $allowed);
                    } elseif ($allowed !== null) {
                        $near++;
                        $problems[] = sprintf('%s: the accent is allowed to be near %s, but it no longer is. Take "%s %s %s" out of ContrastCommand::ACCENT_ALLOWED.', $name, $status, $key, $mode, $status);
                    } elseif ($gap !== null && ($closest === null || $gap < $closest[0])) {
                        $closest = [$gap, $name, $status];
                    }
                }

                $rows[] = [
                    Palettes::label($key),
                    $mode,
                    $this->ratio(Contrast::bodyText($tokens)).':1',
                    $this->ratio($low->ratio).':1 ('.$low->label().')',
                    $this->lowestOf($focus),
                    $this->lowestOf($ramp),
                    $this->nearestStatus($gaps),
                    $failed === [] && $near === 0 ? 'pass' : 'FAIL ('.(count($failed) + $near).')',
                ];
            }
        }

        $this->table(['Palette', 'Mode', 'Body text', 'Lowest pair', 'Lowest focus pair', 'Lowest ramp or sidebar pair', 'Accent apart', 'Result'], $rows);

        if ($this->option('details')) {
            $this->newLine();
            $this->table(['Palette', 'Mode', 'Pair', 'Ratio', 'Needs', 'Result'], $details);
        }

        if ($notes !== []) {
            $this->newLine();

            foreach ($notes as $note) {
                $this->line($note);
            }
        }

        if ($problems !== []) {
            $this->newLine();

            foreach ($problems as $problem) {
                $this->error($problem);
            }

            $this->error(sprintf('FAIL: %d problem%s.', count($problems), count($problems) === 1 ? '' : 's'));

            return self::FAILURE;
        }

        $this->newLine();
        $this->info(sprintf(
            'PASS: %d palettes, light and dark, %d checks. Lowest pair: %s:1 (%s, %s).',
            count($order),
            $checks,
            $this->ratio($lowest[0]->ratio),
            $lowest[1],
            $lowest[0]->label(),
        ));
        $this->info(sprintf(
            'Accents: every accent is at least %d degrees of hue from its theme\'s danger, warning and success colors%s%s.',
            Contrast::MIN_HUE_GAP,
            $notes === [] ? '' : ', but for the '.count($notes).' allowed above',
            $closest === null ? '' : sprintf(' (closest: %d, %s, %s)', round($closest[0]), $closest[1], $closest[2]),
        ));

        return self::SUCCESS;
    }

    /**
     * The status color nearest the accent in hue, as "83° (success)", or "no hue"
     * for an accent that has none.
     *
     * @param  array<string, float|null>  $gaps
     */
    private function nearestStatus(array $gaps): string
    {
        $gaps = array_filter($gaps, static fn (?float $gap): bool => $gap !== null);

        if ($gaps === []) {
            return 'no hue';
        }

        asort($gaps);

        return round((float) reset($gaps)).'° ('.array_key_first($gaps).')';
    }

    /**
     * The lowest result of a list, measured against what each pair needs, as
     * "7.9:1 (focus on accent-soft)".
     *
     * @param  list<ContrastResult>  $results
     */
    private function lowestOf(array $results): string
    {
        $low = $results[0];

        foreach ($results as $result) {
            if ($result->ratio / $result->minimum < $low->ratio / $low->minimum) {
                $low = $result;
            }
        }

        return $this->ratio($low->ratio).':1 ('.$low->label().')';
    }

    /** A ratio to the given number of decimal places. */
    private function ratio(float $ratio, int $places = 1): string
    {
        return number_format(round($ratio, $places), $places);
    }
}
