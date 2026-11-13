<?php

declare(strict_types=1);

/*
 * check-clock.php - checks that no product or package code asks the system clock
 * what "today" is.
 *
 * An install has one time zone (Settings > General), and what is stored stays in
 * UTC. At 11 p.m. in Chicago the system clock, which is on UTC, says it is already
 * tomorrow; so a page that calls now(), today(), Carbon::now() or date() to decide
 * "today" or "this month" is a day out for a US evening. The one place that knows
 * the install's time zone is Anvil\Core\Clock (packages/core/src/Clock.php):
 *
 *     Clock::today()   Clock::date()   Clock::month()   Clock::now()
 *     Clock::local($stored)            Clock::shown($stored)
 *     Clock::utc()     a timestamp that is stored
 *
 * This script fails on a direct call anywhere else:
 *
 *   - the helpers now() and today();
 *   - Carbon::now(), CarbonImmutable::now(), Date::now(), and the same with
 *     today(), tomorrow() and yesterday();
 *   - date(), idate(), getdate(), localtime(), date_create() and
 *     date_create_immutable();
 *   - new DateTime() and new DateTimeImmutable() with nothing in them, or with
 *     the word "now", "today", "tomorrow", "yesterday" or "midnight";
 *   - ::parse('today') and ::create('today') (and "now", "tomorrow", "yesterday");
 *   - ->isToday(), ->isTomorrow(), ->isYesterday(), ->isCurrentMonth() and
 *     ->isCurrentYear(), which compare with the system clock.
 *
 * Not flagged: a method of that name on another class ($this->now(),
 * UpdateState::now()), time(), gmdate() and a DateTime made from a stored value.
 * Those are moments, and a moment is the same everywhere.
 *
 * It reads the PHP and Blade files under app/, routes/, resources/views/,
 * database/migrations/ and, for each package, packages/NAME/src/, routes/ and
 * resources/views/. Tests, factories, seeders, build scripts and vendor code are
 * not read. Comments are left out before a line is looked at. It reads one line
 * at a time; it does not run or understand the code, so a call it cannot see
 * (a function name held in a variable) is not found.
 *
 * To allow one line, for a moment that is stored and never decides "today", put a
 * comment with "clock-ok:" and the reason on that line or on the line above it:
 *
 *     // clock-ok: the time a row was written, kept in UTC
 *     'recorded_at' => now(),
 *
 * (in a Blade file: {{-- clock-ok: the reason --}}). Each allowed line is printed
 * as a NOTE. An allowance with no reason, or one that allows nothing, fails.
 *
 * Usage:   php scripts/check-clock.php [--root DIR]
 * Output:  one line per problem, a NOTE per allowed line, then "PASS: ..." or "FAIL: ...".
 * Exit:    0 no direct call, 1 at least one, 2 setup or usage error.
 */

/** The one file that may ask the system clock. */
const CLOCK_FILE = 'packages/core/src/Clock.php';

const ALLOW_MARK = 'clock-ok:';

exit(run($argv));

function usage($stream = STDOUT): void
{
    fwrite($stream, "Usage: php scripts/check-clock.php [--root DIR]\n");
    fwrite($stream, "  --root DIR  check the code under DIR instead of the repository's\n");
    fwrite($stream, "Exit codes: 0 no direct clock call, 1 at least one, 2 setup or usage error.\n");
}

