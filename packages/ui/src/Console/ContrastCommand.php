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
 */
#[Signature('anvil:contrast {--file= : Check this stylesheet instead of the shipped tokens.css} {--details : Print every pair, not only the lowest}')]
#[Description('Check every theme palette, light and dark, against the contrast rules')]
class ContrastCommand extends Command
{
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
        $details = [];
        $checks = 0;
        $lowest = null;

        foreach ($order as $key) {
            foreach (['light', 'dark'] as $mode) {
                $name = Palettes::label($key).' '.$mode;
                $tokens = $palettes[$key][$mode] ?? [];

                if ($tokens === []) {
                    $rows[] = [Palettes::label($key), $mode, '-', '-', '-', '-', 'FAIL (not found)'];
                    $problems[] = "{$name}: no tokens found in the stylesheet.";

                    continue;
                }

                try {
                    $results = Contrast::check($tokens);
                    $focus = Contrast::check($tokens, Contrast::FOCUS_CHECKS);
                    $ramp = Contrast::check($tokens, [...Contrast::RAMP_CHECKS, ...Contrast::SIDEBAR_CHECKS]);
                } catch (InvalidArgumentException $e) {
                    $rows[] = [Palettes::label($key), $mode, '-', '-', '-', '-', 'FAIL (bad token)'];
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

                $rows[] = [
                    Palettes::label($key),
                    $mode,
                    $this->ratio(Contrast::bodyText($tokens)).':1',
                    $this->ratio($low->ratio).':1 ('.$low->label().')',
                    $this->lowestOf($focus),
                    $this->lowestOf($ramp),
                    $failed === [] ? 'pass' : 'FAIL ('.count($failed).')',
                ];
            }
        }

        $this->table(['Palette', 'Mode', 'Body text', 'Lowest pair', 'Lowest focus pair', 'Lowest ramp or sidebar pair', 'Result'], $rows);

        if ($this->option('details')) {
            $this->newLine();
            $this->table(['Palette', 'Mode', 'Pair', 'Ratio', 'Needs', 'Result'], $details);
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

        return self::SUCCESS;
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
