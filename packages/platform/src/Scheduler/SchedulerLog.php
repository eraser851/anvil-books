<?php

namespace Anvil\Platform\Scheduler;

/**
 * What the desktop scheduler says, one line at a time, in logs/scheduler.log in
 * the data folder: that it started and stopped and why, and what the schedule
 * printed when it printed anything or failed. A minute in which nothing was due
 * writes nothing, so the file does not grow while the app sits idle.
 *
 * The file is moved aside to scheduler.log.1 when it passes a size limit (the
 * old .1 is replaced), so two files at most, a few megabytes together. It never
 * holds a key, a password or the text of a database error: it is written only
 * from the scheduler's own sentences and from the output of "schedule:run",
 * which is what the scheduled commands print, and those print neither.
 */
final class SchedulerLog
{
    /** The longest the file may grow before it is moved aside. */
    public const LIMIT_BYTES = 1048576;

    /** A line is cut here, so one runaway line cannot fill the file. */
    private const MAX_LINE = 500;

    /** At most this many lines of one run's output are written. */
    private const MAX_OUTPUT_LINES = 20;

    public function __construct(private readonly string $path, private readonly int $limit = self::LIMIT_BYTES) {}

    public function path(): string
    {
        return $this->path;
    }

    /** Write one line, with the time. Never throws: a log that cannot be written must not stop the scheduler. */
    public function write(string $message, ?int $now = null): void
    {
        $line = gmdate('Y-m-d\TH:i:s\Z', $now ?? time()).'  '.self::oneLine($message).PHP_EOL;

        try {
            $folder = dirname($this->path);

            if (! is_dir($folder)) {
                @mkdir($folder, 0700, true);
            }

            clearstatcache(true, $this->path);

            if (is_file($this->path) && filesize($this->path) > $this->limit) {
                @rename($this->path, $this->path.'.1');
            }

            @file_put_contents($this->path, $line, FILE_APPEND | LOCK_EX);
        } catch (\Throwable) {
            // Nothing more can be done about it here.
        }
    }

    /** Write what a run printed: the last lines of it, each on a line of its own, set in from the sentence before. */
    public function writeOutput(string $output, ?int $now = null): void
    {
        $lines = array_values(array_filter(
            array_map('rtrim', preg_split('/\R/', $output) ?: []),
            static fn (string $line): bool => trim($line) !== ''
        ));

        if (count($lines) > self::MAX_OUTPUT_LINES) {
            $this->write('(the first '.(count($lines) - self::MAX_OUTPUT_LINES).' lines of the output are left out)', $now);
            $lines = array_slice($lines, -self::MAX_OUTPUT_LINES);
        }

        foreach ($lines as $line) {
            $this->write('    '.$line, $now);
        }
    }

    private static function oneLine(string $message): string
    {
        $message = preg_replace('/[\r\n]+/', ' ', $message) ?? $message;

        // Control characters have no place in a log a person opens in an editor.
        $message = preg_replace('/[^\P{C}\t]+/u', '?', $message) ?? $message;

        return mb_strlen($message) > self::MAX_LINE ? mb_substr($message, 0, self::MAX_LINE - 3).'...' : $message;
    }
}
