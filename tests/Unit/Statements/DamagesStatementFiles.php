<?php

namespace Tests\Unit\Statements;

use Random\Randomizer;

/**
 * Every statement sample, the bank fixture's included, and six ways to damage
 * one, drawn from the caller's own seed: for the readers' test
 * (DamagedStatementFilesTest) and for the import's (BankInvariantsTest). The
 * damaged text is made in memory and never written to a file by itself.
 */
trait DamagesStatementFiles
{
    private const DAMAGE = ['cut short', 'bytes changed', 'lines repeated', 'a tag taken out', 'tags left open', 'bytes put in'];

    /** @return array<string, string> */
    private static function samples(): array
    {
        $samples = [];

        foreach ([__DIR__.'/../../Support/Statements/files/', __DIR__.'/../../Support/LarkspurBank/files/'] as $folder) {
            foreach (glob($folder.'*') ?: [] as $path) {
                $samples[basename(dirname($path, 2)).'/'.basename($path)] = (string) file_get_contents($path);
            }
        }

        return $samples;
    }

    private static function damage(string $bytes, string $kind, Randomizer $random): string
    {
        $length = strlen($bytes);
        $at = static function () use (&$length, $random): int {
            return $random->getInt(0, $length - 1);
        };

        switch ($kind) {
            case 'cut short':
                return substr($bytes, 0, $at());
            case 'bytes changed':
                for ($i = $random->getInt(1, 8); $i > 0; $i--) {
                    $bytes[$at()] = chr($random->getInt(0, 1) === 0 ? $random->getInt(0, 255) : $random->getInt(32, 126));
                }

                return $bytes;
            case 'lines repeated':
                $lines = explode("\n", $bytes);
                $from = $random->getInt(0, count($lines) - 1);
                $piece = array_slice($lines, $from, $random->getInt(1, 5));
                array_splice($lines, $random->getInt(0, count($lines)), 0, array_merge(...array_fill(0, $random->getInt(1, 40), $piece)));

                return implode("\n", $lines);
            case 'a tag taken out':
                preg_match_all('/<[^<>]*>/', $bytes, $tags, PREG_OFFSET_CAPTURE);

                if ($tags[0] === []) {
                    return $bytes;
                }

                [$tag, $offset] = $tags[0][$random->getInt(0, count($tags[0]) - 1)];

                return substr_replace($bytes, '', $offset, strlen($tag));
            case 'tags left open':
                for ($i = $random->getInt(1, 6); $i > 0; $i--) {
                    $close = strpos($bytes, $random->getInt(0, 1) === 0 ? '>' : '"', $at());
                    $bytes = $close === false ? $bytes : substr_replace($bytes, '', $close, 1);
                    $length = strlen($bytes);
                }

                return $bytes;
            default:
                $pieces = ['<', '>', '"', '</STMTTRN>', '<STMTTRN>', '<!--', '<![CDATA[', '&#0;', '&#x110000;', "\0", "\r", ',', ';', "\xFF\xFE", str_repeat('9', 400), str_repeat("\n", 300), str_repeat(' ', 3000), str_repeat('<A>', 500), str_repeat(',', 300)];

                return substr_replace($bytes, $pieces[$random->getInt(0, count($pieces) - 1)], $at(), 0);
        }
    }
}