function run(array $argv): int
{
    $root = null;
    $arguments = array_slice($argv, 1);

    for ($i = 0; $i < count($arguments); $i++) {
        $argument = $arguments[$i];

        if ($argument === '-h' || $argument === '--help') {
            usage();

            return 0;
        }

        if ($argument === '--root' && isset($arguments[$i + 1])) {
            $root = $arguments[++$i];

            continue;
        }

        if (str_starts_with($argument, '--root=')) {
            $root = substr($argument, 7);

            continue;
        }

        fwrite(STDERR, "ERROR: unknown argument: {$argument}\n");
        usage(STDERR);

        return 2;
    }

    $real = realpath($root ?? dirname(__DIR__));

    if ($real === false || ! is_dir($real)) {
        fwrite(STDERR, "ERROR: cannot find the folder to check.\n");

        return 2;
    }

    $files = codeFiles($real);

    if ($files === []) {
        fwrite(STDERR, "ERROR: no product or package code found (app/, routes/, resources/views/, packages/*/src/).\n");

        return 2;
    }

    $problems = 0;
    $allowed = 0;

    foreach ($files as $relative => $path) {
        $text = file_get_contents($path);

        if ($text === false) {
            fwrite(STDERR, "ERROR: cannot read {$relative}.\n");

            return 2;
        }

        [$found, $notes] = checkFile($relative, str_replace("\r\n", "\n", $text));

        foreach ($found as $line) {
            echo $line."\n";
        }

        foreach ($notes as $line) {
            echo $line."\n";
        }

        $problems += count($found);
        $allowed += count($notes);
    }

    $count = count($files);

    if ($problems > 0) {
        echo sprintf("FAIL: %d direct clock call%s or allowance problem%s in %d files checked. Ask Anvil\\Core\\Clock instead (see scripts/README.md).\n", $problems, $problems === 1 ? '' : 's', $problems === 1 ? '' : 's', $count);

        return 1;
    }

    echo sprintf("PASS: %d files checked; no direct clock call outside Anvil\\Core\\Clock (%d allowed with a reason).\n", $count, $allowed);

    return 0;
}

/**
 * The files to read, as relative path (with forward slashes) => full path.
 *
 * @return array<string, string>
 */
function codeFiles(string $root): array
{
    $folders = ['app', 'routes', 'resources/views', 'database/migrations'];

    foreach (glob($root.'/packages/*', GLOB_ONLYDIR) ?: [] as $package) {
        foreach (['src', 'routes', 'resources/views'] as $part) {
            $folders[] = 'packages/'.basename($package).'/'.$part;
        }
    }

    $files = [];

    foreach ($folders as $folder) {
        $full = $root.'/'.$folder;

        if (! is_dir($full)) {
            continue;
        }

        $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($full, FilesystemIterator::SKIP_DOTS));

        foreach ($items as $item) {
            if (! $item->isFile() || ! str_ends_with($item->getFilename(), '.php')) {
                continue;
            }

            $relative = str_replace('\\', '/', substr($item->getPathname(), strlen($root) + 1));

            if ($relative !== CLOCK_FILE) {
                $files[$relative] = $item->getPathname();
            }
        }
    }

    ksort($files);

    return $files;
}

/**
 * @return array{0: list<string>, 1: list<string>} the problems, and the notes for allowed lines
 */
function checkFile(string $relative, string $text): array
{
    $original = explode("\n", $text);
    $code = explode("\n", str_ends_with($relative, '.blade.php') ? withoutBladeComments($text) : withoutPhpComments($text));

    // Line number => the reason of an allowance written on that line ('' when it has none).
    $marks = [];

    foreach ($original as $index => $line) {
        $at = strpos($line, ALLOW_MARK);

        if ($at !== false) {
            $marks[$index + 1] = trim(preg_replace('/(--\}\}|\*\/)\s*$/', '', substr($line, $at + strlen(ALLOW_MARK))) ?? '');
        }
    }

    $problems = [];
    $notes = [];
    $used = [];

    foreach ($code as $index => $line) {
        $number = $index + 1;
        $calls = directCalls($line);

        if ($calls === []) {
            continue;
        }

        // An allowance on the same line, or on the line above when that line holds nothing else.
        $mark = null;

        if (isset($marks[$number])) {
            $mark = $number;
        } elseif (isset($marks[$number - 1]) && trim($code[$index - 1] ?? '') === '') {
            $mark = $number - 1;
        }

        if ($mark !== null) {
            $used[$mark] = true;

            if ($marks[$mark] === '') {
                $problems[] = sprintf('%s:%d: "%s" needs a reason after it %s', $relative, $number, ALLOW_MARK, quoted($calls));
            } else {
                $notes[] = sprintf('NOTE: %s:%d: allowed: %s', $relative, $number, $marks[$mark]);
            }

            continue;
        }

        $problems[] = sprintf('%s:%d: asks the system clock directly; ask Anvil\\Core\\Clock %s', $relative, $number, quoted($calls));
    }

    foreach ($marks as $number => $reason) {
        if (! isset($used[$number])) {
            $problems[] = sprintf('%s:%d: "%s" allows nothing: no clock call on this line or the next; take it away', $relative, $number, ALLOW_MARK);
        }
    }

    return [$problems, $notes];
}

