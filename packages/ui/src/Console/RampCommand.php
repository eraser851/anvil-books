<?php

namespace Anvil\Ui\Console;

use Anvil\Ui\TokensCss;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Writes the generated part of tokens.css: for every palette and mode, the accent
 * ramp (--accent-100 to --accent-900), --focus and the sidebar's accent, warning and
 * danger colors, worked out from the hand-written colors above it (see Ramp). With
 * --check it changes nothing and fails when the file is not up to date.
 */
#[Signature('anvil:ramp {--check : Only check that tokens.css is up to date} {--file= : Work on this stylesheet instead of the shipped tokens.css}')]
#[Description('Generate the accent ramp and the focus color of every theme into tokens.css')]
class RampCommand extends Command
{
    public function handle(): int
    {
        $path = $this->option('file');
        $path = is_string($path) && $path !== '' ? $path : TokensCss::path();

        $css = is_file($path) ? file_get_contents($path) : false;

        if ($css === false) {
            $this->error("Cannot read {$path}.");

            return self::FAILURE;
        }

        // Line endings as written in the repository (a checkout on Windows may have CRLF).
        $css = str_replace("\r\n", "\n", $css);
        $generated = TokensCss::withRamp($css);

        if ($this->option('check')) {
            if ($generated !== $css) {
                $this->error('FAIL: the ramp in '.$path.' is not up to date. Run "php artisan anvil:ramp".');

                return self::FAILURE;
            }

            $this->info('PASS: the ramp in tokens.css is up to date.');

            return self::SUCCESS;
        }

        if ($generated === $css) {
            $this->info('tokens.css is already up to date.');

            return self::SUCCESS;
        }

        file_put_contents($path, $generated);
        $this->info('Wrote the ramp, the focus color and the sidebar colors into '.$path.'.');

        return self::SUCCESS;
    }
}