/** @param  list<string>  $calls */
function quoted(array $calls): string
{
    return implode(' ', array_map(static fn (string $call): string => '"'.$call.'"', $calls));
}

/**
 * The direct clock calls on one line of code (comments already removed).
 *
 * @return list<string>
 */
function directCalls(string $line): array
{
    $patterns = [
        // now() and today(), the helpers: not a method (->now, ::now), not a variable, not a declaration.
        '/(?<![\w$>:\\\\])\\\\?(?:now|today)\s*\(\s*\)?/',
        // Carbon::now(), CarbonImmutable::today(), Date::now() ...
        '/\b(?:Carbon|CarbonImmutable|CarbonInterface|Date)\s*::\s*(?:now|today|tomorrow|yesterday)\s*\(\s*\)?/',
        // date('Y-m-d') and its relatives, which read the system clock in the default time zone.
        '/(?<![\w$>:\\\\])\\\\?(?:date|idate|getdate|localtime|date_create|date_create_immutable)\s*\(/',
        // new DateTime, new DateTimeImmutable() or new DateTime('today').
        '/\bnew\s+\\\\?DateTime(?:Immutable)?\b(?:\s*\(\s*(?:[\'"](?:now|today|tomorrow|yesterday|midnight)[\'"]\s*)?\)|\s*\(\s*[\'"](?:now|today|tomorrow|yesterday|midnight)[\'"]|(?!\s*\())/',
        // ::parse('today') and ::create('now').
        '/::\s*(?:parse|create)\s*\(\s*[\'"](?:now|today|tomorrow|yesterday)[\'"]/',
        // $date->isToday() and the like, which compare with the system clock.
        '/->\s*(?:isToday|isTomorrow|isYesterday|isCurrentMonth|isCurrentYear)\s*\(\s*\)?/',
    ];

    $calls = [];

    foreach ($patterns as $pattern) {
        if (preg_match_all($pattern, $line, $matches, PREG_OFFSET_CAPTURE) < 1) {
            continue;
        }

        foreach ($matches[0] as [$text, $offset]) {
            // "function now()" declares a method of that name; it calls nothing.
            if (preg_match('/\bfunction\s+&?\s*$/', substr($line, 0, $offset)) === 1) {
                continue;
            }

            $calls[] = trim($text);
        }
    }

    return array_values(array_unique($calls));
}

/** A PHP file with every comment turned into spaces, line for line. */
function withoutPhpComments(string $text): string
{
    $out = '';

    foreach (token_get_all($text) as $token) {
        if (! is_array($token)) {
            $out .= $token;

            continue;
        }

        $out .= in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true) ? blank($token[1]) : $token[1];
    }

    return $out;
}

/** A Blade file with every {{-- comment --}} turned into spaces, line for line. */
function withoutBladeComments(string $text): string
{
    return (string) preg_replace_callback('/\{\{--.*?--\}\}/s', static fn (array $match): string => blank($match[0]), $text);
}

/** The same text with everything but its line breaks made a space. */
function blank(string $text): string
{
    return (string) preg_replace('/[^\n]/', ' ', $text);
}
